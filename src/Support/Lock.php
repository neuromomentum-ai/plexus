<?php

namespace NeuroMomentum\Plexus\Support;

use Closure;
use Illuminate\Database\Connection;
use NeuroMomentum\Plexus\Exceptions\LockNotTaken;
use Throwable;

/**
 * A lock by name held by the database server, with no table. MariaDB and MySQL: `GET_LOCK`, waited for $seconds, let go
 * after the closure. PostgreSQL: an advisory lock, waited for without a bound, let go when the transaction (the host's,
 * inside one) commits. Others: none. A lock not had, or whose statement throws, is reported; the closure runs anyway.
 */
class Lock
{
    public const WAIT_SECONDS = 5;

    public function __construct(private readonly int $seconds = self::WAIT_SECONDS) {}

    /** Runs $then holding the name of $what; what it returns is returned, what it throws is let out after the release. */
    public function hold(string $what, Closure $then): mixed
    {
        $connection = self::connection();
        $name = self::name($what);

        switch ($connection->getDriverName()) {
            case 'mysql':
            case 'mariadb':
                try {
                    $row = $connection->selectOne('select GET_LOCK(?, ?) as held', [$name, $this->seconds], false);
                } catch (Throwable $e) {
                    report($e);

                    return $then();
                }
                if ((int) ($row->held ?? 0) !== 1) {
                    report(new LockNotTaken($what, $this->seconds));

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
                            $connection->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$name]);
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
