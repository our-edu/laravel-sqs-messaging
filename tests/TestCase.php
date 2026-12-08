<?php

namespace OurEdu\SqsMessaging\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use OurEdu\SqsMessaging\SqsMessagingServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [SqsMessagingServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app['config']->set('database.redis.client', env('REDIS_TEST_CLIENT', 'predis'));
        $app['config']->set('database.redis.options.prefix', 'sqs-messaging-test:');
        $app['config']->set('database.redis.default', [
            'host' => env('REDIS_TEST_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_TEST_PORT', 6379),
            'database' => 15,
        ]);

        $app['config']->set('logging.channels.slack', ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]);
        $app['config']->set('sqs.cloudwatch.enabled', false);
        $app['config']->set('cache.default', 'array');
    }

    protected function defineDatabaseMigrations(): void
    {
        $migration = require __DIR__ . '/../database/migrations/create_processed_events_table.php';
        $migration->up();
    }
}
