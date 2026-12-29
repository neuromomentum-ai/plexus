<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\FailureMail;

/**
 * A host that has the code of the mails about failed runs and has not run their migration: no table
 * plexus_failure_mails. As in WithoutTicksMigration, the schema is put back after.
 */
trait WithoutFailureMailsMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the migration rolled back: no table plexus_failure_mails. */
    private function withoutFailureMailsMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->failureMailsMigration()->down();
            $this->forgetTheFailureMailsTableSeen();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putFailureMailsMigrationBack();
        }
    }

    private function failureMailsMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_30_000001_create_plexus_failure_mails.php';
    }

    /** The table as the migration makes it. Asserts nothing. */
    private function putFailureMailsMigrationBack(): void
    {
        if (! Schema::connection(config('plexus.connection'))->hasTable('plexus_failure_mails')) {
            $this->failureMailsMigration()->up();
        }

        $this->forgetTheFailureMailsTableSeen();
    }

    /** The cache's memory that the table was seen and the request's answer of FailureMail::migrated(). */
    private function forgetTheFailureMailsTableSeen(): void
    {
        Cache::forget('plexus:failure-mails-table');
        $this->app->forgetInstance(FailureMail::MIGRATED);
    }
}
