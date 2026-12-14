<?php

namespace NeuroMomentum\Plexus\Triggers;

use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Canonical;
use Throwable;

/** The trigger a version starts at, when it is a record's or an event's. Read from the stored graph and components. */
final class Trigger
{
    /** Node type to kind; a kind is also the run's triggered_by, and the config's key that names the source. */
    public const KINDS = ['trigger.record' => StartedBy::RECORD, 'trigger.event' => StartedBy::EVENT];

    /** The fewest and the most seconds whose events a trigger may make one run of. */
    public const WINDOW_LEAST = 1;

    public const WINDOW_MOST = 3600;

    public const BAD_WINDOW = 'coalesce_seconds must be a whole number from '.self::WINDOW_LEAST.' to '.self::WINDOW_MOST.', or be left out';

    /**
     * @param  list<string>  $on  a record's events; [] for an event
     * @param  ?string  $held  the source's version as the version's components hold it
     * @param  list<mixed>  $when  the conditions as stored; [] when there are none or they are no list
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $source,
        public readonly array $config,
        public readonly array $on,
        public readonly ?string $held,
        public readonly array $when,
        public readonly ?int $coalesce,
    ) {}

    /** Null when the version starts at another kind of trigger or its stored graph cannot be read. Never throws. */
    public static function of(Version $version): ?self
    {
        $type = $version->startsAt(app(Registry::class));
        $kind = self::KINDS[$type ?? ''] ?? null;
        if ($kind === null) {
            return null;
        }

        $config = null;
        foreach ($version->graph['nodes'] as $node) {
            if (is_array($node) && ($node['type'] ?? null) === $type) {
                $config = $node['config'] ?? null;
            }
        }
        $source = is_array($config) ? ($config[$kind] ?? null) : null;
        if (! is_string($source) || $source === '') {
            return null;
        }
        $on = $kind === StartedBy::RECORD ? self::events($config['on'] ?? null) : [];
        if ($on === null) {
            return null;
        }

        try {
            $host = $version->host;
        } catch (Throwable) {
            return null;
        }
        $held = is_array($host) ? ($host["{$kind}:{$source}"] ?? null) : null;

        $when = $config['when'] ?? null;

        return new self(
            $kind,
            $source,
            $config,
            $on,
            is_string($held) ? $held : null,
            is_array($when) && array_is_list($when) ? $when : [],
            self::window($config['coalesce_seconds'] ?? null),
        );
    }

    /** The seconds when they are a window a trigger may have, else null. */
    public static function window(mixed $seconds): ?int
    {
        return is_int($seconds) && $seconds >= self::WINDOW_LEAST && $seconds <= self::WINDOW_MOST ? $seconds : null;
    }

    /** Whether a firing's input meets every condition. */
    public function holds(#[\SensitiveParameter] array $input): bool
    {
        return Conditions::hold($this->when, $input);
    }

    /** What a mode is given to: the node's whole config and the source's version as the version holds it. */
    public function mark(): string
    {
        return hash('sha256', Canonical::json([
            'type' => array_search($this->kind, self::KINDS, true),
            'config' => $this->config,
            'source' => $this->held,
        ]));
    }

    /** "record:orders", "event:order-paid": the run's caller, and the source's name among a version's components. */
    public function caller(): string
    {
        return "{$this->kind}:{$this->source}";
    }

    /** The key a refused run of this trigger is stored under: one a reason and a minute, in UTC. */
    public function refusedKey(Refusal $refusal): string
    {
        return "{$this->caller()}:refused:{$refusal->reason}:".now('UTC')->format('Y-m-d\TH:i');
    }

    /** The source's version as a draft made now would hold it; null when it would hold none. */
    public function current(Registry $registry): ?string
    {
        return $registry->versionsFor([$this->caller()])[$this->caller()] ?? null;
    }

    /** The source is not registered now, or a draft made now would not hold the version this one holds. */
    public function differs(Registry $registry): bool
    {
        $registered = $this->kind === StartedBy::RECORD ? $registry->hasRecord($this->source) : $registry->hasEvent($this->source);

        return ! $registered || $this->current($registry) !== $this->held;
    }

    /** @return list<string>|null null when it is no list of at least one name */
    private static function events(mixed $on): ?array
    {
        return is_array($on) && array_is_list($on) && $on !== [] && array_filter($on, is_string(...)) === $on ? $on : null;
    }
}
