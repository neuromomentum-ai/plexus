<?php

namespace NeuroMomentum\Plexus\Http;

/** The two rules the dashboard's addresses read a row's id by, so the controllers that name a row cannot drift. */
final class AddressId
{
    /** An id as the database gives it: no leading zero, 1 to 18 digits. A pattern to put between anchors. */
    public const STRICT = '[1-9]\d{0,17}';

    /**
     * Whether an id in an address can be a row's id: digits alone, 1 to 18 of them, a leading zero read as any other
     * digit. Longer is no id: it would not fit an integer.
     */
    public static function reads(string $id): bool
    {
        return ctype_digit($id) && strlen($id) <= 18;
    }

    /** Whether a value is an id that this package gave out and gets back: the strict rule, and nothing around it. */
    public static function strict(string $value): bool
    {
        return preg_match('/\A'.self::STRICT.'\z/', $value) === 1;
    }
}
