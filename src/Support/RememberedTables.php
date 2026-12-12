<?php

namespace NeuroMomentum\Plexus\Support;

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
}
