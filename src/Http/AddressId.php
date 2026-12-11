<?php

namespace NeuroMomentum\Plexus\Http;

/** The one rule the dashboard's addresses read a row's id by, so the controllers that name a row cannot drift. */
final class AddressId
{
    /**
     * Whether an id in an address can be a row's id: digits alone, 1 to 18 of them, a leading zero read as any other
     * digit. Longer is no id: it would not fit an integer.
     */
    public static function reads(string $id): bool
    {
        return ctype_digit($id) && strlen($id) <= 18;
    }
}
