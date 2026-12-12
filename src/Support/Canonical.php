<?php

namespace NeuroMomentum\Plexus\Support;

/**
 * The text every hash is taken of. It is given arrays only and encodes without JSON_PRESERVE_ZERO_FRACTION, so a hash is
 * blind to 1 against 1.0 and, decoded associatively, to [] against {}: the same content in either form gives the same hash, and a model that
 * keeps a zero fraction in its column (see KeepsJson) moves no stored hash.
 */
final class Canonical
{
    /**
     * Keys sorted at every level by their bytes (SORT_STRING, whatever the locale); lists keep their order. The order
     * is total, so equal content gives equal order. It differs from ksort()'s default only where a level holds two
     * numeric keys ("1e3", "2e1", a name of digits), which ksort() sorts as numbers.
     */
    public static function sorted(array $value, int $flags = SORT_STRING): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sorted($item, $flags);
            }
        }
        if (! array_is_list($value)) {
            ksort($value, $flags);
        }

        return $value;
    }

    /**
     * One level's keys in the order a stored version was written in, read back from a JSON column (MySQL returns keys
     * length-first). A level in byte order, or under <=> (ksort()'s default), stays; any other is sorted by bytes. From
     * 1024 keys on it is returned as given: there ksort()'s own result may be out of order under <=>.
     */
    public static function inKeyOrder(array $value): array
    {
        if (count($value) >= 1024
            || self::inOrder($value, fn (int|string $a, int|string $b) => strcmp((string) $a, (string) $b))
            || self::inOrder($value, fn (int|string $a, int|string $b) => $a <=> $b)) {
            return $value;
        }
        ksort($value, SORT_STRING);

        return $value;
    }

    /** Whether no neighbouring pair of keys is out of order under $compare. */
    private static function inOrder(array $value, \Closure $compare): bool
    {
        $previous = null;
        foreach (array_keys($value) as $index => $key) {
            if ($index > 0 && $compare($previous, $key) > 0) {
                return false;
            }
            $previous = $key;
        }

        return true;
    }

    /** The one text a hash is taken of: the same content always gives the same bytes, in whatever order its keys came. */
    public static function json(array $value): string
    {
        return json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
