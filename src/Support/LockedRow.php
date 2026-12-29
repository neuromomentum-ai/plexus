<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A row held until the open transaction ends, read as committed. */
final class LockedRow
{
    /**
     * The query's row, locked; null where it finds none. It writes first: SQLite refuses at once a transaction that
     * reads before it writes where another process commits in between.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $row  a query that finds one row at most
     * @param  array<string, mixed>  $same  a column with the value it has already, for that write
     * @return TModel|null
     */
    public static function first(Builder $row, array $same): ?Model
    {
        $row->clone()->update($same);

        return $row->clone()->useWritePdo()->lockForUpdate()->first();
    }
}
