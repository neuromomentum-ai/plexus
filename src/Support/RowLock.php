<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A read's row lock in the words of its database. */
final class RowLock
{
    /**
     * The query locked: on MySQL and MariaDB for update (`$mysql` true) or shared, on PostgreSQL by the clause
     * `$pgsql`. Null where no lock is taken: a driver not named here, as SQLite, or a null for that database.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $read
     * @return Builder<TModel>|null
     */
    public static function of(Builder $read, ?bool $mysql, ?string $pgsql = null): ?Builder
    {
        return match ($read->getModel()->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => $mysql === null ? null : $read->lock($mysql),
            'pgsql' => $pgsql === null ? null : $read->lock($pgsql),
            default => null,
        };
    }
}
