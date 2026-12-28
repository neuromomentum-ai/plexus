<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * The time a row's save stores in `updated_at`. The column holds seconds, so the stored time must strictly increase,
 * or a page that read it would pass the check of that time and write over the save.
 */
final class SaveTime
{
    /** When the row was saved last, in seconds since the epoch; null when it holds no time, or one that cannot be read. */
    public static function of(Model $row): ?int
    {
        try {
            return $row->updated_at?->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /** When the row was saved last, ISO 8601 in UTC ending +00:00; null when it holds no time, or one that cannot be read. */
    public static function spelled(Model $row): ?string
    {
        try {
            return UtcSeconds::withOffset($row->updated_at);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Fills the row and saves it with the clock's time, or with $latest plus a second when the clock's is not after it.
     *
     * @param  array<string, mixed>  $values
     */
    public static function save(Model $row, array $values, ?int $latest): void
    {
        if (self::of($row) === null) {
            // A stored time that cannot be read is none: the save writes over it, and Eloquent never compares the new
            // time with it, which would throw.
            $row->setRawAttributes(['updated_at' => null] + $row->getAttributes(), true);
        }
        $row->fill($values);
        $now = $row->freshTimestamp();
        $row->setUpdatedAt($latest !== null && $now->getTimestamp() <= $latest ? $now->copy()->setTimestamp($latest + 1) : $now);
        $row->save();
    }
}
