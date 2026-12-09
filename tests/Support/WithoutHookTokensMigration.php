<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of the webhook and has not run the migration of its tokens: no table plexus_hook_tokens.
 * As for the skills' helper, a dropped table commits at once on MariaDB and MySQL, so the table is put back and the
 * package's tables emptied whatever the result; the emptying is that helper's, which holds the list of tables.
 */
trait WithoutHookTokensMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the hook tokens migration rolled back: no table plexus_hook_tokens. */
    private function withoutHookTokensMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->hookTokensMigration()->down();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putHookTokensMigrationBack();
        }
    }

    private function hookTokensMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_04_000002_create_plexus_hook_tokens.php';
    }

    /** The table as the migration makes it, and the package's tables empty. Asserts nothing. */
    private function putHookTokensMigrationBack(): void
    {
        if (! Schema::connection(config('plexus.connection'))->hasTable('plexus_hook_tokens')) {
            $this->hookTokensMigration()->up();
        }

        $this->putSkillsMigrationBack();
    }
}
