<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * A row whose parent is gone, made one way on every database: the closure runs with foreign keys unchecked, restored
 * afterwards. SQLite defers them (PRAGMA foreign_keys does nothing in a transaction), MariaDB and MySQL switch
 * FOREIGN_KEY_CHECKS off, PostgreSQL's replica role skips the triggers (`SET LOCAL` needs the test's open transaction).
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
