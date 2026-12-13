<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        // Ensure phpunit.xml <env force="true"> overrides even if bootstrap/cache/config.php exists.
        if (($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? null) === 'testing') {
            $app['config']->set('app.env', 'testing');
            $app['config']->set('cache.default', $_SERVER['CACHE_STORE'] ?? 'array');
            $app['config']->set('session.driver', $_SERVER['SESSION_DRIVER'] ?? 'array');
            $app['config']->set('queue.default', $_SERVER['QUEUE_CONNECTION'] ?? 'sync');
            $app['config']->set('mail.default', $_SERVER['MAIL_MAILER'] ?? 'array');

            $targetConnection = $_SERVER['DB_CONNECTION'] ?? $_ENV['DB_CONNECTION'] ?? null;
            $targetDatabase = $_SERVER['DB_DATABASE'] ?? $_ENV['DB_DATABASE'] ?? null;
            if ($targetConnection && $targetDatabase) {
                $app['config']->set('database.default', $targetConnection);
                $app['config']->set("database.connections.{$targetConnection}.database", $targetDatabase);
                $app['db']->purge($targetConnection);
            }
        }

        $connection = (string) $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$connection}.database");
        $isIsolatedTestDb = $database === ':memory:'
            || str_ends_with(strtolower($database), '_test')
            || str_ends_with(strtolower($database), '_testing');

        if (! $isIsolatedTestDb) {
            throw new \RuntimeException(
                "Unsafe test database [{$database}] on connection [{$connection}]. Tests must use :memory:, *_test, or *_testing."
            );
        }

        return $app;
    }
}
