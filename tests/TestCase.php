<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->app->configurationIsCached()) {
            throw new RuntimeException(
                'Configuration cache must not be active during testing. Run "php artisan config:clear".'
            );
        }

        if ($this->app->environment('testing.mysql') || config('database.default') === 'mysql') {
            if (config('database.default') !== 'mysql') {
                throw new RuntimeException(
                    sprintf('Expected MySQL default connection for testing.mysql, got "%s".', (string) config('database.default'))
                );
            }

            $activeDatabase = (string) config('database.connections.mysql.database');
            if ($activeDatabase !== 'kelvin_toys_test') {
                throw new RuntimeException(
                    sprintf('Refusing to run MySQL tests against database "%s". Expected "kelvin_toys_test".', $activeDatabase)
                );
            }
        }
    }
}
