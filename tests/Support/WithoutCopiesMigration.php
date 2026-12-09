<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of the table of copies and has not run its migration: no table plexus_version_copies. As
 * for the skills' helper, a dropped table commits at once on MariaDB and MySQL, so the table is put back and the
 * package's tables emptied whatever the result; the emptying is that helper's, which holds the list of tables.
 */
trait WithoutCopiesMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the copies migration rolled back: no table plexus_version_copies. */
    private function withoutCopiesMigration(callable $test): mixed
    {
        try {
            $this->copiesMigration()->down();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->putCopiesMigrationBack();
        }
    }

    private function copiesMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_09_000001_create_plexus_version_copies.php';
    }

    /** Whether copiesUp() is running, and whether it opened the driver's transaction. */
    private bool $copiesFilling = false;

    private bool $copiesOpened = false;

    /**
     * The migration's up() as a test runs it inside its transaction. On MariaDB and MySQL a CREATE or a DROP has
     * committed that transaction, and each chunk of the fill would then take a savepoint that is not there: the driver's
     * transaction is opened before the chunk's, as {@see openATransactionAgain()} does, and committed once up() returns,
     * so what was written stays as it would after the DDL, and the helper's emptying after it is not rolled back.
     * Elsewhere the transaction is there and nothing is done.
     */
    private function copiesUp(): void
    {
        $connection = DB::connection(config('plexus.connection'));
        $connection->beforeStartingTransaction(function ($connection) {
            if ($this->copiesFilling && $connection->transactionLevel() > 0 && ! $connection->getPdo()->inTransaction()) {
                $connection->getPdo()->beginTransaction();
                $this->copiesOpened = true;
            }
        });

        [$this->copiesFilling, $this->copiesOpened] = [true, false];
        try {
            $this->copiesMigration()->up();
        } finally {
            if ($this->copiesOpened && $connection->getPdo()->inTransaction()) {
                $connection->getPdo()->commit();
            }
            [$this->copiesFilling, $this->copiesOpened] = [false, false];
        }
    }

    /** The table as the migration makes it, and the package's tables empty. Asserts nothing. */
    private function putCopiesMigrationBack(): void
    {
        if (! Schema::connection(config('plexus.connection'))->hasTable('plexus_version_copies')) {
            $this->copiesUp();
        }

        $this->putSkillsMigrationBack();
    }
}
