<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Nodes\ChatTrigger;
use NeuroMomentum\Plexus\Nodes\EventTrigger;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\MailTrigger;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\RecordTrigger;
use NeuroMomentum\Plexus\Nodes\SubflowNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Triggers\Trigger;

/**
 * What each node of a raw graph gives, and whether each path a node reads is known, not said or gone. Only a source
 * that says what it gives can make a path gone. A run never asks. A row marked `inside` is for a loop's steps alone;
 * one marked `loose` may hold a key no row names, and hands the mark on with its value. The mark is never answered.
 *
 * @phpstan-type Row array{path: string, type: string, list?: true, fields?: list<array<string, mixed>>, added?: true, loose?: true, inside?: true}
 */
final class Pieces
{
    public const KNOWN = 'known';

    public const UNSAID = 'unsaid';

    public const GONE = 'gone';

    /** The keys of a record trigger's firing; an event trigger's are `event` and `fields` alone. */
    private const FIRING = ['record', 'event', 'key', 'fields', 'changed'];

    /** What a step left by its failure gives the step after it. */
    public const array FAILURE = [['path' => 'failure', 'type' => 'string'], ['path' => 'error', 'type' => 'string']];

    /** @var array<string, ?list<array{name: string, description: ?string}>> */
    private array $named = [];

    /** @var array<string, ?list<Row>> by the slug of the flow called */
    private array $returned = [];

    /**
     * `$arguments` answers the arguments a tool names, by the tool's name; with none, no argument is judged. `$returns`
     * answers what the flow a sub-flow node calls returns, by the flow's slug; with none, the node's `output` is `any`.
     *
     * @param  ?\Closure(string): ?list<array<string, mixed>>  $arguments
     * @param  ?\Closure(string): ?list<Row>  $returns
     */
    public function __construct(private readonly Registry $registry, private readonly ?\Closure $arguments = null, private readonly ?\Closure $returns = null) {}

    /**
     * What a raw graph's nodes give, the state of each path each node reads, and the sentences of what is gone, each by
     * the id of a node Graph::held() keeps, in the graph's order. A path that is no UTF-8 is neither judged nor said.
     * Never throws on a graph or on a host's type.
     *
     * @return array{
     *     gives: array<int|string, ?list<Row>>,
     *     states: array<int|string, array<string, string>>,
     *     gone: array<int|string, list<string>>,
     * }
     */
    public function of(mixed $graph): array
    {
        $held = Graph::held($graph, $this->registry);

        $own = [];
        $leaving = [];
        $trigger = null;
        foreach ($held as $id => $node) {
            $own[$id] = $this->own($node);
            if ($this->leaves($node)) {
                $leaving[$id] = true;
            }
            if ($trigger === null && $node['node'] !== null && self::starts($node['node'])) {
                $trigger = $id;
            }
        }
        $loops = self::loops($graph, $held);
        $shaped = new ShapedSteps($held, $own, $leaving, $trigger, $loops);
        $own = array_replace($own, $shaped->rows());

        // A node's own rows, with the failure's after them where its port is on.
        $gives = $own;
        foreach (array_keys($leaving) as $id) {
            $gives[$id] = $own[$id] === null ? null : self::withFailure($own[$id]);
        }
        $ownNamed = array_map(self::named(...), $own);
        $givesNamed = array_map(self::named(...), $gives);
        $before = self::before($graph, $loops);
        $within = LoopSteps::within($graph);

        $states = [];
        $gone = [];
        foreach ($held as $id => $node) {
            $states[$id] = [];
            $said = [];
            foreach ($node['node'] === null ? [] : Graph::reads($node['node'], $node['config']) as $path) {
                [$states[$id][$path], $said[]] = self::acrossALoop((string) $id, $path, $loops, $within, $givesNamed)
                    ?? $this->judge((string) $id, $path, $held, $ownNamed, $givesNamed, $leaving, $trigger, $before);
            }
            $said = [
                ...array_unique(array_filter($said)),
                ...$node['type'] === 'tool'
                    ? $this->unnamed($node['config'])
                    : $shaped->problems($id, array_keys($states[$id], self::GONE, true)),
            ];
            if ($said !== []) {
                $gone[$id] = $said;
            }
        }

        return ['gives' => array_map(self::unmarked(...), $gives), 'states' => $states, 'gone' => $gone];
    }

    /**
     * Rows as they are answered, without the mark `loose`.
     *
     * @param  ?list<Row>  $rows
     * @return ?list<Row>
     */
    private static function unmarked(?array $rows): ?array
    {
        return $rows === null ? null : array_map(fn (array $row) => array_diff_key($row, ['loose' => true]), $rows);
    }

    /**
     * A node's own rows as its config alone says them, a sub-flow's with what the called flow returns. Those of a
     * trigger are loose where Plexus does not make its input: a start may give more than they name.
     *
     * @param  array{type: mixed, config: array<string, mixed>, node: ?Node}  $node
     * @return ?list<Row>
     */
    private function own(array $node): ?array
    {
        $given = self::given($node['node'], $node['config']);
        if ($given !== null && self::starts($node['node']) && ! isset(Trigger::KINDS[$node['type']])) {
            return array_map(fn (array $row) => $row + ['loose' => true], $given);
        }

        return $node['type'] === SubflowNode::TYPE ? $this->opened($given, $node['config']) : $given;
    }

    /**
     * Rows by the first name of their paths: only those of its own first name say anything of a key.
     *
     * @param  ?list<Row>  $rows
     * @return ?array<int|string, list<Row>>
     */
    private static function named(?array $rows): ?array
    {
        $named = $rows === null ? null : [];
        foreach ($rows ?? [] as $row) {
            $named[explode('.', $row['path'], 2)[0]][] = $row;
        }

        return $named;
    }

    /**
     * The rows that say something of a key; null where the node says nothing of what it gives.
     *
     * @param  ?array<int|string, list<Row>>  $named
     * @return ?list<Row>
     */
    private static function near(?array $named, string $key): ?array
    {
        return $named === null ? null : $named[explode('.', $key, 2)[0]] ?? [];
    }

    /**
     * The node a path `input` or `nodes.{id}` reads, null for the input of a graph with no trigger, and the key read of
     * it, null for the whole of it; null for a path of neither.
     *
     * @return ?array{int|string|null, ?string}
     */
    public static function source(string $path, int|string|null $trigger): ?array
    {
        [$first, $rest] = [...explode('.', $path, 2), null];
        if ($first === 'input') {
            return [$trigger, $rest];
        }
        [$id, $key] = [...explode('.', $rest ?? '', 2), null];

        return $first === 'nodes' && $id !== '' ? [$id, $key] : null;
    }

    /**
     * The steps of each loop that is Plexus's own, by its id.
     *
     * @param  array<int|string, array{type: mixed, config: array<string, mixed>, node: ?Node}>  $held
     * @return array<int|string, list<string>>
     */
    private static function loops(mixed $graph, array $held): array
    {
        $isLoop = fn (int|string $id) => Looped::isLoop($held[$id]['node'] ?? null);

        return array_filter(LoopSteps::of($graph), $isLoop, ARRAY_FILTER_USE_KEY);
    }

    /**
     * The node and port each node's edges come from, by the node they lead to; a loop's own steps are not before it.
     *
     * @param  array<int|string, list<string>>  $loops
     * @return array<int|string, list<array{string, string}>>
     */
    private static function before(mixed $graph, array $loops): array
    {
        $before = [];
        foreach (Graph::storedEdges($graph) as ['from' => $from, 'port' => $port, 'to' => $to]) {
            if (! in_array($from, $loops[$to] ?? [], true)) {
                $before[$to][] = [$from, $port];
            }
        }

        return $before;
    }

    /**
     * The state and the sentence of a path read on the wrong side of a loop; null of any other, and of what a loop
     * reads of itself and of its own steps.
     *
     * @param  array<int|string, list<string>>  $loops
     * @param  array<int|string, list<string>>  $within  as LoopSteps::within() answers them
     * @param  array<int|string, ?array<int|string, list<Row>>>  $gives  each node's as named() holds them
     * @return ?array{string, string}
     */
    private static function acrossALoop(string $reader, string $path, array $loops, array $within, array $gives): ?array
    {
        [$id, $key] = self::source($path, null) ?? [null, null];
        $first = explode('.', $key ?? '', 2)[0];
        $isInside = ForEachNode::isInside($first);

        foreach ($loops as $loop => $steps) {
            $loop = (string) $loop;
            if ($reader === $loop) {
                continue;
            }
            if (! in_array($reader, $steps, true) && (in_array($id, $steps, true) || ($id === $loop && $isInside))) {
                return [self::GONE, Looped::readsInside($path, $loop)];
            }
            if ($id === $loop && ! $isInside && in_array($reader, $within[$loop], true) && isset($gives[$loop][$first])) {
                return [self::GONE, "reads {$path}, which {$loop} gives when its loop has ended"];
            }
        }

        return null;
    }

    /**
     * The state of one path a node reads, and the sentence where it is gone.
     *
     * @param  array<int|string, array{type: mixed, config: array<string, mixed>, node: ?Node}>  $held
     * @param  array<int|string, ?array<int|string, list<Row>>>  $own  each node's as named() holds them
     * @param  array<int|string, ?array<int|string, list<Row>>>  $gives  the same
     * @param  array<int|string, true>  $leaving  the nodes whose failure's port is on
     * @param  array<int|string, list<array{string, string}>>  $before
     * @return array{0: string, 1: ?string}
     */
    private function judge(string $reader, string $path, array $held, array $own, array $gives, array $leaving, int|string|null $trigger, array $before): array
    {
        if ($path === 'last') {
            return [self::KNOWN, null];
        }
        if (str_starts_with($path, 'last.')) {
            return [self::last($reader, substr($path, strlen('last.')), $own, $leaving, $before), null];
        }
        [$id, $key] = self::source($path, $trigger) ?? [null, ''];
        if ($id === null) {
            return [$key === null ? self::KNOWN : self::UNSAID, null];
        }
        if (! isset($held[$id])) {
            return [self::GONE, "reads {$path}, and the graph has no node {$id}"];
        }
        if ($key === null) {
            return [self::KNOWN, null];
        }
        $given = self::near($gives[$id], $key);
        if ($held[$id]['node'] !== null && self::starts($held[$id]['node'])) {
            return self::input($path, (string) $id, $key, $held[$id], $given);
        }

        // Known also of a type that says nothing of what it gives.
        if (isset($leaving[$id]) && in_array($key, array_column(self::FAILURE, 'path'), true)) {
            return [self::KNOWN, null];
        }

        return self::against($path, (string) $id, $key, $given, null);
    }

    /**
     * A key of a trigger's input. The four that pass their input on never refuse one; a record's firing and a flow's
     * end are judged whole, an event's by its event and fields alone, a mail's by its mailbox and fields; a host's
     * own trigger says nothing of it.
     *
     * @param  array{type: mixed, config: array<string, mixed>, node: ?Node}  $trigger
     * @param  ?list<Row>  $given
     * @return array{0: string, 1: ?string}
     */
    private static function input(string $path, string $id, string $key, array $trigger, ?array $given): array
    {
        $type = $trigger['type'];
        $first = explode('.', $key, 2)[0];

        if (in_array($type, InputFields::TRIGGERS, true)) {
            if ($type === ChatTrigger::TYPE && $key === 'text') {
                return [self::KNOWN, null];
            }

            return [self::against($path, $id, $key, $given, null)[0] === self::KNOWN ? self::KNOWN : self::UNSAID, null];
        }

        $judged = match ($type) {
            RecordTrigger::TYPE => in_array($first, self::FIRING, true),
            EventTrigger::TYPE => in_array($first, ['event', 'fields'], true),
            MailTrigger::TYPE => in_array($first, ['mailbox', 'fields'], true),
            FlowTrigger::TYPE => isset(FlowTrigger::GIVEN[$first]),
            default => false,
        };
        $record = $type === RecordTrigger::TYPE && is_string($trigger['config']['record'] ?? null)
            ? $trigger['config']['record']
            : null;

        return $judged ? self::against($path, $id, $key, $given, $record) : [self::UNSAID, null];
    }

    /**
     * A key against what a node gives: known where it is given or stops short of a path given, not said past a list,
     * past any or past a loose row, else gone. Past a record's `fields`, the sentence is the record's.
     *
     * @param  ?list<Row>  $given
     * @return array{0: string, 1: ?string}
     */
    public static function against(string $path, string $id, string $key, ?array $given, ?string $record): array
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

        if ($longest !== null && ($longest['type'] === 'any' || isset($longest['list']) || isset($longest['loose']))) {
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
     * nothing is passed through to the nodes before it, each once by a port.
     *
     * @param  array<int|string, ?array<int|string, list<Row>>>  $own  each node's as named() holds them
     * @param  array<int|string, true>  $leaving
     * @param  array<int|string, list<array{string, string}>>  $before
     */
    private static function last(string $reader, string $key, array $own, array $leaving, array $before): string
    {
        $passed = [];
        $stops = [];
        $walk = $before[$reader] ?? [];
        while ($walk !== []) {
            [$id, $port] = array_shift($walk);
            if (isset($passed[$id][$port])) {
                continue;
            }
            $passed[$id][$port] = true;
            $given = self::left($own[$id] ?? null, $port, isset($leaving[$id]));
            if ($given === []) {
                array_push($walk, ...($before[$id] ?? []));
            } else {
                $stops[] = [$id, $given];
            }
        }

        foreach ($stops as [$id, $given]) {
            if (self::against('', $id, $key, self::near($given, $key), null)[0] !== self::KNOWN) {
                return self::UNSAID;
            }
        }

        return $stops === [] ? self::UNSAID : self::KNOWN;
    }

    /**
     * What a node gives the step after it by one of its ports: over a failure's port the failure alone, and of a loop
     * the rows of its steps by `each` and its other rows by `done`.
     *
     * @param  ?array<int|string, list<Row>>  $own  as named() holds them
     * @return ?array<int|string, list<Row>>
     */
    private static function left(?array $own, string $port, bool $leaves): ?array
    {
        if ($leaves && $port === FailureSettings::PORT) {
            return self::named(self::FAILURE);
        }

        $inside = array_filter($own ?? [], fn (array $rows) => isset($rows[0]['inside']));
        if ($inside === []) {
            return $own;
        }

        return $port === ForEachNode::EACH ? $inside : array_diff_key($own, $inside);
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
     * @param  list<Row>  $own
     * @return list<Row>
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
     * @return ?list<Row>
     */
    public static function given(?Node $node, array $config): ?array
    {
        try {
            $rows = $node?->gives(FailureSettings::without($config));
        } catch (\Throwable) {
            return null;
        }

        return self::rows($rows);
    }

    /**
     * Rows as `Node::gives()` shapes them; null where this is no list of such rows.
     *
     * @return ?list<Row>
     */
    public static function rows(mixed $rows): ?array
    {
        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }

        $given = array_map(self::row(...), $rows);

        return in_array(null, $given, true) ? null : $given;
    }

    /**
     * One row, with its `fields` where it is a list of groups and they are rows themselves; null where it is no row.
     *
     * @return ?Row
     */
    private static function row(mixed $row): ?array
    {
        $path = is_array($row) ? ($row['path'] ?? null) : null;
        $type = is_array($row) ? ($row['type'] ?? null) : null;
        $list = is_array($row) ? ($row['list'] ?? false) : false;
        if (! is_string($path) || ! is_string($type) || ! is_bool($list) || ! mb_check_encoding($path.$type, 'UTF-8')) {
            return null;
        }
        $fields = $list && $type === 'group' ? self::rows($row['fields'] ?? null) : null;

        return ['path' => $path, 'type' => $type]
            + ($list ? ['list' => true] : [])
            + ($fields === null ? [] : ['fields' => $fields]);
    }

    /**
     * What a sub-flow node gives, its `output` as a group with what the called flow returns under it, where that is said.
     *
     * @param  ?list<Row>  $given
     * @param  array<string, mixed>  $config
     * @return ?list<Row>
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
            array_push($opened, ...Shaped::under('output', [['path' => '', 'type' => 'group'], ...$under]));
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
        // A run hands a tool every argument its node gives, so a schema that names none says nothing of them.
        if (! is_array($named) || $named === []) {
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
