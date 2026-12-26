<?php

namespace NeuroMomentum\Plexus\Triggers;

use Illuminate\Support\Arr;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Canonical;
use Throwable;

/** The trigger a version starts at, when it is a record's, an event's or a flow's end. Read from the stored graph and components. */
final class Trigger
{
    /** Node type to kind; a kind is also the run's triggered_by, and the config's key that names the source. */
    public const KINDS = ['trigger.record' => StartedBy::RECORD, 'trigger.event' => StartedBy::EVENT, 'trigger.flow' => StartedBy::FLOW];

    /** The fewest and the most seconds whose events a trigger may make one run of. */
    public const WINDOW_LEAST = 1;

    public const WINDOW_MOST = 3600;

    public const BAD_WINDOW = 'coalesce_seconds must be a whole number from '.self::WINDOW_LEAST.' to '.self::WINDOW_MOST.', or be left out';

    /**
     * @param  array<string, mixed>  $config  the node's config as stored
     * @param  list<string>  $on  a record's events, or a flow's endings in FlowTrigger::ENDINGS' order; [] for an event
     * @param  list<mixed>  $when  the conditions as stored; [] when there are none or they are no list
     * @param  list<string>  $paths  the paths of a flow's output that may go; [] for the other kinds
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $source,
        public readonly array $config,
        public readonly array $on,
        public readonly ?string $held,
        public readonly array $when,
        public readonly ?int $coalesce,
        public readonly array $paths,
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
        $on = match ($kind) {
            StartedBy::RECORD => self::events($config['on'] ?? null),
            StartedBy::FLOW => self::endings($config['on'] ?? null),
            default => [],
        };
        if ($on === null) {
            return null;
        }

        try {
            $host = $version->host;
        } catch (Throwable) {
            return null;
        }
        $flow = $kind === StartedBy::FLOW;
        // A flow trigger takes nothing from the components: `flow:<slug>` there is a flow this version calls, or a host's own.
        $held = ! $flow && is_array($host) ? ($host["{$kind}:{$source}"] ?? null) : null;

        $when = $config['when'] ?? null;
        $fields = $config['fields'] ?? null;

        return new self(
            $kind,
            $source,
            $config,
            $on,
            is_string($held) ? $held : null,
            is_array($when) && array_is_list($when) ? $when : [],
            $flow ? null : self::window($config['coalesce_seconds'] ?? null),
            $flow && is_array($fields) && array_is_list($fields) ? array_values(array_filter($fields, is_string(...))) : [],
        );
    }

    /** The seconds when they are a window a trigger may have, else null. */
    public static function window(mixed $seconds): ?int
    {
        return is_int($seconds) && $seconds >= self::WINDOW_LEAST && $seconds <= self::WINDOW_MOST ? $seconds : null;
    }

    /** Whether a value lists one or more of the allowed names, each once, as a trigger's `on` does. */
    public static function listsSome(mixed $names, array $allowed): bool
    {
        if (! is_array($names) || ! array_is_list($names) || $names === [] || count($names) > count($allowed)) {
            return false;
        }

        foreach ($names as $name) {
            if (! is_string($name) || ! in_array($name, $allowed, true)) {
                return false;
            }
        }

        return count(array_unique($names)) === count($names);
    }

    /** Whether a firing's input meets every condition. */
    public function holds(#[\SensitiveParameter] array $input): bool
    {
        // A flow's condition names a path, which the input holds nested.
        if ($this->kind === StartedBy::FLOW) {
            $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
            $byPath = [];
            foreach ($this->paths as $path) {
                if (Arr::has($fields, $path)) {
                    $byPath[$path] = Arr::get($fields, $path);
                }
            }
            $input = ['fields' => $byPath];
        }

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

    /** "record:orders", "event:order-paid", "flow:orders": the run's caller, and a source's name among the components. */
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
        if ($this->kind === StartedBy::FLOW) {
            return null;
        }

        return $registry->versionsFor([$this->caller()])[$this->caller()] ?? null;
    }

    /** The source is not registered now or a draft would hold another version of it; for a flow, no flow has the slug. */
    public function differs(Registry $registry): bool
    {
        if ($this->kind === StartedBy::FLOW) {
            return app(NamedFlows::class)->of($this->source) === null;
        }

        $registered = $this->kind === StartedBy::RECORD ? $registry->hasRecord($this->source) : $registry->hasEvent($this->source);

        return ! $registered || $this->current($registry) !== $this->held;
    }

    /** @return list<string>|null the endings in FlowTrigger::ENDINGS' order; null when it names none of them */
    private static function endings(mixed $on): ?array
    {
        $names = self::events($on);
        $endings = $names === null ? [] : array_values(array_intersect(FlowTrigger::ENDINGS, $names));

        return $endings === [] ? null : $endings;
    }

    /** @return list<string>|null null when it is no list of at least one name */
    private static function events(mixed $on): ?array
    {
        return is_array($on) && array_is_list($on) && $on !== [] && array_filter($on, is_string(...)) === $on ? $on : null;
    }
}
