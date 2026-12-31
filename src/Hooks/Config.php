<?php

namespace NeuroMomentum\Plexus\Hooks;

use NeuroMomentum\Plexus\Dashboard\Address;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Support\PublicAddress;

/**
 * The only reader of `plexus.hooks`, its address through PublicAddress. Each sub-key is defaulted by itself, as a
 * host's config is merged one level deep. Nothing here throws.
 */
final class Config
{
    public const MAX_PATH = PublicAddress::MAX_PATH;

    /** The most a body may be allowed to be: 256 KiB. A hook's input is stored on the run and on its first step, and a body near 10 MiB costs more than PHP's default memory to decode. */
    public const MAX_BYTES = 262144;

    /** The path the route is registered under: null when none is named, and null when the one named has a fault. */
    public static function path(): ?string
    {
        return self::address()->path();
    }

    /** Why a path that was named registers nothing; null when none is named or the one named is sound. */
    public static function fault(): ?string
    {
        return self::address()->fault();
    }

    public static function domain(): ?string
    {
        return self::address()->domain();
    }

    /** @return list<mixed> the host's own middleware, none by default; nothing a host named is dropped */
    public static function middleware(): array
    {
        return self::address()->middleware();
    }

    /** The longest body taken, in bytes: at least 1 and at most 256 KiB, whatever is configured, with no fault. */
    public static function maxBytes(): int
    {
        $bytes = config('plexus.hooks.max_bytes') ?? JsonBody::RUN_BYTES;

        if (is_string($bytes) && is_numeric($bytes)) {
            $bytes = (float) $bytes;
        }

        if (! is_int($bytes) && ! is_float($bytes) || (is_float($bytes) && is_nan($bytes))) {
            return 1;
        }

        return (int) max(1, min(self::MAX_BYTES, $bytes));
    }

    /** Whether the dashboard registers its routes. */
    public static function dashboardIsOn(): bool
    {
        return Address::isOn();
    }

    private static function address(): PublicAddress
    {
        return PublicAddress::of('plexus.hooks');
    }
}
