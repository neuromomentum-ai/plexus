<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of the overrules' history and has not run its migration: no column
 * plexus_evaluation_results.overrule_history. As for the other helpers, a dropped column commits at once on MariaDB
 * and MySQL, so the column is put back and the package's tables emptied whatever the result; the emptying is the
 * skills' helper's, which holds the list of tables.
 */
trait WithoutOverruleHistoryMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the overrule history migration rolled back: no column plexus_evaluation_results.overrule_history. */
    private function withoutOverruleHistoryMigration(callable $test): mixed
    {
        try {
            $this->overruleHistoryMigration()->down();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->putOverruleHistoryMigrationBack();
        }
    }

    private function overruleHistoryMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_02_000001_add_overrule_history_to_plexus_evaluation_results.php';
    }

    /** The column as the migration makes it, and the package's tables empty. Asserts nothing. */
    private function putOverruleHistoryMigrationBack(): void
    {
        if (! Schema::connection(config('plexus.connection'))->hasColumn('plexus_evaluation_results', 'overrule_history')) {
            $this->overruleHistoryMigration()->up();
        }

        $this->putSkillsMigrationBack();
    }
}
