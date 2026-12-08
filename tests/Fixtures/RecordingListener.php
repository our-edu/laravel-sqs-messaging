<?php

namespace OurEdu\SqsMessaging\Tests\Fixtures;

class RecordingListener
{
    /** @var array<int, array> */
    public static array $handled = [];

    /** @var \Throwable|null thrown by the next handle() call */
    public static ?\Throwable $throw = null;

    /** @var callable|null runs inside handle(), before it returns */
    public static $during = null;

    public static function reset(): void
    {
        self::$handled = [];
        self::$throw = null;
        self::$during = null;
    }

    public function handle(array $payload): void
    {
        if (self::$during !== null) {
            (self::$during)($payload);
        }

        if (self::$throw !== null) {
            $e = self::$throw;
            self::$throw = null;
            throw $e;
        }

        self::$handled[] = $payload;
    }
}
