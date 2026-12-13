<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\Listener;

/**
 * A host that has the code of the chain and has not run its migration: no table plexus_listeners or plexus_firings, and
 * no column plexus_runs.chain_run_id. As in WithoutWaitsMigration, the schema is put back after.
 */
trait WithoutChainMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the chain migration rolled back: no listeners, no firings, no chain_run_id. */
    private function withoutChainMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->chainMigration()->down();
            $this->forgetTheListenersTableSeen();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putChainMigrationBack();
        }
    }

    private function chainMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_14_000001_create_plexus_listeners_and_firings_and_add_chain_run_id_to_plexus_runs.php';
    }

    /** The tables and the column as the migration makes them. Asserts nothing. */
    private function putChainMigrationBack(): void
    {
        $schema = Schema::connection(config('plexus.connection'));
        if (! $schema->hasTable('plexus_listeners') || ! $schema->hasTable('plexus_firings') || ! $schema->hasColumn('plexus_runs', 'chain_run_id')) {
            // Whatever of the migration is left: its up() makes only what is missing.
            $this->chainMigration()->up();
        }

        $this->forgetTheListenersTableSeen();
        $this->putSkillsMigrationBack();
    }

    /** The cache's memory that plexus_listeners was seen and the request's answer of Listener::migrated(). */
    private function forgetTheListenersTableSeen(): void
    {
        Cache::forget('plexus:listeners-table');
        $this->app->forgetInstance(Listener::MIGRATED);
    }
}
