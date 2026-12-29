<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ExactMatch
{
    /**
     * The first row of the query whose column is exactly the value, or null. A collation that ignores case, accents or
     * trailing blanks (MySQL's and MariaDB's do) finds other rows too: the database narrows, the value as stored decides.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $columns
     * @return TModel|null
     */
    public static function first(Builder $query, string $column, #[\SensitiveParameter] string $value, array $columns = ['*']): ?Model
    {
        return $query->where($column, $value)->get($columns)->first(fn (Model $row) => $row->getAttribute($column) === $value);
    }
}
