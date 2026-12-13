<?php

namespace NeuroMomentum\Plexus\Support;

use Closure;
use Illuminate\Database\Connection;
use NeuroMomentum\Plexus\Exceptions\LockNotTaken;
use Throwable;

/**
 * A lock by name held by the database server, with no table; within() bounds the wait. MariaDB and MySQL: `GET_LOCK`,
 * waited for $seconds, let go after the closure. PostgreSQL: an advisory lock, else waited for without a bound, let go
 * when the transaction (the host's, inside one) commits. Others: none. One not had is reported; the closure runs.
 */
class Lock
{
    public const WAIT_SECONDS = 5;

    /** The seconds of the innermost within(), or null. */
    private static ?int $patience = null;

    public function __construct(private readonly int $seconds = self::WAIT_SECONDS) {}

    /**
     * Answers what $then answers; while it runs, no lock is waited for longer than $seconds (1 at the least), or than
     * an outer within() allows.
     */
    public static function within(int $seconds, Closure $then): mixed
    {
        $outer = self::$patience;
        self::$patience = min(max(1, $seconds), $outer ?? PHP_INT_MAX);
        try {
            return $then();
        } finally {
            self::$patience = $outer;
        }
    }

    /** Runs $then holding the name of $what; its answer is returned, what it throws is let out after the release. */
    public function hold(string $what, Closure $then): mixed
    {
        $connection = self::connection();
        $name = self::name($what);
        $seconds = min($this->seconds, self::$patience ?? $this->seconds);

        switch ($connection->getDriverName()) {
            case 'mysql':
            case 'mariadb':
                try {
                    $row = $connection->selectOne('select GET_LOCK(?, ?) as held', [$name, $seconds], false);
                } catch (Throwable $e) {
                    report($e);

                    return $then();
                }
                if ((int) ($row->held ?? 0) !== 1) {
                    report(new LockNotTaken($what, $seconds));

                    return $then();
                }
                try {
                    return $then();
                } finally {
                    try {
                        $connection->select('select RELEASE_LOCK(?)', [$name], false);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            case 'pgsql':
                $failed = null;
                try {
                    return $connection->transaction(function () use ($connection, $name, $then, &$failed) {
                        try {
                            self::takeAdvisory($connection, $name);
                        } catch (Throwable $e) {
                            $failed = $e;

                            throw $e;
                        }

                        return $then();
                    });
                } catch (Throwable $e) {
                    // The closure's own exception is let out; so is one thrown after the closure ran.
                    if ($failed === null) {
                        throw $e;
                    }
                    // The lock statement failed and the closure never ran. What came out may be that failure, or
                    // another one made of it (a rollback that failed, a deadlock inside a host's transaction).
                    if ($e !== $failed) {
                        report($e);
                    }
                }
                // The transaction the statement ran in was rolled back or is lost; the closure runs outside it.
                report($failed);

                return $then();
            default:
                return $then();
        }
    }

    /**
     * Waits for the name; inside within() under a lock_timeout of its seconds, put back for what the transaction does
     * next. A bound of the host's own that is no longer is left as it is.
     */
    private static function takeAdvisory(Connection $connection, string $name): void
    {
        $take = fn () => $connection->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$name]);
        if (self::$patience === null) {
            $take();

            return;
        }

        // Both in milliseconds; 0 is no bound.
        $within = self::$patience * 1000;
        $was = (int) $connection->selectOne("select setting from pg_settings where name = 'lock_timeout'")->setting;
        if ($was > 0 && $was <= $within) {
            $take();

            return;
        }

        $bound = fn (int $timeout) => $connection->select("select set_config('lock_timeout', ?, true)", [(string) $timeout]);
        $bound($within);
        $take();
        $bound($was);
    }

    /** The server's name for a lock: unique per database and table prefix, 47 characters (MySQL allows 64). */
    public static function name(string $what): string
    {
        $connection = self::connection();

        return 'plexus:'.sha1($connection->getDatabaseName().'|'.$connection->getTablePrefix().'|'.$what);
    }

    private static function connection(): Connection
    {
        return PlexusConfig::db();
    }
}
