<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Database\Eloquent\Model;

final class Json
{
    /** An array that is empty or no list: JSON's {} decodes to an empty one. */
    public static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    /**
     * A stored JSON column of the row as its text decodes it, an object kept as an object; null where it holds no
     * text.
     */
    public static function stored(Model $row, string $column): mixed
    {
        $text = $row->getAttributes()[$column] ?? null;

        return is_string($text) ? json_decode($text) : null;
    }

    /**
     * The value with a stdClass for each empty array at one of the paths, so it encodes as {} not []. A path is
     * dot-separated segments: "$" is the value itself, "*" any one key or index; it matches exactly. Only arrays are
     * walked and only [] is replaced; an object the caller gave is returned as it is.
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
