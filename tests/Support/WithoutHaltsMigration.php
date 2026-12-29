<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\Halt;

/**
 * A host that has the code of the kept states and has not run their migration: no table plexus_halts. As in
 * WithoutWaitsMigration, the schema is put back after.
 */
trait WithoutHaltsMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the halts migration rolled back: no table plexus_halts. */
    private function withoutHaltsMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->haltsMigration()->down();
            $this->forgetTheHaltsTableSeen();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putHaltsMigrationBack();
        }
    }

    private function haltsMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_29_000001_create_plexus_halts.php';
    }

    /** The table as the migration makes it, and the package's tables empty. Asserts nothing. */
    private function putHaltsMigrationBack(): void
    {
        if (! Schema::connection(config('plexus.connection'))->hasTable('plexus_halts')) {
            $this->haltsMigration()->up();
        }

        $this->forgetTheHaltsTableSeen();
        $this->putSkillsMigrationBack();
    }

    /** The cache's memory that plexus_halts was seen and the request's answer of Halt::migrated(). */
    private function forgetTheHaltsTableSeen(): void
    {
        Cache::forget('plexus:halts-table');
        $this->app->forgetInstance(Halt::MIGRATED);
    }
}
