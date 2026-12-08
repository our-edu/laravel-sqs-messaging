<?php

namespace OurEdu\SqsMessaging\Commands;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use OurEdu\SqsMessaging\Drivers\Sqs\CloudWatchMetricsService;
use OurEdu\SqsMessaging\Drivers\Sqs\MessageEnvelope;
use OurEdu\SqsMessaging\Drivers\Sqs\SQSConsumer;
use OurEdu\SqsMessaging\Drivers\Sqs\SQSResolver;
use PDOException;
use Predis\Connection\ConnectionException as RedisConnectionException;

/**
 * Worker command responsible for orchestrating message consumption per service queue.
 * Each command instance (per queue) is managed by Supervisor.
 *
 * Follows LLD specification with:
 * - Long polling (20s)
 * - Message validation
 * - Idempotency checking
 * - Error classification (validation, transient, permanent)
 * - Visibility timeout extension for long-running events
 * - Exit after each polling cycle (Supervisor restarts process)
 */
class SqsConsumeCommand extends Command
{
    protected $signature = 'sqs:consume {queue : The SQS queue name to consume}';
    protected $description = 'Consume messages from SQS queue (managed by Supervisor)';

    // Error rate thresholds for alerting
    private const VALIDATION_ERROR_THRESHOLD = 0.01; // 1%
    private const TRANSIENT_ERROR_THRESHOLD = 0.10; // 10%

    // Processing claim: how long a consumer owns an event before another may take it over
    private const PROCESSING_TTL_SECONDS = 300;
    // When another consumer holds the claim, hide the message until the claim expires
    private const HELD_MESSAGE_MIN_DELAY_SECONDS = 30;
    private const HELD_MESSAGE_DELAY_PADDING_SECONDS = 5;

    private const RELEASE_IF_OWNER_SCRIPT = <<<'LUA'
if redis.call('get', KEYS[1]) == ARGV[1] then
    return redis.call('del', KEYS[1])
end
return 0
LUA;

    // Track error counts for rate calculation
    private int $totalProcessed = 0;
    private int $validationErrors = 0;
    private int $transientErrors = 0;

    // Exception classes that indicate transient errors (should retry)
    private const TRANSIENT_EXCEPTIONS = [
        ConnectionException::class, // Illuminate HTTP Client
        ConnectException::class, // Guzzle
        PDOException::class,
        QueryException::class,
        RedisConnectionException::class,
        GuzzleException::class,
        ServerException::class,
        TooManyRedirectsException::class,
        \Aws\Exception\AwsException::class, // AWS throttling/rate limiting
    ];

    // Exception classes that indicate permanent errors (should not retry)
    private const PERMANENT_EXCEPTIONS = [
        // Add your custom business exception classes here
        // \Domain\Exceptions\BusinessRuleException::class,
        // \Domain\Exceptions\EntityNotFoundException::class,
        // \Domain\Exceptions\InvalidStateTransitionException::class,
    ];

    public function handle(SQSResolver $resolver): int
    {
        $queue = $this->argument('queue');

        try {
            // Resolve Queue URL (creates if doesn't exist)
            $queueUrl = $resolver->resolve($queue);
            $consumer = new SQSConsumer($queueUrl);
            $this->logMessage(message: "Polling queue: {$queue}");
            $this->logMessage(message: "Queue URL: {$queueUrl}");
            // Poll Messages (long polling - 20s wait)
            $messages = $consumer->receiveMessages(10, 20);

            if (empty($messages)) {
                $this->logMessage(message: "No messages found");
                return Command::SUCCESS; // Exit - Supervisor will restart
            }
            logOnSlackDataIfExists(
                messages: "Received " . count($messages) . " message(s)",
                command: $this,
                context: $messages
            );
            // Reset error counters for this polling cycle
            $this->totalProcessed = 0;
            $this->validationErrors = 0;
            $this->transientErrors = 0;

            // Process each message
            foreach ($messages as $message) {
                $this->processMessage($message, $consumer, $queue);
            }

            // Check error rates after processing all messages in this batch
            if ($this->totalProcessed > 0) {
                $this->checkValidationErrorRate($queue);
                $this->checkTransientErrorRate($queue);
            }

            return Command::SUCCESS; // Exit after processing - Supervisor restarts
        } catch (\Throwable $e) {
            Log::error('SQS Consume Command Error', [
                'queue' => $queue,
                'messages' => $messages,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            // Exit with failure - Supervisor will restart
            return Command::FAILURE;
        }
    }

    private function processMessage(array $message, SQSConsumer $consumer, string $queue): void
    {
        $receiptHandle = $message['ReceiptHandle'];
        $messageId = $message['MessageId'] ?? 'unknown';
        $receiveCount = (int)($message['Attributes']['ApproximateReceiveCount'] ?? 1);

        $idempotencyKey = null;
        $eventType = null;
        $processingOwner = null;

        try {
            // Step 1: Decode JSON
            $body = json_decode($message['Body'], true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                // Validation Error - Delete immediately, no retry
                $this->totalProcessed++;
                $this->validationErrors++;

                Log::error('Invalid JSON, discarding', [
                    'queue' => $queue,
                    'message_id' => $messageId,
                    'body' => $body,
                    'error' => json_last_error_msg(),
                    'error_type' => 'validation_error',
                ]);

                $this->recordMetrics('unknown', 'validation_error');
                $consumer->deleteMessage($receiptHandle);
                return;
            }

            // Step 2: Validate MessageEnvelope
            if (!MessageEnvelope::validate($body)) {
                // Validation Error - Delete immediately, no retry
                $this->totalProcessed++;
                $this->validationErrors++;

                Log::error('Invalid message envelope, discarding', [
                    'queue' => $queue,
                    'message_id' => $messageId,
                    'body' => $body,
                    'error_type' => 'validation_error',
                ]);

                $this->recordMetrics('unknown', 'validation_error');
                $consumer->deleteMessage($receiptHandle);
                return;
            }

            $eventType = MessageEnvelope::getEventType($body);
            $payload = MessageEnvelope::unwrap($body);
            $idempotencyKey = $body['idempotency_key'];

            // Step 3: Idempotency check - an event that is already processed is acknowledged
            if ($this->isAlreadyProcessed($idempotencyKey)) {
                $this->acknowledgeDuplicate($consumer, $receiptHandle, $queue, $idempotencyKey, $payload, $eventType, $receiveCount);
                return;
            }

            // Step 4: Claim the event atomically (SET NX EX). When another consumer holds the
            // claim, the message is NOT deleted: it is hidden until the claim expires, so it is
            // retried if that consumer was killed before finishing.
            $processingOwner = $this->claimProcessing($idempotencyKey);
            if ($processingOwner === null) {
                $this->deferHeldMessage($consumer, $receiptHandle, $queue, $idempotencyKey, $eventType, $receiveCount);
                return;
            }

            // Another consumer may have finished between the check above and the claim
            if ($this->isAlreadyProcessed($idempotencyKey)) {
                $this->acknowledgeDuplicate($consumer, $receiptHandle, $queue, $idempotencyKey, $payload, $eventType, $receiveCount);
                return;
            }

            // Step 5: Extend visibility timeout for long-running events
            $longRunningEvents = config('sqs.long_running_events', []);
            if (in_array($eventType, $longRunningEvents)) {
                $consumer->changeVisibilityTimeout($receiptHandle, 120); // 2 minutes
                Log::error('Extended visibility timeout for long-running event', [
                    'event_type' => $eventType,
                    'payload' => $payload,
                    'timeout' => 120,
                ]);
            }

            // Step 6: Process event
            $eventMap = config('sqs_events', []);

            if (!isset($eventMap[$eventType])) {
                // Not mapped - treat as permanent error (delete, alert)
                Log::error('Event type not mapped', [
                    'queue' => $queue,
                    'event_type' => $eventType,
                    'payload' => $payload,
                    'idempotency_key' => $idempotencyKey,
                    'available_events' => array_keys($eventMap),
                    'error_type' => 'permanent_error',
                ]);

                $this->notifyEngineering('Event Type Not Mapped', [
                    'queue' => $queue,
                    'event_type' => $eventType,
                    'idempotency_key' => $idempotencyKey,
                ]);

                $consumer->deleteMessage($receiptHandle);
                $this->recordMetrics($eventType, 'permanent_error');
                return;
            }

            // Instantiate and call listener
            $listenerClass = $eventMap[$eventType];
            $listener = app($listenerClass);
            logOnSlackDataIfExists(
                messages: 'processing received message',
                command: $this,
                context: [
                'queue' => $queue,
                'event_type' => $eventType,
                'payload' => $payload,
                'idempotency_key' => $idempotencyKey,
            ]);
            if (method_exists($listener, 'handle')) {
                // Call listener with payload
                // Note: If listener expects an Event object, create it from payload
                // For now, pass payload directly
                $listener->handle($payload);
            } else {
                // Permanent error - listener doesn't have handle method
                throw new \RuntimeException("Listener {$listenerClass} does not have handle method");
            }

            // Step 7: Success - Mark as processed, release the claim and acknowledge
            $this->totalProcessed++;
            $this->markAsProcessed($idempotencyKey, $eventType);
            $this->releaseProcessing($idempotencyKey, $processingOwner);
            $processingOwner = null;
            $consumer->deleteMessage($receiptHandle);

            $this->recordMetrics($eventType, 'success');

            logOnSlackDataIfExists(
                messages: 'Message processed successfully',
                command: $this,
                context: [
                    'queue' => $queue,
                    'event_type' => $eventType,
                    'idempotency_key' => $idempotencyKey,
                    'payload' => $payload,
                ]);
        } catch (\Throwable $e) {
            // Classify and handle error
            $this->totalProcessed++;

            if ($this->isTransientError($e)) {
                $this->transientErrors++;
                $this->handleTransientError(
                    e:$e,
                    receiveCount: $receiveCount,
                    queue: $queue,
                    messageBody: $message['Body'],
                    eventType:$eventType,
                    idempotencyKey:$idempotencyKey
                );
                // Don't delete - let it retry (SQS will handle retry logic)
                $this->recordMetrics($eventType ?? 'unknown', 'transient_error');

            } elseif ($this->isPermanentError($e)) {
                $this->handlePermanentError(
                    e: $e,
                    receiptHandle: $receiptHandle,
                    consumer: $consumer,
                    queue: $queue,
                    messageBody: $message['Body'],
                    eventType: $eventType,
                    idempotencyKey: $idempotencyKey
                );
                // Delete message (don't retry)
                $consumer->deleteMessage($receiptHandle);
                $this->recordMetrics($eventType ?? 'unknown', 'permanent_error');

            } else {
                // Unknown exception - treat as transient (safer)
                $this->transientErrors++;
                Log::error('Unknown exception type, treating as transient', [
                    'exception class' => get_class($e),
                    'exceptionMessage' => $e->getMessage(),
                    'body' => $message['Body'],
                    'queue' => $queue,
                    'event_type' => $eventType ?? 'unknown',
                    'idempotency_key' => $idempotencyKey,
                    'receive_count' => $receiveCount,
                    'code' => $e->getCode(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'stack_trace' => $e->getTraceAsString(),
                    'previous' => $this->formatPrevious($e),
                    'error_type' => $e instanceof \Error ? 'php_error' : ($e instanceof \Exception ? 'php_exception' : 'unknown'),
                ]);

                $this->recordMetrics($eventType ?? 'unknown', 'transient_error');
                // Don't delete - let it retry (safer approach)
            }
        } finally {
            // Release our own claim on every path that did not finish the event
            // (errors, unmapped events, duplicates found after the claim)
            if ($idempotencyKey !== null && $processingOwner !== null) {
                $this->releaseProcessingQuietly($idempotencyKey, $processingOwner);
            }
        }
    }

    private function isAlreadyProcessed(string $idempotencyKey): bool
    {
        // Check Redis first (fast path)
        if (Redis::exists("sqs:processed:{$idempotencyKey}")) {
            return true;
        }

        // Fallback to database
        return DB::table('processed_events')
            ->where('idempotency_key', $idempotencyKey)
            ->exists();
    }
    /**
     * Claim the event for this consumer with one atomic SET NX EX.
     * Returns the owner token on success, null when another consumer holds the claim.
     */
    private function claimProcessing(string $idempotencyKey): ?string
    {
        $owner = $this->newProcessingOwner();

        $claimed = Redis::set(
            $this->processingKey($idempotencyKey),
            $owner,
            'EX',
            self::PROCESSING_TTL_SECONDS,
            'NX'
        );

        // phpredis returns true/false, predis returns a Status object or null
        return $claimed ? $owner : null;
    }

    /**
     * Release the claim only if this consumer still owns it, so a consumer whose claim
     * expired can never remove a claim that another consumer took afterwards.
     */
    private function releaseProcessing(string $idempotencyKey, string $owner): void
    {
        Redis::eval(self::RELEASE_IF_OWNER_SCRIPT, 1, $this->processingKey($idempotencyKey), $owner);
    }

    private function releaseProcessingQuietly(string $idempotencyKey, string $owner): void
    {
        try {
            $this->releaseProcessing($idempotencyKey, $owner);
        } catch (\Throwable $e) {
            // The claim expires on its own after PROCESSING_TTL_SECONDS
            Log::error('Failed to release SQS processing claim', [
                'idempotency_key' => $idempotencyKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Another consumer holds the claim: hide the message until the claim expires instead of
     * deleting it. If that consumer finishes, the next receive sees "already processed" and
     * deletes it; if it was killed, the claim expires and the next receive processes it.
     */
    private function deferHeldMessage(
        SQSConsumer $consumer,
        string $receiptHandle,
        string $queue,
        string $idempotencyKey,
        string $eventType,
        int $receiveCount
    ): void {
        $delay = $this->heldMessageDelay($idempotencyKey);

        Log::warning('Message is being processed by another consumer, retrying later', [
            'queue' => $queue,
            'idempotency_key' => $idempotencyKey,
            'event_type' => $eventType,
            'receive_count' => $receiveCount,
            'retry_in_seconds' => $delay,
        ]);

        $consumer->changeVisibilityTimeout($receiptHandle, $delay);
        $this->recordMetrics($eventType, 'deferred');
    }

    private function heldMessageDelay(string $idempotencyKey): int
    {
        $ttl = (int) Redis::ttl($this->processingKey($idempotencyKey));

        // -2: the claim disappeared meanwhile, -1: a claim without expiry (should not happen)
        if ($ttl <= 0) {
            return $ttl === -1 ? self::PROCESSING_TTL_SECONDS : self::HELD_MESSAGE_MIN_DELAY_SECONDS;
        }

        return min(
            max($ttl + self::HELD_MESSAGE_DELAY_PADDING_SECONDS, self::HELD_MESSAGE_MIN_DELAY_SECONDS),
            self::PROCESSING_TTL_SECONDS + self::HELD_MESSAGE_DELAY_PADDING_SECONDS
        );
    }

    private function acknowledgeDuplicate(
        SQSConsumer $consumer,
        string $receiptHandle,
        string $queue,
        string $idempotencyKey,
        mixed $payload,
        string $eventType,
        int $receiveCount
    ): void {
        Log::error('Duplicate message detected, skipping', [
            'queue' => $queue,
            'idempotency_key' => $idempotencyKey,
            'payload' => $payload,
            'event_type' => $eventType,
            'receive_count' => $receiveCount,
        ]);

        // Already processed - delete the duplicate
        $consumer->deleteMessage($receiptHandle);
        $this->recordMetrics($eventType, 'success');
    }

    private function processingKey(string $idempotencyKey): string
    {
        return "sqs:processing:{$idempotencyKey}";
    }

    private function newProcessingOwner(): string
    {
        return sprintf('%s:%d:%s', gethostname() ?: 'unknown', getmypid() ?: 0, bin2hex(random_bytes(8)));
    }

    private function markAsProcessed(string $idempotencyKey, string $eventType): void
    {
        // Mark as processed for 7 days (longer than message retention).
        // The processing claim is released by the caller only after this is written,
        // so a duplicate can never find neither key.
        Redis::setex("sqs:processed:{$idempotencyKey}", 86400 * 7, now()->toIso8601String());

        // Also write to database for durability (optional but recommended)
        DB::table('processed_events')->insertOrIgnore([
            'idempotency_key' => $idempotencyKey,
            'event_type' => $eventType,
            'service' => config('app.name', 'payment-service'),
            'processed_at' => now(),
        ]);
    }

    private function isTransientError(\Throwable $e): bool
    {
        foreach (self::TRANSIENT_EXCEPTIONS as $exceptionClass) {
            if ($e instanceof $exceptionClass) {
                return true;
            }
        }

        // Check for connection/network errors by message
        $message = strtolower($e->getMessage());
        if (
            str_contains($message, 'connection') ||
            str_contains($message, 'timeout') ||
            str_contains($message, 'temporarily unavailable') ||
            str_contains($message, 'throttl')
        ) {
            return true;
        }

        return false;
    }

    private function isPermanentError(\Throwable $e): bool
    {
        foreach (self::PERMANENT_EXCEPTIONS as $exceptionClass) {
            if ($e instanceof $exceptionClass) {
                return true;
            }
        }

        // Check for database unique constraint violations (already processed)
        if ($e instanceof \Illuminate\Database\QueryException) {
            $code = $e->getCode();
            // MySQL duplicate key error
            if ($code == 23000 || $code == '23000') {
                return true; // Actually success - already processed at DB level
            }
        }

        return false;
    }

    private function handleTransientError(
        \Throwable $e,
        int $receiveCount,
        string $queue,
        mixed $messageBody,
        ?string $eventType,
        ?string $idempotencyKey
    ): void {
        $normalizedBody = $this->normalizeMessageBody($messageBody);
        Log::error('Transient error, message will retry', [
            'error' => $e->getMessage(),
            'exception' => get_class($e),
            'event_type' => $eventType ?? 'unknown',
            'idempotency_key' => $idempotencyKey,
            'receive_count' => $receiveCount,
            'queue' => $queue,
            'body' => $normalizedBody,
            'max_receive_count' => 5,
            'error_type' => 'transient_error',
        ]);

        // Message will become visible again after visibility timeout
        // SQS will automatically retry
        // After 5 failures, it moves to DLQ
    }

    private function handlePermanentError(
        \Throwable  $e,
        string      $receiptHandle,
        SQSConsumer $consumer,
        string      $queue,
        mixed       $messageBody,
        ?string     $eventType,
        ?string     $idempotencyKey
    ): void {
        $normalizedBody = $this->normalizeMessageBody($messageBody);
        Log::error('Permanent error detected', [
            'error' => $e->getMessage(),
            'exception' => get_class($e),
            'event_type' => $eventType ?? 'unknown',
            'idempotency_key' => $idempotencyKey,
            'queue' => $queue,
            'body' => $normalizedBody,
            'error_type' => 'permanent_error',
            'trace' => $e->getTraceAsString(),
        ]);

        // Always alert for permanent errors
        $this->notifyEngineering('Permanent SQS Error', [
            'exception' => get_class($e),
            'message' => $e->getMessage(),
            'event_type' => $eventType ?? 'unknown',
            'queue' => $queue,
            'idempotency_key' => $idempotencyKey,
        ]);

        // Message will be deleted (acknowledged) - no retry
    }

    private function notifyEngineering(string $title, array $context): void
    {
        // Send to Slack channel
        Log::channel('slack')->critical($title, $context);

        // You can also send to other channels (email, PagerDuty, etc.)
    }

    private function normalizeMessageBody(mixed $messageBody): mixed
    {
        if (is_string($messageBody)) {
            $decoded = json_decode($messageBody, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return $messageBody;
    }

    /**
     * Check validation error rate and alert if threshold exceeded
     */
    private function checkValidationErrorRate(string $queue): void
    {
        if ($this->totalProcessed === 0) {
            return;
        }

        $errorRate = $this->validationErrors / $this->totalProcessed;

        if ($errorRate > self::VALIDATION_ERROR_THRESHOLD) {
            $this->notifyEngineering('High Validation Error Rate', [
                'queue' => $queue,
                'validation_errors' => $this->validationErrors,
                'total_processed' => $this->totalProcessed,
                'error_rate' => round($errorRate * 100, 2) . '%',
                'threshold' => self::VALIDATION_ERROR_THRESHOLD * 100 . '%',
            ]);
        }
    }

    /**
     * Check transient error rate and alert if threshold exceeded
     */
    private function checkTransientErrorRate(string $queue): void
    {
        if ($this->totalProcessed === 0) {
            return;
        }

        $errorRate = $this->transientErrors / $this->totalProcessed;

        if ($errorRate > self::TRANSIENT_ERROR_THRESHOLD) {
            $this->notifyEngineering('High Transient Error Rate', [
                'queue' => $queue,
                'transient_errors' => $this->transientErrors,
                'total_processed' => $this->totalProcessed,
                'error_rate' => round($errorRate * 100, 2) . '%',
                'threshold' => self::TRANSIENT_ERROR_THRESHOLD * 100 . '%',
            ]);
        }
    }

    private function recordMetrics(string $eventType, string $outcome): void
    {
        $queue = $this->argument('queue');

        // Log metrics for observability
        Log::info('SQS Metrics', [
            'event_type' => $eventType,
            'outcome' => $outcome, // 'success', 'validation_error', 'transient_error', 'permanent_error'
            'queue' => $queue,
        ]);

        // Send metrics to CloudWatch
        try {
            $metricsService = app(CloudWatchMetricsService::class);

            $dimensions = [
                'Queue' => $queue,
                'EventType' => $eventType,
                'Outcome' => $outcome,
            ];

            // Increment the main counter
            $metricsService->increment('sqs.messages.processed', 1.0, $dimensions);

            // Increment specific outcome counters
            switch ($outcome) {
                case 'success':
                    $metricsService->increment('sqs.messages.success', 1.0, [
                        'Queue' => $queue,
                        'EventType' => $eventType,
                    ]);
                    break;
                case 'validation_error':
                    $metricsService->increment('sqs.validation_errors', 1.0, [
                        'Queue' => $queue,
                    ]);
                    break;
                case 'transient_error':
                    $metricsService->increment('sqs.transient_errors', 1.0, [
                        'Queue' => $queue,
                        'EventType' => $eventType,
                    ]);
                    break;
                case 'permanent_error':
                    $metricsService->increment('sqs.permanent_errors', 1.0, [
                        'Queue' => $queue,
                        'EventType' => $eventType,
                    ]);
                    break;
            }
        } catch (\Throwable $e) {
            // Don't let metrics failure break message processing
            Log::error('Failed to send CloudWatch metrics', [
                'error' => $e->getMessage(),
                'event_type' => $eventType,
                'outcome' => $outcome,
            ]);
        }
    }
    private function logMessage(string $message, string $type = 'info'): void
    {
        $this->$type(sprintf(
            '[%s] %s',
            now()->format('Y-m-d H:i:s'),
            $message
        ));
    }
    /**
     * Recursively format previous exceptions
     */
    private function formatPrevious(\Throwable $e): array
    {
        $previousDetails = [];
        $prev = $e->getPrevious();
        while ($prev) {
            $previousDetails[] = [
                'class' => get_class($prev),
                'message' => $prev->getMessage(),
                'code' => $prev->getCode(),
                'file' => $prev->getFile(),
                'line' => $prev->getLine(),
                'stack_trace' => $prev->getTraceAsString(),
            ];
            $prev = $prev->getPrevious();
        }
        return $previousDetails;
    }
}

