<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Support\Str;
use NeuroMomentum\Plexus\Dashboard\Address;

/**
 * A public path of the package's own, with its domain and middleware, read from one group of the configuration. A path
 * is read exactly as written: one with a fault says why (fault()) and never throws, which at boot would end every page.
 */
final class PublicAddress
{
    /** Segments of ASCII letters, digits, - and _, one slash between them: no dot, no brace, no blank, no edge slash. */
    private const PATH = '/\A[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*\z/';

    public const MAX_PATH = 100;

    private const OFF = 'No address answers on this host: ';

    private const STALE_ROUTES = 'its cached routes hold none; cache them again.';

    /** A host name: letters, digits, dots and hyphens alone, so no brace (a route parameter), slash, colon or blank. */
    private const HOST = '/\A[A-Za-z0-9.-]+\z/';

    private function __construct(private readonly string $group) {}

    /** The address of a group, named as config() names it: `plexus.hooks`. */
    public static function of(string $group): self
    {
        return new self($group);
    }

    /** The path a route is registered under: null when none is named, and null when the one named has a fault. */
    public function path(): ?string
    {
        return $this->fault() === null && $this->named() ? config("{$this->group}.path") : null;
    }

    /** Why a path that was named registers nothing; null when none is named or the one named is sound. */
    public function fault(): ?string
    {
        if (! $this->named()) {
            return null;
        }

        $path = config("{$this->group}.path");

        if (! is_string($path)) {
            return "{$this->group}.path must be a string.";
        }

        if (strlen($path) > self::MAX_PATH || preg_match(self::PATH, $path) !== 1) {
            return "{$this->group}.path must be segments of letters, digits, - or _ with one slash between them, at most 100 characters.";
        }

        if ($this->domainFault()) {
            // The example is a host named for the group: hooks.example.com for `plexus.hooks`.
            $example = Str::after($this->group, '.').'.example.com';

            return "{$this->group}.domain must be a host name, as {$example}, or null.";
        }

        if ($this->underTheDashboard($path)) {
            return "{$this->group}.path may not be the dashboard's path or lie under it.";
        }

        return null;
    }

    public function domain(): ?string
    {
        $domain = config("{$this->group}.domain");

        return is_string($domain) && preg_match(self::HOST, $domain) === 1 ? $domain : null;
    }

    /** @return list<mixed> the host's own middleware, none by default; nothing a host named is dropped */
    public function middleware(): array
    {
        $middleware = config("{$this->group}.middleware");

        return match (true) {
            $middleware === null => [],
            is_array($middleware) => $middleware,
            default => [$middleware],
        };
    }

    /**
     * Why no address answers on this host, where its route is not registered: the configuration's fault, no path for
     * those it serves, or cached routes that hold none.
     */
    public static function whyOff(?string $fault, ?string $path, string $serves): string
    {
        $unnamed = "its configuration names no path for {$serves}.";

        return self::OFF.($fault ?? ($path === null ? $unnamed : self::STALE_ROUTES));
    }

    /** Whether a path is a prefix or lies under it, the root's '' holding every path. Compared as written. */
    public static function liesUnder(string $path, string $prefix): bool
    {
        return $prefix === '' || $path === $prefix || str_starts_with($path, $prefix.'/');
    }

    /** Whether two addresses may answer on one host: not when both name a domain and the two differ, case aside. */
    public static function mayShareHost(?string $one, ?string $other): bool
    {
        return $one === null || $other === null || strtolower($one) === strtolower($other);
    }

    /** Whether `domain` is something other than no domain or a host name: then the address is off. */
    private function domainFault(): bool
    {
        $domain = config("{$this->group}.domain");

        return ! ($domain === null || $domain === '' || (is_string($domain) && preg_match(self::HOST, $domain) === 1));
    }

    /** Whether a path is named at all: null, false and '' name none, and off is no fault. */
    private function named(): bool
    {
        $path = config("{$this->group}.path");

        return $path !== null && $path !== false && $path !== '';
    }

    /** Whether the dashboard could answer at the same address on the same host. */
    private function underTheDashboard(string $path): bool
    {
        // The dashboard's own keys are a host's to write too: what its reader cannot take as a path is a dashboard off.
        $dashboardPath = PlexusConfig::path();
        if (is_array($dashboardPath) || is_object($dashboardPath)) {
            return false;
        }
        // A dashboard that is off, or at the root with no domain (which the routes read as off), holds no address.
        if (! Address::isOn()) {
            return false;
        }

        $dashboardDomain = PlexusConfig::domain();
        $dashboardDomain = is_string($dashboardDomain) && $dashboardDomain !== '' ? $dashboardDomain : null;

        return self::mayShareHost($dashboardDomain, $this->domain())
            && self::liesUnder($path, (string) Address::prefix());
    }
}
