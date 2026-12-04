<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Run DDL migrations once using the privileged owner connection (`pgsql_admin`)
     * so tests execute under the non-superuser `*_app` role with RLS enforced.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        $uses = array_flip(class_uses_recursive(static::class));

        if (
            isset($uses[RefreshDatabase::class])
            && ! RefreshDatabaseState::$migrated
            && config('database.default') === 'pgsql'
            && config('database.connections.pgsql_admin') !== null
        ) {
            $this->artisan('migrate:fresh', [
                '--database' => 'pgsql_admin',
                '--drop-views' => true,
                '--drop-types' => true,
            ]);
            $this->app[Kernel::class]->setArtisan(null);
            RefreshDatabaseState::$migrated = true;
        }

        return parent::setUpTraits();
    }
}
