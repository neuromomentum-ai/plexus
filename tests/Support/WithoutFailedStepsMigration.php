<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of the count of handled failures and has not run its migration: no column
 * plexus_runs.failed_steps. As in WithoutWaitsMigration, the schema is put back after.
 */
trait WithoutFailedStepsMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the migration rolled back: no column failed_steps. */
    private function withoutFailedStepsMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->failedStepsMigration()->down();
            Cache::forget('plexus:runs-failed-steps');
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putFailedStepsMigrationBack();
        }
    }

    private function failedStepsMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_28_000001_add_failed_steps_to_plexus_runs.php';
    }

    /** The column as the migration makes it, and the package's tables empty. Asserts nothing. */
    private function putFailedStepsMigrationBack(): void
    {
        if (! Schema::connection(config('plexus.connection'))->hasColumn('plexus_runs', 'failed_steps')) {
            $this->failedStepsMigration()->up();
        }

        Cache::forget('plexus:runs-failed-steps');
        $this->putSkillsMigrationBack();
    }
}
