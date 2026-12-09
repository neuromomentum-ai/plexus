<?php

namespace NeuroMomentum\Plexus\Support;

final class Json
{
    /**
     * The value with a stdClass in place of each empty array found at one of the paths, so that it encodes as {} where
     * it would encode as []. A path is dot-separated segments: "$" alone is the value itself, "*" is any one key or list
     * index, and a path matches a position exactly, with the same number of segments. Only arrays are walked: an object
     * the caller gave is returned as it is, never entered or changed. Only an array that is exactly [] is replaced; every
     * other value comes back identical and no key changes its place.
     *
     * @param  list<string>  $paths
     */
    public static function objectsAt(mixed $value, array $paths): mixed
    {
        $segments = [];
        foreach ($paths as $path) {
            $segments[] = $path === '$' ? [] : explode('.', $path);
        }

        return self::walk($value, $segments);
    }

    /** @param  list<list<string>>  $paths  The segments still to match from this position; an empty list means here. */
    private static function walk(mixed $value, array $paths): mixed
    {
        if (! is_array($value) || $paths === []) {
            return $value;
        }

        if ($value === []) {
            foreach ($paths as $path) {
                if ($path === []) {
                    return new \stdClass;
                }
            }

            return $value;
        }

        foreach ($value as $key => $item) {
            $below = [];
            foreach ($paths as $path) {
                if ($path !== [] && ($path[0] === '*' || $path[0] === (string) $key)) {
                    $below[] = array_slice($path, 1);
                }
            }
            if ($below !== []) {
                $value[$key] = self::walk($item, $below);
            }
        }

        return $value;
    }
}
