<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\Wait;

/**
 * A host that has the code of waiting runs and has not run their migration: no table plexus_waits, and none of the
 * columns plexus_runs.resumed_at, origin_run_id and origin_depth. As for the skills' helper, a dropped table or column
 * commits at once on MariaDB and MySQL, so the schema is put back and the package's tables emptied whatever the result;
 * the emptying is that helper's, which holds the list of tables.
 */
trait WithoutWaitsMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the waits migration rolled back: no table plexus_waits, none of the three columns of plexus_runs. */
    private function withoutWaitsMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->waitsMigration()->down();
            $this->forgetTheWaitsTableSeen();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putWaitsMigrationBack();
        }
    }

    private function waitsMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_11_000001_create_plexus_waits_and_add_resumed_at_to_plexus_runs.php';
    }

    /** The table and the columns as the migration makes them, and the package's tables empty. Asserts nothing. */
    private function putWaitsMigrationBack(): void
    {
        $schema = Schema::connection(config('plexus.connection'));
        if (! $schema->hasTable('plexus_waits') || ! $schema->hasColumns('plexus_runs', ['resumed_at', 'origin_run_id', 'origin_depth'])) {
            // Whatever of the migration is left: its up() makes only what is missing.
            $this->waitsMigration()->up();
        }

        $this->forgetTheWaitsTableSeen();
        $this->putSkillsMigrationBack();
    }

    /**
     * The cache's memory that plexus_waits was seen (RememberedTables) and the request's answer of Wait::migrated(),
     * which a dropped or a new table outdates.
     */
    private function forgetTheWaitsTableSeen(): void
    {
        Cache::forget('plexus:waits-table');
        $this->app->forgetInstance(Wait::MIGRATED);
    }
}
