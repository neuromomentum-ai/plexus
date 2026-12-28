<?php

namespace NeuroMomentum\Plexus;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Evaluation\Fatal;
use NeuroMomentum\Plexus\Exceptions\UnknownNodeType;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\Fields;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Nodes\SubflowNode;
use NeuroMomentum\Plexus\Nodes\Waits;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Triggers\EventSource;
use NeuroMomentum\Plexus\Triggers\RecordSource;
use NeuroMomentum\Plexus\Triggers\Trigger;

class Registry
{
    /** @var array<string, NodeType> */
    private array $nodes = [];

    /** @var array<string, array{Closure, list<string>, ?Closure, list<array<string, mixed>>}> the guard, its requires, its validator and its fields */
    private array $guards = [];

    /** @var array<string, array{Closure, list<string>, ?Closure, list<array<string, mixed>>}> the check, its requires, its validator and its fields */
    private array $checks = [];

    /** The four kinds of component a graph can name; a version under any other name is a global. */
    private const KINDS = ['node', 'tool', 'guard', 'history'];

    /** @var array<string, string> by component, `<kind>:<name>` or a global's name */
    private array $versions = [];

    /** @var array<string, Closure|string> */
    private array $tools = [];

    /** @var array<string, Closure> */
    private array $histories = [];

    /** @var array<string, Closure> */
    private array $sources = [];

    /** @var array<string, RecordSource> */
    private array $recordSources = [];

    /** @var array<string, EventSource> */
    private array $eventSources = [];

    /** @var array<string, true> by name */
    private array $mailboxes = [];

    private ?Closure $actor = null;

    /** @var list<Closure> in the order registered */
    private array $settingsChecks = [];

    private ?Closure $unableToEvaluate = null;

    private ?Closure $unableToQueue = null;

    /**
     * @param  ?string  $version  the node type's version, which enters the hash of every version whose graph holds one
     *
     * @throws InvalidArgumentException when the type's form uses a reserved key
     */
    public function node(NodeType $type, ?string $version = null): void
    {
        $this->refuseReservedKeys($type);
        $this->nodes[$type->type()] = $type;
        $this->declare('node', $type->type(), $version);
    }

    public function nodeType(string $type): NodeType
    {
        return $this->nodes[$type] ?? throw UnknownNodeType::named($type);
    }

    public function has(string $type): bool
    {
        return isset($this->nodes[$type]);
    }

    /**
     * Whether a node of this type waits by itself; one that calls a flow waits only where the run it called does.
     *
     * @internal
     */
    public function waits(string $type): bool
    {
        $node = $this->nodeType($type);

        return $node instanceof Waits && ! $node instanceof SubflowNode;
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_keys($this->nodes);
    }

    /**
     * @param  Closure(string, array, RunContext): string  $guard
     * @param  list<string>  $requires  the options a node must give for this guard
     * @param  (Closure(array): list<string>)|null  $validator  names what is wrong with options that are all present, as a check's does; a guard registered without one is never checked beyond `requires`, and keys it does not know are never refused
     * @param  list<array<string, mixed>>  $fields  the options as the dashboard draws them, written as `Node::form()` writes fields
     *
     * @throws InvalidArgumentException when the dashboard cannot draw $fields, or $requires names a key of the step itself
     */
    public function guard(string $name, Closure $guard, array $requires = [], ?string $version = null, ?Closure $validator = null, array $fields = []): void
    {
        $this->refuseUndrawable($fields, "guard {$name}", ['use', 'text', ...FailureSettings::KEYS]);
        foreach (array_intersect($requires, FailureSettings::KEYS) as $key) {
            throw new InvalidArgumentException(Fields::taken($key, "guard {$name}"));
        }
        $this->guards[$name] = [$guard, $requires, $validator, $fields];
        $this->declare('guard', $name, $version);
    }

    public function hasGuard(string $name): bool
    {
        return isset($this->guards[$name]);
    }

    /** @return list<string> */
    public function guards(): array
    {
        $names = array_keys($this->guards);
        sort($names);

        return $names;
    }

    public function resolveGuard(string $name): Closure
    {
        return ($this->guards[$name] ?? throw new \OutOfBoundsException("No guard {$name} is registered."))[0];
    }

    /** @return list<string> */
    public function guardRequires(string $name): array
    {
        return ($this->guards[$name] ?? throw new \OutOfBoundsException("No guard {$name} is registered."))[1];
    }

    /** @return list<string> the options this guard requires that $config does not hold, in the order required */
    public function guardMissing(string $name, array $config): array
    {
        return array_values(array_filter($this->guardRequires($name), fn (mixed $option) => ! array_key_exists($option, $config)));
    }

    /** @return list<string> what is wrong with a guard's options beyond a missing one */
    public function guardProblems(string $name, array $config): array
    {
        $validator = ($this->guards[$name] ?? throw new \OutOfBoundsException("No guard {$name} is registered."))[2];

        return $validator === null ? [] : $validator($config);
    }

    /** @return list<array<string, mixed>> */
    public function guardFields(string $name): array
    {
        return ($this->guards[$name] ?? throw new \OutOfBoundsException("No guard {$name} is registered."))[3];
    }

    public function guardValidates(string $name): bool
    {
        return ($this->guards[$name] ?? throw new \OutOfBoundsException("No guard {$name} is registered."))[2] !== null;
    }

    /**
     * An assertion an evaluation makes about a run's output; never part of a run. It answers null (it holds), a string
     * (a miss) or a `NeuroMomentum\Plexus\Evaluation\Fatal`, which fails the evaluation outright. Every check of a case
     * is asked in order until one is Fatal, so a check may not assume the ones before it passed. A check must not throw.
     *
     * @param  Closure(array, array, array, array, array): (string|Fatal|null)  $check  (output, case, options, turns, earlier) to null, why it missed, or a Fatal
     * @param  list<string>  $requires  the options a case must give for this check
     * @param  (Closure(array): list<string>)|null  $validator  names what is wrong with options that are all present
     * @param  list<array<string, mixed>>  $fields  the options as the dashboard draws them, written as `Node::form()` writes fields
     *
     * @throws InvalidArgumentException when the dashboard cannot draw $fields
     */
    public function check(string $name, Closure $check, array $requires = [], ?Closure $validator = null, array $fields = []): void
    {
        $this->refuseUndrawable($fields, "check {$name}", ['use']);
        $this->checks[$name] = [$check, $requires, $validator, $fields];
    }

    public function hasCheck(string $name): bool
    {
        return isset($this->checks[$name]);
    }

    /** @return list<string> */
    public function checks(): array
    {
        $names = array_keys($this->checks);
        sort($names);

        return $names;
    }

    public function resolveCheck(string $name): Closure
    {
        return ($this->checks[$name] ?? throw new \OutOfBoundsException("No check {$name} is registered."))[0];
    }

    /** @return list<string> */
    public function checkRequires(string $name): array
    {
        return ($this->checks[$name] ?? throw new \OutOfBoundsException("No check {$name} is registered."))[1];
    }

    /** @return list<string> what is wrong with a check's options beyond a missing one */
    public function checkProblems(string $name, array $config): array
    {
        $validator = ($this->checks[$name] ?? throw new \OutOfBoundsException("No check {$name} is registered."))[2];

        return $validator === null ? [] : $validator($config);
    }

    /** @return list<array<string, mixed>> */
    public function checkFields(string $name): array
    {
        return ($this->checks[$name] ?? throw new \OutOfBoundsException("No check {$name} is registered."))[3];
    }

    public function checkValidates(string $name): bool
    {
        return ($this->checks[$name] ?? throw new \OutOfBoundsException("No check {$name} is registered."))[2] !== null;
    }

    /** A form that throws is left to what draws it. */
    private function refuseReservedKeys(NodeType $type): void
    {
        foreach (Fields::formOf($type) as $field) {
            $key = is_array($field) ? ($field['key'] ?? null) : null;
            if (in_array($key, FailureSettings::KEYS, true)) {
                throw new InvalidArgumentException(Fields::taken($key, "node type {$type->type()}"));
            }
        }
    }

    /** @throws InvalidArgumentException with the first sentence of what keeps the dashboard from drawing $fields */
    private function refuseUndrawable(array $fields, string $whose, array $taken): void
    {
        $problems = Fields::problems($fields, $whose, $taken);
        if ($problems !== []) {
            throw new InvalidArgumentException($problems[0]);
        }
    }

    /**
     * A component's version: `<kind>:<name>` (kinds node, tool, guard, history) is that component's; any other name is
     * a global, which every version uses, for what no graph names (a shared prompt library, a client every tool calls).
     * Of a record or an event that a version starts at, the source's own version, if any, replaces a global so spelled.
     */
    public function version(string $component, string $version): void
    {
        $this->versions[$component] = $version;
    }

    /** @return array<string, string> every declared version, sorted by component */
    public function versions(): array
    {
        $versions = $this->versions;
        ksort($versions);

        return $versions;
    }

    /**
     * What a version's hash takes from the host: the globals, the declared versions of the components it uses, and its
     * source's version, which a record has with none declared (its class and fields), over a global so spelled. A
     * component or an event with no version is not in it, so one added for another flow changes nothing here.
     *
     * @param  list<string>  $uses  components as `<kind>:<name>`
     * @return array<string, string> sorted by component
     */
    public function versionsFor(array $uses): array
    {
        $used = array_flip($uses);
        $versions = array_filter(
            $this->versions,
            fn (string $component) => isset($used[$component]) || ! $this->isOfAKind($component),
            ARRAY_FILTER_USE_KEY,
        );
        foreach ($uses as $use) {
            $version = $this->sourceVersion($use);
            if ($version !== null) {
                $versions[$use] = $version;
            }
        }
        ksort($versions);

        return $versions;
    }

    /** The version of the source a `record:<name>` or `event:<name>` use names, when it is registered and has one. */
    private function sourceVersion(string $use): ?string
    {
        [$prefix, $name] = [...explode(':', $use, 2), ''];

        return match ($prefix) {
            Trigger::prefix(StartedBy::RECORD) => ($this->recordSources[$name] ?? null)?->version(),
            Trigger::prefix(StartedBy::EVENT) => ($this->eventSources[$name] ?? null)?->version(),
            default => null,
        };
    }

    /**
     * @param  array<int|string, string>  $fields  the fields of the record a flow may be started with, each a name or a
     *                                             name => its type; only these are ever read
     * @param  ?string  $version  stands in the hash of a version that uses this record, after the class and fields
     *
     * @throws InvalidArgumentException when the name, a field or a type does not fit, or no field is given
     */
    public function record(string $name, string $class, array $fields, ?string $version = null): void
    {
        $this->checkSourceName($name);
        if ($fields === []) {
            throw new InvalidArgumentException('A record names at least one field.');
        }
        $this->checkSourceFields($fields);

        $named = RecordSource::named($fields);
        $this->recordSources[$name] = new RecordSource($name, $class, array_keys($named), $version, array_filter($named, fn (?string $type) => $type !== null));
    }

    /**
     * @param  Closure(object): array<string, mixed>  $fields  the event to the fields a flow may be started with
     * @param  null|Closure(object): (string|int|null)  $subject  the event to what it is gathered by
     * @param  array<int|string, string>  $holds  the fields $fields answers, each a name or a name => its type
     *
     * @throws InvalidArgumentException when the name, or a field or a type of $holds, does not fit
     */
    public function event(string $name, string $class, Closure $fields, ?string $version = null, ?Closure $subject = null, array $holds = []): void
    {
        $this->checkSourceName($name);
        $this->checkSourceFields($holds);

        $this->eventSources[$name] = new EventSource($name, $class, $fields, $version, $subject, RecordSource::named($holds));
    }

    /** @throws InvalidArgumentException when the name does not fit */
    public function mailbox(string $name): void
    {
        $this->checkSourceName($name);
        $this->mailboxes[$name] = true;
    }

    public function hasMailbox(string $name): bool
    {
        return isset($this->mailboxes[$name]);
    }

    public function hasRecord(string $name): bool
    {
        return isset($this->recordSources[$name]);
    }

    public function hasEvent(string $name): bool
    {
        return isset($this->eventSources[$name]);
    }

    /** @return list<string> sorted */
    public function records(): array
    {
        return $this->sorted($this->recordSources);
    }

    /** @return list<string> sorted */
    public function events(): array
    {
        return $this->sorted($this->eventSources);
    }

    /** @return list<string> sorted */
    public function mailboxes(): array
    {
        return $this->sorted($this->mailboxes);
    }

    public function recordSource(string $name): RecordSource
    {
        return $this->recordSources[$name] ?? throw new InvalidArgumentException("No record {$name} is registered.");
    }

    public function eventSource(string $name): EventSource
    {
        return $this->eventSources[$name] ?? throw new InvalidArgumentException("No event {$name} is registered.");
    }

    /** @return list<RecordSource> every record source of exactly this class */
    public function recordsOf(string $class): array
    {
        return array_values(array_filter($this->recordSources, fn (RecordSource $source) => $source->class === $class));
    }

    /** @return list<EventSource> */
    public function eventsOf(string $class): array
    {
        return array_values(array_filter($this->eventSources, fn (EventSource $source) => $source->class === $class));
    }

    /** @return list<string> the names a list is kept by, sorted */
    private function sorted(array $byName): array
    {
        $names = array_map('strval', array_keys($byName));
        sort($names);

        return $names;
    }

    private function checkSourceName(string $name): void
    {
        if (preg_match(Settings::SCHEDULE_NAME, $name) !== 1) {
            throw new InvalidArgumentException("A source's name is 1 to 64 of A-Z, a-z, 0-9, _ and -: \"{$name}\".");
        }
    }

    /** @param  array<int|string, mixed>  $fields  each a name, or a name => its type */
    private function checkSourceFields(array $fields): void
    {
        foreach ($fields as $key => $value) {
            $field = is_int($key) ? $value : $key;
            if (! is_string($field) || preg_match(RecordSource::FIELD, $field) !== 1) {
                throw new InvalidArgumentException('A field\'s name is a letter or _ and then letters, digits or _, 64 at most: "'.(is_string($field) ? $field : get_debug_type($field)).'".');
            }
            if (is_string($key) && (! is_string($value) || preg_match(RecordSource::TYPE, $value) !== 1)) {
                throw new InvalidArgumentException('A field\'s type is string, number, integer or boolean, with [] after it for a list: "'.(is_string($value) ? $value : get_debug_type($value)).'" for '.$key.'.');
            }
        }
    }

    private function isOfAKind(string $component): bool
    {
        foreach (self::KINDS as $kind) {
            if (str_starts_with($component, "{$kind}:")) {
                return true;
            }
        }

        return false;
    }

    /** A registration without a version leaves one declared with version() alone: the order of the calls does not matter. */
    private function declare(string $kind, string $name, ?string $version): void
    {
        if ($version !== null) {
            $this->versions["{$kind}:{$name}"] = $version;
        }
    }

    /** A tool is stored under its name as given; turning it into something a model can call is the caller's job. */
    public function tool(string $name, Closure|string $tool, ?string $version = null): void
    {
        $this->tools[$name] = $tool;
        $this->declare('tool', $name, $version);
    }

    public function hasTool(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /** @return list<string> */
    public function tools(): array
    {
        $names = array_keys($this->tools);
        sort($names);

        return $names;
    }

    public function resolveTool(string $name): Closure|string
    {
        return $this->tools[$name] ?? throw new \OutOfBoundsException("No tool {$name} is registered.");
    }

    /** @param  Closure(Thread, RunContext): list<array{role: string, text: string}>  $builder */
    public function history(string $name, Closure $builder, ?string $version = null): void
    {
        $this->histories[$name] = $builder;
        $this->declare('history', $name, $version);
    }

    public function hasHistory(string $name): bool
    {
        return isset($this->histories[$name]);
    }

    /** @return list<string> */
    public function histories(): array
    {
        $names = array_keys($this->histories);
        sort($names);

        return $names;
    }

    public function resolveHistory(string $name): Closure
    {
        return $this->histories[$name] ?? throw new \OutOfBoundsException("No history builder {$name} is registered.");
    }

    /** @param  Closure(): list<array{name: string, text: string}>  $documents */
    public function source(string $name, Closure $documents): void
    {
        $this->sources[$name] = $documents;
    }

    /**
     * @param  Closure(Request): mixed  $resolver  one that throws is not caught: the exception is let out as it is
     */
    public function actor(Closure $resolver): void
    {
        $this->actor = $resolver;
    }

    public function actorResolver(): ?Closure
    {
        return $this->actor;
    }

    /**
     * @param  Closure(array, Flow): list<string>  $check  the settings about to be stored and the flow, to the sentences against them
     */
    public function addSettingsCheck(Closure $check): void
    {
        $this->settingsChecks[] = $check;
    }

    /** @return list<Closure> the host's checks of a flow's settings, in the order registered */
    public function settingsChecks(): array
    {
        return $this->settingsChecks;
    }

    /** @param  Closure(): mixed  $why  one that throws is not caught: the exception is let out as it is */
    public function unableToEvaluate(Closure $why): void
    {
        $this->unableToEvaluate = $why;
    }

    /** Why the host cannot evaluate now, when it says so with a sentence (as written, blanks and all); null when it says nothing, only blanks, or can. */
    public function whyUnableToEvaluate(): ?string
    {
        $why = $this->unableToEvaluate === null ? null : ($this->unableToEvaluate)();

        return is_string($why) && trim($why) !== '' ? $why : null;
    }

    /** @param  Closure(): mixed  $why  one that throws is not caught: the exception is let out as it is */
    public function unableToQueue(Closure $why): void
    {
        $this->unableToQueue = $why;
    }

    /** Why the host cannot queue a run from the dashboard now, when it says so with a sentence (as written, blanks and all); null when it says nothing, only blanks, or can. */
    public function whyUnableToQueue(): ?string
    {
        $why = $this->unableToQueue === null ? null : ($this->unableToQueue)();

        return is_string($why) && trim($why) !== '' ? $why : null;
    }

    public function hasSource(string $name): bool
    {
        return isset($this->sources[$name]);
    }

    /** @return list<string> */
    public function sources(): array
    {
        $names = array_keys($this->sources);
        sort($names);

        return $names;
    }

    /** @return list<array{name: string, text: string}> */
    public function documents(string $source): array
    {
        return ($this->sources[$source] ?? throw new \OutOfBoundsException("No source {$source} is registered."))();
    }
}
