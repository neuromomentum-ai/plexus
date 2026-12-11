<?php

namespace NeuroMomentum\Plexus\Hooks;

use NeuroMomentum\Plexus\Dashboard\Address;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * The only reader of `plexus.hooks`. Each sub-key is defaulted here by itself: a host's config is merged one level
 * deep, so a host that sets one sub-key, or has no `hooks` key at all, must still read the other defaults.
 *
 * The address is public, so a path is read exactly as written, never mended: a path with a fault registers nothing
 * and says why (fault()), and never throws, since a throw at boot would take a live host's every page down.
 */
final class Config
{
    /** Segments of ASCII letters, digits, - and _, one slash between them: no dot, no brace, no blank, no edge slash. */
    public const PATH = '/\A[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*\z/';

    public const MAX_PATH = 100;

    /** A host name: letters, digits, dots and hyphens alone, so no brace (a route parameter), slash, colon or blank. */
    public const HOST = '/\A[A-Za-z0-9.-]+\z/';

    /** The most a body may be allowed to be: 256 KiB. A hook's input is stored on the run and on its first step, and a body near 10 MiB costs more than PHP's default memory to decode. */
    public const MAX_BYTES = 262144;

    /** The path the route is registered under: null when none is named, and null when the one named has a fault. */
    public static function path(): ?string
    {
        return self::fault() === null && self::named() ? config('plexus.hooks.path') : null;
    }

    /** Why a path that was named registers nothing; null when none is named or the one named is sound. */
    public static function fault(): ?string
    {
        if (! self::named()) {
            return null;
        }

        $path = config('plexus.hooks.path');

        if (! is_string($path)) {
            return 'plexus.hooks.path must be a string.';
        }

        if (strlen($path) > self::MAX_PATH || preg_match(self::PATH, $path) !== 1) {
            return 'plexus.hooks.path must be segments of letters, digits, - or _ with one slash between them, at most 100 characters.';
        }

        if (self::domainFault()) {
            return 'plexus.hooks.domain must be a host name, as hooks.example.com, or null.';
        }

        if (self::underTheDashboard($path)) {
            return "plexus.hooks.path may not be the dashboard's path or lie under it.";
        }

        return null;
    }

    public static function domain(): ?string
    {
        $domain = config('plexus.hooks.domain');

        return is_string($domain) && preg_match(self::HOST, $domain) === 1 ? $domain : null;
    }

    /** @return list<mixed> the host's own middleware, none by default; nothing a host named is dropped */
    public static function middleware(): array
    {
        $middleware = config('plexus.hooks.middleware');

        return match (true) {
            $middleware === null => [],
            is_array($middleware) => $middleware,
            default => [$middleware],
        };
    }

    /** The longest body taken, in bytes: at least 1 and at most 256 KiB, whatever is configured, with no fault. */
    public static function maxBytes(): int
    {
        $bytes = config('plexus.hooks.max_bytes') ?? 65536;

        if (is_string($bytes) && is_numeric($bytes)) {
            $bytes = (float) $bytes;
        }

        if (! is_int($bytes) && ! is_float($bytes) || (is_float($bytes) && is_nan($bytes))) {
            return 1;
        }

        return (int) max(1, min(self::MAX_BYTES, $bytes));
    }

    /** Whether `hooks.domain` is something other than no domain or a host name: then hooks are off. */
    private static function domainFault(): bool
    {
        $domain = config('plexus.hooks.domain');

        return ! ($domain === null || $domain === '' || (is_string($domain) && preg_match(self::HOST, $domain) === 1));
    }

    /** Whether a path is named at all: null, false and '' name none, and off is no fault. */
    private static function named(): bool
    {
        $path = config('plexus.hooks.path');

        return $path !== null && $path !== false && $path !== '';
    }

    /**
     * Whether the dashboard registers its routes: the one test the service provider makes, read here once for both.
     * A path that is off is off; the root is on only with a domain of its own, and a domain is read as PHP reads
     * it, so that '0' is none.
     */
    public static function dashboardIsOn(): bool
    {
        $prefix = Address::prefix();

        return $prefix !== null && ($prefix !== '' || (bool) PlexusConfig::domain());
    }

    /**
     * Whether the dashboard could answer at the same address on the same host: the path is its prefix, begins with
     * its prefix and a slash, or is anything at all when it sits at the root. Compared as written, as a route is.
     */
    private static function underTheDashboard(string $path): bool
    {
        // The dashboard's own keys are a host's to write too: what its reader cannot take as a path is a dashboard off.
        $dashboardPath = PlexusConfig::path();
        if (is_array($dashboardPath) || is_object($dashboardPath)) {
            return false;
        }
        // A dashboard that is off, or at the root with no domain (which the routes read as off), holds no address.
        if (! self::dashboardIsOn()) {
            return false;
        }

        $prefix = (string) Address::prefix();
        $dashboardDomain = PlexusConfig::domain();
        $dashboardDomain = is_string($dashboardDomain) && $dashboardDomain !== '' ? $dashboardDomain : null;

        $hooksDomain = self::domain();
        if ($dashboardDomain !== null && $hooksDomain !== null && strtolower($dashboardDomain) !== strtolower($hooksDomain)) {
            return false;
        }

        return $prefix === '' || $path === $prefix || str_starts_with($path, $prefix.'/');
    }
}
