<?php

namespace OurEdu\SqsMessaging\Tests\Feature;

use Aws\CommandInterface;
use Aws\Result;
use Aws\Sqs\SqsClient;
use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Mockery;
use OurEdu\SqsMessaging\Commands\SqsConsumeCommand;
use OurEdu\SqsMessaging\Drivers\Sqs\SQSResolver;
use OurEdu\SqsMessaging\Tests\Fixtures\RecordingListener;
use OurEdu\SqsMessaging\Tests\TestCase;

class SqsConsumeCommandTest extends TestCase
{
    private const EVENT = 'test:service:thing.happened';
    private const KEY = 'idem-key-1';

    /** @var array<int, array{name: string, args: array}> */
    private array $sqsCalls = [];

    /** @var array<int, array> messages returned by each ReceiveMessage call, in order */
    private array $receiveQueue = [];

    protected function setUp(): void
    {
        parent::setUp();

        Redis::flushdb();
        RecordingListener::reset();
        config()->set('sqs_events', [self::EVENT => RecordingListener::class]);

        $this->sqsCalls = [];
        $this->receiveQueue = [];

        $this->app->instance(SqsClient::class, new SqsClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => function (CommandInterface $command) {
                $this->sqsCalls[] = ['name' => $command->getName(), 'args' => $command->toArray()];

                if ($command->getName() === 'ReceiveMessage') {
                    return Create::promiseFor(new Result(['Messages' => array_shift($this->receiveQueue) ?? []]));
                }

                return Create::promiseFor(new Result([]));
            },
        ]));

        $resolver = Mockery::mock(SQSResolver::class);
        $resolver->shouldReceive('resolve')->andReturn('https://sqs.test/000000000000/test-queue');
        $this->app->instance(SQSResolver::class, $resolver);
    }

    protected function tearDown(): void
    {
        Redis::flushdb();
        parent::tearDown();
    }

    public function test_message_held_by_another_consumer_is_not_deleted_and_is_hidden_until_the_claim_expires(): void
    {
        Redis::setex('sqs:processing:' . self::KEY, 200, 'other-consumer');
        $this->receive($this->message('m-1', 'rh-1'));

        $this->consume();

        $this->assertSame([], $this->calls('DeleteMessage'));
        $visibility = $this->calls('ChangeMessageVisibility');
        $this->assertCount(1, $visibility);
        $this->assertSame('rh-1', $visibility[0]['ReceiptHandle']);
        $this->assertGreaterThanOrEqual(195, $visibility[0]['VisibilityTimeout']);
        $this->assertLessThanOrEqual(205, $visibility[0]['VisibilityTimeout']);

        $this->assertSame([], RecordingListener::$handled);
        // The other consumer's claim is untouched
        $this->assertSame('other-consumer', Redis::get('sqs:processing:' . self::KEY));
        $this->assertFalse((bool) Redis::exists('sqs:processed:' . self::KEY));
    }

    public function test_held_message_is_processed_once_the_dead_consumers_claim_expires(): void
    {
        Redis::setex('sqs:processing:' . self::KEY, 1, 'killed-consumer');
        $this->receive($this->message('m-1', 'rh-1'));
        $this->consume();
        $this->assertSame([], $this->calls('DeleteMessage'));
        $this->assertSame(30, $this->calls('ChangeMessageVisibility')[0]['VisibilityTimeout']);

        // The claim expires, SQS redelivers the message
        Redis::del('sqs:processing:' . self::KEY);
        $this->sqsCalls = [];
        $this->receive($this->message('m-1', 'rh-2'));
        $this->consume();

        $this->assertCount(1, RecordingListener::$handled);
        $this->assertSame(['rh-2'], array_column($this->calls('DeleteMessage'), 'ReceiptHandle'));
        $this->assertTrue((bool) Redis::exists('sqs:processed:' . self::KEY));
        $this->assertFalse((bool) Redis::exists('sqs:processing:' . self::KEY));
    }

    public function test_message_already_processed_in_redis_is_deleted_without_running_the_listener(): void
    {
        Redis::setex('sqs:processed:' . self::KEY, 3600, 'done');
        $this->receive($this->message('m-1', 'rh-1'));

        $this->consume();

        $this->assertSame(['rh-1'], array_column($this->calls('DeleteMessage'), 'ReceiptHandle'));
        $this->assertSame([], $this->calls('ChangeMessageVisibility'));
        $this->assertSame([], RecordingListener::$handled);
        $this->assertFalse((bool) Redis::exists('sqs:processing:' . self::KEY));
    }

    public function test_message_already_processed_in_the_database_is_deleted_without_running_the_listener(): void
    {
        DB::table('processed_events')->insert([
            'idempotency_key' => self::KEY,
            'event_type' => self::EVENT,
            'service' => 'other',
            'processed_at' => now(),
        ]);
        $this->receive($this->message('m-1', 'rh-1'));

        $this->consume();

        $this->assertSame(['rh-1'], array_column($this->calls('DeleteMessage'), 'ReceiptHandle'));
        $this->assertSame([], RecordingListener::$handled);
        $this->assertFalse((bool) Redis::exists('sqs:processing:' . self::KEY));
    }

    public function test_successful_message_is_processed_marked_and_its_claim_released(): void
    {
        $seenDuringHandle = null;
        RecordingListener::$during = function () use (&$seenDuringHandle) {
            $seenDuringHandle = [
                'value' => Redis::get('sqs:processing:' . self::KEY),
                'ttl' => (int) Redis::ttl('sqs:processing:' . self::KEY),
            ];
        };
        $this->receive($this->message('m-1', 'rh-1'));

        $this->consume();

        $this->assertCount(1, RecordingListener::$handled);
        $this->assertNotEmpty($seenDuringHandle['value']);
        $this->assertGreaterThan(290, $seenDuringHandle['ttl']);
        $this->assertLessThanOrEqual(300, $seenDuringHandle['ttl']);
        $this->assertSame(['rh-1'], array_column($this->calls('DeleteMessage'), 'ReceiptHandle'));
        $this->assertTrue((bool) Redis::exists('sqs:processed:' . self::KEY));
        $this->assertFalse((bool) Redis::exists('sqs:processing:' . self::KEY));
        $this->assertSame(1, DB::table('processed_events')->where('idempotency_key', self::KEY)->count());
    }

    public function test_duplicate_delivered_while_the_first_consumer_is_working_is_deferred_not_deleted(): void
    {
        // While the first consumer runs the listener, a second consumer receives the same message
        RecordingListener::$during = function () {
            RecordingListener::$during = null;
            $this->receive($this->message('m-1', 'rh-duplicate'));
            $this->consume();
        };
        $this->receive($this->message('m-1', 'rh-first'));

        $this->consume();

        $this->assertCount(1, RecordingListener::$handled);
        $this->assertSame(['rh-first'], array_column($this->calls('DeleteMessage'), 'ReceiptHandle'));
        $this->assertSame(['rh-duplicate'], array_column($this->calls('ChangeMessageVisibility'), 'ReceiptHandle'));
        $this->assertFalse((bool) Redis::exists('sqs:processing:' . self::KEY));
    }

    public function test_transient_error_releases_the_claim_and_keeps_the_message(): void
    {
        RecordingListener::$throw = new \RuntimeException('connection refused');
        $this->receive($this->message('m-1', 'rh-1'));

        $this->consume();

        $this->assertSame([], $this->calls('DeleteMessage'));
        $this->assertSame([], RecordingListener::$handled);
        $this->assertFalse((bool) Redis::exists('sqs:processing:' . self::KEY));
        $this->assertFalse((bool) Redis::exists('sqs:processed:' . self::KEY));

        // The retry is processed normally
        $this->receive($this->message('m-1', 'rh-2'));
        $this->consume();
        $this->assertCount(1, RecordingListener::$handled);
        $this->assertSame(['rh-2'], array_column($this->calls('DeleteMessage'), 'ReceiptHandle'));
    }

    public function test_unknown_error_releases_the_claim_and_keeps_the_message(): void
    {
        RecordingListener::$throw = new \LogicException('boom');
        $this->receive($this->message('m-1', 'rh-1'));

        $this->consume();

        $this->assertSame([], $this->calls('DeleteMessage'));
        $this->assertFalse((bool) Redis::exists('sqs:processing:' . self::KEY));
    }

    public function test_unmapped_event_is_deleted_and_its_claim_released(): void
    {
        $this->receive($this->message('m-1', 'rh-1', 'test:service:not.mapped'));

        $this->consume();

        $this->assertSame(['rh-1'], array_column($this->calls('DeleteMessage'), 'ReceiptHandle'));
        $this->assertFalse((bool) Redis::exists('sqs:processing:' . self::KEY));
        $this->assertFalse((bool) Redis::exists('sqs:processed:' . self::KEY));
    }

    public function test_failure_never_releases_a_claim_taken_over_by_another_consumer(): void
    {
        // Our claim expired mid-work and another consumer claimed the event, then our listener fails
        RecordingListener::$during = function () {
            Redis::set('sqs:processing:' . self::KEY, 'newer-consumer');
            throw new \RuntimeException('connection reset');
        };
        $this->receive($this->message('m-1', 'rh-1'));

        $this->consume();

        $this->assertSame('newer-consumer', Redis::get('sqs:processing:' . self::KEY));
        $this->assertSame([], $this->calls('DeleteMessage'));
    }

    public function test_failing_to_defer_does_not_touch_the_other_consumers_claim(): void
    {
        Redis::setex('sqs:processing:' . self::KEY, 200, 'other-consumer');
        $this->app->instance(SqsClient::class, new SqsClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => function (CommandInterface $command) {
                $this->sqsCalls[] = ['name' => $command->getName(), 'args' => $command->toArray()];
                if ($command->getName() === 'ReceiveMessage') {
                    return Create::promiseFor(new Result(['Messages' => [$this->message('m-1', 'rh-1')]]));
                }
                if ($command->getName() === 'ChangeMessageVisibility') {
                    throw new \RuntimeException('connection timeout');
                }

                return Create::promiseFor(new Result([]));
            },
        ]));

        $this->consume();

        $this->assertSame([], $this->calls('DeleteMessage'));
        $this->assertSame('other-consumer', Redis::get('sqs:processing:' . self::KEY));
    }

    public function test_concurrent_claims_have_exactly_one_winner(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required for the concurrency check');
        }

        $workers = 12;
        $startAt = microtime(true) + 0.5;
        Redis::purge(); // children must open their own connections

        $pids = [];
        for ($i = 0; $i < $workers; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $won = false;
                try {
                    time_sleep_until($startAt);
                    $won = $this->invokeClaim(self::KEY) !== null;
                } finally {
                    Redis::connection()->rpush('race-results', $won ? 'won' : 'lost');
                    posix_kill(posix_getpid(), SIGKILL);
                }
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $results = Redis::lrange('race-results', 0, -1);
        $this->assertCount($workers, $results);
        $this->assertSame(1, count(array_keys($results, 'won')));
    }

    private function invokeClaim(string $key): ?string
    {
        $command = $this->app->make(SqsConsumeCommand::class);
        $method = new \ReflectionMethod($command, 'claimProcessing');
        $method->setAccessible(true);

        return $method->invoke($command, $key);
    }

    private function consume(): void
    {
        $this->assertSame(0, Artisan::call('sqs:consume', ['queue' => 'test-queue']));
    }

    private function receive(array ...$messages): void
    {
        $this->receiveQueue[] = $messages;
    }

    private function message(string $id, string $receiptHandle, string $eventType = self::EVENT): array
    {
        return [
            'MessageId' => $id,
            'ReceiptHandle' => $receiptHandle,
            'Attributes' => ['ApproximateReceiveCount' => '1'],
            'Body' => json_encode([
                'event_type' => $eventType,
                'service' => 'test-service',
                'payload' => ['id' => 1],
                'idempotency_key' => self::KEY,
                'trace_id' => 'trace-1',
                'timestamp' => '2026-12-08T10:00:00+00:00',
                'version' => '1.0',
            ]),
        ];
    }

    /** @return array<int, array> arguments of every call to the given SQS operation */
    private function calls(string $name): array
    {
        return array_values(array_map(
            fn (array $call) => $call['args'],
            array_filter($this->sqsCalls, fn (array $call) => $call['name'] === $name)
        ));
    }
}
