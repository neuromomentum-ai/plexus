<?php

namespace NeuroMomentum\Plexus\Triggers;

use Illuminate\Support\Arr;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\EventTrigger;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Nodes\MailTrigger;
use NeuroMomentum\Plexus\Nodes\RecordTrigger;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Canonical;
use Throwable;

/** The trigger a version starts at, when it is a record's, an event's, a flow's end or a mail's, read from the stored version. */
final class Trigger
{
    /**
     * The kinds by node type: the run's triggered_by, the config's key that names the source, the prefix of the run's
     * caller and, for a record and an event, of the source among the components, and whether the config's `on` lists
     * what the trigger hears.
     */
    public const KINDS = [
        RecordTrigger::TYPE => ['word' => StartedBy::RECORD, 'key' => 'record', 'prefix' => 'record', 'lists' => true],
        EventTrigger::TYPE => ['word' => StartedBy::EVENT, 'key' => 'event', 'prefix' => 'event', 'lists' => false],
        FlowTrigger::TYPE => ['word' => StartedBy::FLOW, 'key' => 'flow', 'prefix' => 'flow', 'lists' => true],
        MailTrigger::TYPE => ['word' => StartedBy::MAIL, 'key' => 'mailbox', 'prefix' => 'mailbox', 'lists' => false],
    ];

    /** The fewest and the most seconds whose events a trigger may make one run of. */
    public const WINDOW_LEAST = 1;

    public const WINDOW_MOST = 3600;

    public const BAD_WINDOW = 'coalesce_seconds must be a whole number from '.self::WINDOW_LEAST.' to '.self::WINDOW_MOST.', or be left out';

    /**
     * @param  array<string, mixed>  $config  the node's config as stored
     * @param  list<string>  $on  a record's events, or a flow's endings in FlowTrigger::ENDINGS' order; [] for the other kinds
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

    /** @return list<string> the words of the kinds, in the table's order */
    public static function words(): array
    {
        return array_column(self::KINDS, 'word');
    }

    /** The prefix of a kind's callers, by its word. */
    public static function prefix(string $word): string
    {
        return self::KINDS[self::type($word)]['prefix'];
    }

    /** The node type of a kind, by its word. */
    public static function type(string $word): string
    {
        return array_combine(self::words(), array_keys(self::KINDS))[$word];
    }

    /** Whether a trigger of the kind lists the events or endings it hears, by its word. */
    public static function lists(string $word): bool
    {
        return self::KINDS[self::type($word)]['lists'];
    }

    /** Null when the version starts at another kind of trigger or its stored graph cannot be read. Never throws. */
    public static function of(Version $version): ?self
    {
        $type = $version->startsAt(app(Registry::class));
        $row = self::KINDS[$type ?? ''] ?? null;
        if ($row === null) {
            return null;
        }
        $kind = $row['word'];

        $config = null;
        foreach ($version->graph['nodes'] as $node) {
            if (is_array($node) && ($node['type'] ?? null) === $type) {
                $config = $node['config'] ?? null;
            }
        }
        $source = is_array($config) ? ($config[$row['key']] ?? null) : null;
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
        // A flow or a mail takes nothing from the components: `flow:<slug>` there is a flow this version calls, and either
        // spelling may be a host's own global.
        $held = self::hasVersion($kind) && is_array($host) ? ($host["{$row['prefix']}:{$source}"] ?? null) : null;

        $when = $config['when'] ?? null;
        $fields = $config['fields'] ?? null;

        return new self(
            $kind,
            $source,
            $config,
            $on,
            is_string($held) ? $held : null,
            is_array($when) && array_is_list($when) ? $when : [],
            self::hasVersion($kind) ? self::window($config['coalesce_seconds'] ?? null) : null,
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
            'type' => self::type($this->kind),
            'config' => $this->config,
            'source' => $this->held,
        ]));
    }

    /** "record:orders", "event:order-paid", "flow:orders", "mailbox:support": the run's caller. A record's or event's is its name among the components too. */
    public function caller(): string
    {
        return self::prefix($this->kind).":{$this->source}";
    }

    /** The key a refused run of this trigger is stored under: one a reason and a minute, in UTC. */
    public function refusedKey(Refusal $refusal): string
    {
        return "{$this->caller()}:refused:{$refusal->reason}:".now('UTC')->format('Y-m-d\TH:i');
    }

    /** The source's version as a draft made now would hold it; null when it would hold none. */
    public function current(Registry $registry): ?string
    {
        if (! self::hasVersion($this->kind)) {
            return null;
        }

        return $registry->versionsFor([$this->caller()])[$this->caller()] ?? null;
    }

    /** Whether the source is there to be heard: registered, or for a flow, a flow has the slug. */
    public function registered(Registry $registry): bool
    {
        return match ($this->kind) {
            StartedBy::FLOW => app(NamedFlows::class)->of($this->source) !== null,
            StartedBy::RECORD => $registry->hasRecord($this->source),
            StartedBy::EVENT => $registry->hasEvent($this->source),
            StartedBy::MAIL => $registry->hasMailbox($this->source),
        };
    }

    /** The source is not there to be heard, or a draft made now would hold another version of it. */
    public function differs(Registry $registry): bool
    {
        return ! $this->registered($registry) || (self::hasVersion($this->kind) && $this->current($registry) !== $this->held);
    }

    /** Whether a source of the kind has a version, which the components hold and a window of events is gathered for. */
    private static function hasVersion(string $kind): bool
    {
        return $kind === StartedBy::RECORD || $kind === StartedBy::EVENT;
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
