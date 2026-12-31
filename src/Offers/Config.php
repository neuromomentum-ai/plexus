<?php

namespace NeuroMomentum\Plexus\Offers;

use NeuroMomentum\Plexus\Hooks\Config as Hooks;
use NeuroMomentum\Plexus\Support\PositiveInt;
use NeuroMomentum\Plexus\Support\PublicAddress;

/** The only reader of `plexus.mcp`: the address outside agents call, and how long a call waits for its run. */
final class Config
{
    /** The seconds a call waits for its run when none are set, and the most it may be set to wait. */
    public const WAIT = 50;

    public const LONGEST_WAIT = 120;

    public static function path(): ?string
    {
        return self::fault() === null ? self::address()->path() : null;
    }

    public static function fault(): ?string
    {
        return self::address()->fault()
            ?? (self::onTheHooks() ? "plexus.mcp.path may not be the hooks' path or lie under it." : null);
    }

    public static function domain(): ?string
    {
        return self::address()->domain();
    }

    /** @return list<mixed> */
    public static function middleware(): array
    {
        return self::address()->middleware();
    }

    /** The seconds a call waits, from 0 (no wait) to 120; 50 for anything else. */
    public static function wait(): int
    {
        $written = config('plexus.mcp.wait');

        if (in_array($written, [0, 0.0, '0'], true)) {
            return 0;
        }

        $seconds = PositiveInt::of($written);

        return $seconds !== null && $seconds <= self::LONGEST_WAIT ? $seconds : self::WAIT;
    }

    /** Whether the hooks' address, when it is on, holds this one on a host both may answer on. */
    private static function onTheHooks(): bool
    {
        $path = self::address()->path();
        $hooks = Hooks::path();

        return $path !== null && $hooks !== null
            && PublicAddress::mayShareHost(Hooks::domain(), self::domain())
            && PublicAddress::liesUnder($path, $hooks);
    }

    private static function address(): PublicAddress
    {
        return PublicAddress::of('plexus.mcp');
    }
}
