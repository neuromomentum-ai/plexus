<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * That a table a later migration made is there (a settings table, the table of waits), remembered in the application's
 * default cache store for good, so a request asks the schema only until the table has been seen once. Only a table seen
 * is remembered: a key that is missing, a store that forgets it (the array store, cache:clear) and a store that throws
 * all mean "ask the schema again", never "no table".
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
}
