<?php

namespace NeuroMomentum\Plexus\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;

/** The database transactions open on the application's connections, and the wait for them to end. */
final class OpenTransactions
{
    /**
     * Whether the database ended the caller's transaction itself, as it may at a deadlock, asked after a failed write.
     * $level is Laravel's from before it: a level still raised says so, or a counted transaction the database lacks.
     */
    public static function endedByTheDatabase(Connection $connection, int $level): bool
    {
        if ($connection->transactionLevel() !== $level) {
            return true;
        }
        if ($level === 0) {
            return false;
        }

        try {
            // MySQL's driver learns that its transaction ended only from a statement that succeeds after it.
            $connection->getPdo()->query('select 1')->closeCursor();

            return ! $connection->getPdo()->inTransaction();
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Those of every connection and level, an outer before the savepoints in it; none where the application keeps none.
     *
     * @return list<DatabaseTransactionRecord>
     */
    public static function all(): array
    {
        return app()->bound('db.transactions')
            ? app('db.transactions')->callbackApplicableTransactions()->values()->all()
            : [];
    }

    /** @return list<DatabaseTransactionRecord> */
    public static function on(string $connection): array
    {
        return array_values(array_filter(
            self::all(),
            fn (DatabaseTransactionRecord $transaction) => $transaction->connection === $connection,
        ));
    }

    public static function innermostOn(string $connection): ?DatabaseTransactionRecord
    {
        $open = self::on($connection);

        return $open === [] ? null : $open[count($open) - 1];
    }

    /**
     * Calls $committed at the last commit of $open, at once where it is empty. At the first rollback of any it calls
     * $rolledBack with that one's connection, and $committed never. What either throws is let out, and Laravel then
     * calls none of the callbacks after it.
     *
     * @param  list<DatabaseTransactionRecord>  $open
     * @param  Closure(): mixed  $committed
     * @param  (Closure(string): mixed)|null  $rolledBack
     */
    public static function after(array $open, Closure $committed, ?Closure $rolledBack = null): void
    {
        if ($open === []) {
            $committed();

            return;
        }

        $left = count($open);
        foreach ($open as $transaction) {
            $transaction->addCallback(function () use (&$left, $committed) {
                if (--$left === 0) {
                    $committed();
                }
            });

            foreach ($rolledBack === null ? [] : self::withOuters($transaction) as $hooked) {
                $hooked->addCallbackForRollback(function () use (&$left, $rolledBack, $hooked) {
                    if ($left > 0) {
                        $left = 0;
                        self::endWithRoot($hooked);
                        $rolledBack($hooked->connection);
                    }
                });
            }
        }
    }

    /**
     * $transaction and those it is in. Not every supported Laravel tells a committed savepoint of its outer's rollback,
     * so the outers tell of it. One begun in a callback of a rollback has an outer that is open no more: left out.
     *
     * @return list<DatabaseTransactionRecord>
     */
    private static function withOuters(DatabaseTransactionRecord $transaction): array
    {
        $open = self::all();
        $hooked = [$transaction];
        for ($outer = $transaction->parent; $outer !== null; $outer = $outer->parent) {
            if (in_array($outer, $open, true)) {
                $hooked[] = $outer;
            }
        }

        return $hooked;
    }

    /**
     * Takes the transactions of a root that is being rolled back off Laravel's lists; $rolledBack, whose callback runs,
     * is one of them. Laravel does so after the callbacks: what one of them commits or puts off to a commit would else
     * meet them. A savepoint rolled back alone is off the lists by then, and its root stays.
     */
    private static function endWithRoot(DatabaseTransactionRecord $rolledBack): void
    {
        $manager = app('db.transactions');
        $lists = [$manager->getPendingTransactions(), $manager->getCommittedTransactions()];
        if (! $lists[0]->containsStrict($rolledBack) && ! $lists[1]->containsStrict($rolledBack)) {
            return;
        }

        foreach ($lists as $list) {
            $list->forget($list->where('connection', $rolledBack->connection)->keys());
        }
    }
}
