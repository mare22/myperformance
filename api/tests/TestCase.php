<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuse to run against anything but the test database. A cached config
     * (bootstrap/cache/config.php) would otherwise point RefreshDatabase at production.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");

        if ($connection !== 'pgsql' || $database !== 'mp_test') {
            throw new RuntimeException("Tests must run on pgsql/mp_test, not {$connection}/{$database}.");
        }

        // The real raw and photo stores live beside the tests (phpunit.xml points them away).
        $config = $app['config'];
        $real = [];
        foreach (['raw_root', 'uploads_root'] as $key) {
            $path = rtrim((string) $config->get("import.{$key}"), '/');
            $real[] = $path === '' || str_starts_with($path.'/', rtrim($app->storagePath(), '/').'/') ? $key : null;
        }
        if (array_filter($real) !== []) {
            throw new RuntimeException('Tests must not use the real raw or photo stores: '
                .implode(', ', array_filter($real)).' (see phpunit.xml).');
        }

        return $app;
    }
}
