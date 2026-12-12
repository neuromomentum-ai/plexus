<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\Tick;

/**
 * A host that has the code of the scheduler's record and has not run its migration: no table plexus_ticks. As in
 * WithoutWaitsMigration, the schema is put back after.
 */
trait WithoutTicksMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the ticks migration rolled back: no table plexus_ticks. */
    private function withoutTicksMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->ticksMigration()->down();
            $this->forgetTheTicksTableSeen();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putTicksMigrationBack();
        }
    }

    private function ticksMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_12_000001_create_plexus_ticks.php';
    }

    /** The table as the migration makes it. Asserts nothing. */
    private function putTicksMigrationBack(): void
    {
        if (! Schema::connection(config('plexus.connection'))->hasTable('plexus_ticks')) {
            $this->ticksMigration()->up();
        }

        $this->forgetTheTicksTableSeen();
    }

    /** The cache's memory that plexus_ticks was seen and the request's answer of Tick::migrated(). */
    private function forgetTheTicksTableSeen(): void
    {
        Cache::forget('plexus:ticks-table');
        $this->app->forgetInstance(Tick::MIGRATED);
    }
}
