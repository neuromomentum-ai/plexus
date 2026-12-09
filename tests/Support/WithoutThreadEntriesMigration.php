<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of a thread's entries and has not run their migration: no table plexus_thread_entries. As
 * for the skills' helper, a dropped table commits at once on MariaDB and MySQL, so the table is put back and the
 * package's tables emptied whatever the result; the emptying is that helper's, which holds the list of tables.
 */
trait WithoutThreadEntriesMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the thread entries' migration rolled back: no table plexus_thread_entries. */
    private function withoutThreadEntriesMigration(callable $test): mixed
    {
        try {
            $this->threadEntriesMigration()->down();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->putThreadEntriesMigrationBack();
        }
    }

    private function threadEntriesMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_06_000003_create_plexus_thread_entries.php';
    }

    /** The table as the migration makes it, and the package's tables empty. Asserts nothing. */
    private function putThreadEntriesMigrationBack(): void
    {
        if (! Schema::connection(config('plexus.connection'))->hasTable('plexus_thread_entries')) {
            $this->threadEntriesMigration()->up();
        }

        $this->putSkillsMigrationBack();
    }
}
