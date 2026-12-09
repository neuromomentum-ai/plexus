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
     * Keys sorted at every level by their bytes (SORT_STRING, as strcmp() orders them, whatever the locale); lists keep
     * their order. Two keys are never equal and the order is total, so the same content gives the same order whatever
     * order its keys arrived in, numeric or not. Before, the hashes sorted as ksort() does by default, which orders two
     * numeric keys ("1e3", "2e1", a name of digits) as numbers; where no level holds two of them both sort the same, so
     * every hash of such content is the one it had.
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
     * One level's keys in the order a stored version was written in, for what is read back from a JSON column: MySQL
     * gives an object's keys back length-first, the others as written. A level is left exactly as it is when it is in
     * order by bytes, as sorted() writes it now, or under <=>, as ksort()'s default wrote it before: a version stored
     * then, read where its text's order is kept, gives the prompt it always gave. Any other level is sorted by bytes.
     * A level of 1024 keys or more is returned as given, unchecked and unsorted (on MySQL it keeps MySQL's order):
     * from 1024 on, zend_sort's choice of pivot under ksort()'s default, which is not transitive ("2e1" before "1e3"
     * as numbers, "1e3" before "1f" before "2e1" as text), can leave a neighbouring pair of its own result out of order
     * under <=>, and such a level is not in order by bytes either, so it cannot be told from a level to sort. A classify
     * node's labels are capped at 20; its classes and a version's knowledge bases are not.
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
