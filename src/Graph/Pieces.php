<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Registry;

/**
 * What each node of a raw graph gives, and whether each path a node reads is known, not said or gone. Only a source
 * that says what it gives can make a path gone. A run never asks.
 */
final class Pieces
{
    public const KNOWN = 'known';

    public const UNSAID = 'unsaid';

    public const GONE = 'gone';

    /** The keys of a record trigger's firing; an event trigger's are `event` and `fields` alone. */
    private const FIRING = ['record', 'event', 'key', 'fields', 'changed'];

    /** What a step left by its failure gives the step after it. */
    private const FAILURE = [['path' => 'failure', 'type' => 'string'], ['path' => 'error', 'type' => 'string']];

    /** @var array<string, ?list<array{name: string, description: ?string}>> */
    private array $named = [];

    /** @var array<string, ?list<array{path: string, type: string, list?: true}>> by the slug of the flow called */
    private array $returned = [];

    /**
     * `$arguments` answers the arguments a tool names, by the tool's name; with none, no argument is judged. `$returns`
     * answers what the flow a sub-flow node calls returns, by the flow's slug; with none, the node's `output` is `any`.
     *
     * @param  ?\Closure(string): ?list<array{name: string, description: ?string}>  $arguments
     * @param  ?\Closure(string): ?list<array{path: string, type: string, list?: true}>  $returns
     */
    public function __construct(private readonly Registry $registry, private readonly ?\Closure $arguments = null, private readonly ?\Closure $returns = null) {}

    /**
     * What a raw graph's nodes give, the state of each path each node reads, and the sentences of what is gone, each by
     * the id of a node Graph::held() keeps, in the graph's order. A path that is no UTF-8 is neither judged nor said.
     * Never throws on a graph or on a host's type.
     *
     * @return array{
     *     gives: array<int|string, ?list<array{path: string, type: string, list?: true, added?: true}>>,
     *     states: array<int|string, array<string, string>>,
     *     gone: array<int|string, list<string>>,
     * }
     */
    public function of(mixed $graph): array
    {
        $held = Graph::held($graph, $this->registry);

        // A node's own rows, and those with the failure's after them where its port is on.
        $own = [];
        $gives = [];
        $leaving = [];
        $trigger = null;
        foreach ($held as $id => $node) {
            $given = self::given($node['node'], $node['config']);
            $own[$id] = $node['type'] === 'subflow' ? $this->opened($given, $node['config']) : $given;
            $gives[$id] = $own[$id];
            if ($this->leaves($node)) {
                $leaving[$id] = true;
                $gives[$id] = $own[$id] === null ? null : self::withFailure($own[$id]);
            }
            if ($trigger === null && $node['node'] !== null && self::starts($node['node'])) {
                $trigger = $id;
            }
        }
        $before = self::before(is_array($graph) ? ($graph['edges'] ?? null) : null);

        $states = [];
        $gone = [];
        foreach ($held as $id => $node) {
            $states[$id] = [];
            foreach ($node['node'] === null ? [] : Graph::reads($node['node'], $node['config']) as $path) {
                [$state, $sentence] = $this->judge((string) $id, $path, $held, $own, $gives, $leaving, $trigger, $before);
                $states[$id][$path] = $state;
                if ($sentence !== null && ! in_array($sentence, $gone[$id] ?? [], true)) {
                    $gone[$id][] = $sentence;
                }
            }
            foreach ($node['type'] === 'tool' ? $this->unnamed($node['config']) : [] as $sentence) {
                $gone[$id][] = $sentence;
            }
        }

        return ['gives' => $gives, 'states' => $states, 'gone' => $gone];
    }

    /**
     * The state of one path a node reads, and the sentence where it is gone.
     *
     * @param  array<int|string, array{type: mixed, config: array<string, mixed>, node: ?Node}>  $held
     * @param  array<int|string, ?list<array{path: string, type: string, list?: true}>>  $own
     * @param  array<int|string, ?list<array{path: string, type: string, list?: true}>>  $gives
     * @param  array<int|string, true>  $leaving  the nodes whose failure's port is on
     * @param  array<string, list<array{string, string}>>  $before
     * @return array{0: string, 1: ?string}
     */
    private function judge(string $reader, string $path, array $held, array $own, array $gives, array $leaving, int|string|null $trigger, array $before): array
    {
        $unsaid = [self::UNSAID, null];
        [$first, $key] = array_pad(explode('.', $path, 2), 2, null);

        if ($first === 'input') {
            return $key === null ? [self::KNOWN, null] : ($trigger === null ? $unsaid : self::input($path, (string) $trigger, $key, $held[$trigger], $gives[$trigger]));
        }
        if ($first === 'last') {
            return $key === null ? [self::KNOWN, null] : [self::last($reader, $key, $own, $leaving, $before), null];
        }
        if ($first !== 'nodes' || preg_match('/^nodes\.([^.]+)(?:\.(.*))?$/s', $path, $found) !== 1) {
            return $unsaid;
        }

        $id = $found[1];
        if (! isset($held[$id])) {
            return [self::GONE, "reads {$path}, and the graph has no node {$id}"];
        }
        if (! isset($found[2])) {
            return [self::KNOWN, null];
        }
        if ($held[$id]['node'] !== null && self::starts($held[$id]['node'])) {
            return self::input($path, $id, $found[2], $held[$id], $gives[$id]);
        }

        // Known also of a type that says nothing of what it gives.
        if (isset($leaving[$id]) && in_array($found[2], array_column(self::FAILURE, 'path'), true)) {
            return [self::KNOWN, null];
        }

        return self::against($path, $id, $found[2], $gives[$id], null);
    }

    /**
     * A key of a trigger's input. The four that pass their input on never refuse one; a record's firing and a flow's
     * end are judged whole, an event's by its event and fields alone, a mail's by its mailbox and fields; a host's
     * own trigger says nothing of it.
     *
     * @param  array{type: mixed, config: array<string, mixed>, node: ?Node}  $trigger
     * @param  ?list<array{path: string, type: string, list?: true}>  $given
     * @return array{0: string, 1: ?string}
     */
    private static function input(string $path, string $id, string $key, array $trigger, ?array $given): array
    {
        $type = $trigger['type'];
        $first = explode('.', $key, 2)[0];

        if (in_array($type, InputFields::TRIGGERS, true)) {
            if ($type === 'trigger.chat' && $key === 'text') {
                return [self::KNOWN, null];
            }

            return [self::against($path, $id, $key, $given, null)[0] === self::KNOWN ? self::KNOWN : self::UNSAID, null];
        }

        $judged = match ($type) {
            'trigger.record' => in_array($first, self::FIRING, true),
            'trigger.event' => in_array($first, ['event', 'fields'], true),
            'trigger.mail' => in_array($first, ['mailbox', 'fields'], true),
            'trigger.flow' => isset(FlowTrigger::GIVEN[$first]),
            default => false,
        };
        $record = $type === 'trigger.record' && is_string($trigger['config']['record'] ?? null) ? $trigger['config']['record'] : null;

        return $judged ? self::against($path, $id, $key, $given, $record) : [self::UNSAID, null];
    }

    /**
     * A key against what a node gives: known where it is given or stops short of a path given, not said past a list or
     * past any, else gone. Past a record's `fields`, the sentence is the record's.
     *
     * @param  ?list<array{path: string, type: string, list?: true}>  $given
     * @return array{0: string, 1: ?string}
     */
    private static function against(string $path, string $id, string $key, ?array $given, ?string $record): array
    {
        if ($given === null) {
            return [self::UNSAID, null];
        }

        $longest = null;
        foreach ($given as $row) {
            if ($row['path'] === $key || str_starts_with($row['path'], "{$key}.")) {
                return [self::KNOWN, null];
            }
            if (str_starts_with($key, "{$row['path']}.") && strlen($row['path']) > strlen($longest['path'] ?? '')) {
                $longest = $row;
            }
        }

        if ($longest !== null && ($longest['type'] === 'any' || isset($longest['list']))) {
            return [self::UNSAID, null];
        }
        if ($longest !== null && $longest['path'] === 'fields' && $record !== null) {
            $field = explode('.', substr($key, strlen('fields.')), 2)[0];

            return [self::GONE, "reads {$path}, and the record {$record} has no field {$field}"];
        }

        return [self::GONE, "reads {$path}, and {$id} gives no {$key}"];
    }

    /**
     * `last.{key}`: known only where every node the step before stops at gives the key; never gone. A node that gives
     * nothing is passed through to the nodes before it, each once. Over a failure's port a node gives the failure alone.
     *
     * @param  array<int|string, ?list<array{path: string, type: string, list?: true}>>  $own
     * @param  array<int|string, true>  $leaving
     * @param  array<string, list<array{string, string}>>  $before
     */
    private static function last(string $reader, string $key, array $own, array $leaving, array $before): string
    {
        $passed = [];
        $stops = [];
        $walk = $before[$reader] ?? [];
        while ($walk !== []) {
            [$id, $port] = array_shift($walk);
            $failed = $port === FailureSettings::PORT && isset($leaving[$id]);
            if (isset($passed[$id][$failed])) {
                continue;
            }
            $passed[$id][$failed] = true;
            $given = $failed ? self::FAILURE : ($own[$id] ?? null);
            if ($given === []) {
                array_push($walk, ...($before[$id] ?? []));
            } else {
                $stops[] = [$id, $given];
            }
        }

        foreach ($stops as [$id, $given]) {
            if (self::against('', $id, $key, $given, null)[0] !== self::KNOWN) {
                return self::UNSAID;
            }
        }

        return $stops === [] ? self::UNSAID : self::KNOWN;
    }

    /**
     * The node and port each node's edges come from, by the node they lead to.
     *
     * @return array<string, list<array{string, string}>>
     */
    private static function before(mixed $edges): array
    {
        $before = [];
        foreach (is_array($edges) ? $edges : [] as $edge) {
            if (is_array($edge) && is_string($edge['from'] ?? null) && is_string($edge['to'] ?? null)) {
                $before[$edge['to']][] = [$edge['from'], is_string($edge['port'] ?? null) ? $edge['port'] : ''];
            }
        }

        return $before;
    }

    /**
     * Whether a step is left by its failure, as its type says; one that throws when asked is not.
     *
     * @param  array{type: mixed, config: array<string, mixed>, node: ?Node}  $node
     */
    private function leaves(array $node): bool
    {
        if (! is_string($node['type']) || ! $this->registry->has($node['type'])) {
            return false;
        }

        try {
            return FailureSettings::leaves($this->registry->nodeType($node['type']), $node['config']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A node's own rows, then those of its failure that it does not name itself, each marked as added.
     *
     * @param  list<array{path: string, type: string, list?: true}>  $own
     * @return list<array{path: string, type: string, list?: true, added?: true}>
     */
    private static function withFailure(array $own): array
    {
        $named = array_column($own, 'path');

        $added = array_filter(self::FAILURE, fn (array $row) => ! in_array($row['path'], $named, true));

        return [...$own, ...array_values(array_map(fn (array $row) => $row + ['added' => true], $added))];
    }

    /**
     * What a node's type says it gives, its rows as `Node::gives()` shapes them; null where it says nothing, throws, or
     * answers what is no list of such rows.
     *
     * @param  array<string, mixed>  $config
     * @return ?list<array{path: string, type: string, list?: true}>
     */
    public static function given(?Node $node, array $config): ?array
    {
        try {
            $rows = $node?->gives(FailureSettings::without($config));
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }

        $given = [];
        foreach ($rows as $row) {
            $path = is_array($row) ? ($row['path'] ?? null) : null;
            $type = is_array($row) ? ($row['type'] ?? null) : null;
            $list = is_array($row) ? ($row['list'] ?? false) : false;
            if (! is_string($path) || ! is_string($type) || ! is_bool($list) || ! mb_check_encoding($path.$type, 'UTF-8')) {
                return null;
            }
            $given[] = ['path' => $path, 'type' => $type] + ($list === true ? ['list' => true] : []);
        }

        return $given;
    }

    /**
     * What a sub-flow node gives, its `output` as a group with what the called flow returns under it, where that is said.
     *
     * @param  ?list<array{path: string, type: string, list?: true}>  $given
     * @param  array<string, mixed>  $config
     * @return ?list<array{path: string, type: string, list?: true}>
     */
    private function opened(?array $given, array $config): ?array
    {
        $slug = $config['flow'] ?? null;
        if ($given === null || $this->returns === null || ! is_string($slug)) {
            return $given;
        }

        $under = self::answered($this->returns, $slug, $this->returned);
        if ($under === null) {
            return $given;
        }

        $opened = [];
        foreach ($given as $row) {
            if ($row['path'] !== 'output') {
                $opened[] = $row;

                continue;
            }
            $opened[] = ['path' => 'output', 'type' => 'group'];
            foreach ($under as $returned) {
                $opened[] = ['path' => "output.{$returned['path']}"] + $returned;
            }
        }

        return $opened;
    }

    /**
     * What a closure answers of a name, asked once and kept in $answers; null where it throws.
     *
     * @param  array<string, mixed>  $answers  by name
     */
    private static function answered(\Closure $asks, string $name, array &$answers): mixed
    {
        if (! array_key_exists($name, $answers)) {
            try {
                $answers[$name] = $asks($name);
            } catch (\Throwable) {
                $answers[$name] = null;
            }
        }

        return $answers[$name];
    }

    /** Whether a type starts a run; one that throws when asked does not. */
    private static function starts(Node $node): bool
    {
        try {
            return $node->trigger();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The sentence of each argument of a tool node that the tool does not name, where the closure names the tool's.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function unnamed(array $config): array
    {
        $tool = $config['tool'] ?? null;
        $arguments = $config['arguments'] ?? null;
        if ($this->arguments === null || ! is_string($tool) || ! is_array($arguments)) {
            return [];
        }

        $named = self::answered($this->arguments, $tool, $this->named);
        if (! is_array($named)) {
            return [];
        }

        $names = [];
        foreach ($named as $argument) {
            if (is_array($argument) && is_string($argument['name'] ?? null)) {
                $names[] = $argument['name'];
            }
        }

        $sentences = [];
        foreach (array_keys($arguments) as $name) {
            $name = (string) $name;
            if (! in_array($name, $names, true) && mb_check_encoding($tool.$name, 'UTF-8')) {
                $sentences[] = "{$tool} takes no argument named {$name}";
            }
        }

        return $sentences;
    }
}
