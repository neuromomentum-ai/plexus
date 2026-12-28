<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * That a table a later migration made is there, remembered in the default cache store for good, so a request asks the
 * schema only until it has seen the table once. A missing key, a store that forgets it or one that throws mean
 * "ask the schema again", never "no table".
 */
final class RememberedTables
{
    /** Whether the table is there: yes when the store remembers it, else what $check answers, remembered when yes. */
    public static function there(string $key, callable $check): bool
    {
        try {
            if (Cache::get($key) === true) {
                return true;
            }
        } catch (Throwable $e) {
            report($e);

            return $check();
        }

        $there = $check();
        if ($there) {
            try {
                Cache::forever($key, true);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $there;
    }

    /**
     * Whether the model's table is there, remembered as there() does. A check that throws is reported and answers no.
     *
     * @param  class-string<Model>  $model
     */
    public static function tableThere(string $key, string $model): bool
    {
        return self::inSchemaOf($key, $model, fn (Builder $schema, string $table) => $schema->hasTable($table));
    }

    /**
     * Whether the model's table has the column, remembered as there() does. A check that throws is reported and answers
     * no.
     *
     * @param  class-string<Model>  $model
     */
    public static function columnThere(string $key, string $model, string $column): bool
    {
        return self::inSchemaOf($key, $model, fn (Builder $schema, string $table) => $schema->hasColumn($table, $column));
    }

    /**
     * @param  class-string<Model>  $model
     * @param  callable(Builder, string): bool  $ask  of the schema on the model's connection, about its table
     */
    private static function inSchemaOf(string $key, string $model, callable $ask): bool
    {
        return self::there($key, function () use ($model, $ask) {
            try {
                $row = new $model;

                return $ask($row->getConnection()->getSchemaBuilder(), $row->getTable());
            } catch (Throwable $e) {
                report($e);

                return false;
            }
        });
    }
}
