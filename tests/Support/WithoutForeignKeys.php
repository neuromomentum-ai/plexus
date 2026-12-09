<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * A row whose parent is gone, made one way on every database: the closure runs with the package's connection not
 * checking its foreign keys, and the check is put back afterwards, whatever the closure does.
 *
 * SQLite defers them (its PRAGMA foreign_keys does nothing inside a transaction, and the tests live in one), MariaDB
 * and MySQL switch FOREIGN_KEY_CHECKS off, PostgreSQL's foreign keys are not deferrable and are triggers, which the
 * replica role does not fire (it needs a superuser, which the test database's user is). On PostgreSQL `SET LOCAL`
 * needs an open transaction (the test's); outside one PostgreSQL warns and ignores it.
 */
trait WithoutForeignKeys
{
    private function withoutForeignKeys(callable $then): void
    {
        $connection = DB::connection(config('plexus.connection'));

        [$off, $on] = match ($connection->getDriverName()) {
            'sqlite' => ['PRAGMA defer_foreign_keys = ON', 'PRAGMA defer_foreign_keys = OFF'],
            'pgsql' => ['SET LOCAL session_replication_role = replica', 'SET LOCAL session_replication_role = origin'],
            default => ['SET FOREIGN_KEY_CHECKS = 0', 'SET FOREIGN_KEY_CHECKS = 1'],
        };

        $connection->statement($off);
        try {
            $then();
        } catch (\Throwable $failure) {
            $this->putForeignKeysBack($connection, $on, true);

            throw $failure;
        }
        $this->putForeignKeysBack($connection, $on, false);
    }

    /**
     * On PostgreSQL a statement that failed in the closure has aborted the transaction, and the restore fails with
     * 25P02 in its place; the setting is local to the transaction, which the rollback ends, so a restore that fails
     * after a failure is let go and the real error is the one seen.
     */
    private function putForeignKeysBack(Connection $connection, string $on, bool $afterFailure): void
    {
        try {
            $connection->statement($on);
        } catch (\Throwable $restore) {
            $afterFailure && $connection->getDriverName() === 'pgsql' || throw $restore;
        }
    }
}
