<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Nodes\ChatTrigger;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Support\Json;

final class Graph
{
    /** The problem of each node that waits in a graph with a chat trigger. */
    public const CHAT_CANNOT_WAIT = 'a flow with a chat trigger may hold no node that waits';

    /**
     * @param  array<string, array>  $nodes  by id: ['id', 'type', 'config'], sorted by id
     * @param  list<array>  $edges  sorted by from, port, then to
     * @param  array<string, array{x: int|float, y: int|float}>  $layout  the position of each node that was given one, by id
     * @param  list<string>  $uses  the components the graph names, sorted
     */
    private function __construct(
        private readonly array $nodes,
        private readonly array $edges,
        private readonly array $layout,
        private readonly string $triggerId,
        private readonly bool $callsModel,
        private readonly array $uses,
    ) {}

    /** @throws InvalidGraph with every problem found, not only the first */
    public static function fromArray(array $graph, Registry $registry): self
    {
        $found = self::scan($graph, $registry, false);

        if ($found['problems'] !== []) {
            throw new InvalidGraph(array_map(
                fn (array $problem) => $problem[0] === null ? $problem[1] : "{$problem[0]}: {$problem[1]}",
                $found['problems'],
            ));
        }

        ['nodes' => $nodes, 'layout' => $layout, 'triggers' => $triggers, 'edges' => $edges, 'callsModel' => $callsModel, 'uses' => $uses] = $found;

        // The order of a file is not behaviour: sorted, a reordered file is the same graph and the same hash.
        uksort($nodes, fn ($a, $b) => strcmp((string) $a, (string) $b));
        uksort($layout, fn ($a, $b) => strcmp((string) $a, (string) $b));
        // strcmp, not <=>: two numeric strings would compare as numbers, and the order must not depend on the file's.
        usort($edges, fn ($a, $b) => strcmp($a['from'], $b['from']) ?: strcmp($a['port'], $b['port']) ?: strcmp($a['to'], $b['to']));

        $uses = array_map('strval', array_keys($uses));
        sort($uses, SORT_STRING);

        return new self($nodes, $edges, $layout, $triggers[0], $callsModel, $uses);
    }

    /**
     * What is wrong with a graph, without an exception: the per-node problems without the "{id}: " prefix, and the
     * graph's own. Both are empty exactly when fromArray would not throw. A node id of digits only is an integer key,
     * so a caller casts it to a string.
     *
     * @return array{nodes: array<int|string, list<string>>, graph: list<string>}
     */
    public static function check(mixed $graph, Registry $registry): array
    {
        $result = ['nodes' => [], 'graph' => []];
        foreach (self::scan($graph, $registry, true)['problems'] as [$id, $problem]) {
            if ($id === null) {
                $result['graph'][] = $problem;
            } else {
                $result['nodes'][$id][] = $problem;
            }
        }

        return $result;
    }

    /**
     * The sentences for each node that reads a node the graph does not hold (a rename or delete leaves such a
     * reading), one per distinct path, by the reading node's id. A type that throws in reads() is skipped, so the
     * check never fails on a host's code. Not part of check() or fromArray(): such a version still runs.
     *
     * @return array<int|string, list<string>>
     */
    public static function unread(mixed $graph, Registry $registry): array
    {
        $held = self::held($graph, $registry);

        $unread = [];
        foreach ($held as $id => ['config' => $config, 'node' => $nodeType]) {
            if ($nodeType === null) {
                continue;
            }

            try {
                $paths = $nodeType->reads(FailureSettings::without($config));
            } catch (\Throwable) {
                continue;
            }

            foreach (is_array($paths) ? $paths : [] as $path) {
                if (! is_string($path) || preg_match('/^nodes\.([^.]+)(\..*)?$/s', $path, $found) !== 1 || isset($held[$found[1]])) {
                    continue;
                }
                $sentence = "reads {$path}, and the graph has no node {$found[1]}";
                if (! in_array($sentence, $unread[$id] ?? [], true)) {
                    $unread[$id][] = $sentence;
                }
            }
        }

        return $unread;
    }

    /**
     * A raw graph's nodes as scan() keeps them, by id: a usable id and the first of a duplicate, the config as a map
     * (else empty), and the registered type where it is a `Node`, else null.
     *
     * @return array<int|string, array{type: mixed, config: array<string, mixed>, node: ?Node}>
     */
    public static function held(mixed $graph, Registry $registry): array
    {
        $held = [];
        foreach (self::list(is_array($graph) ? ($graph['nodes'] ?? []) : []) as $raw) {
            $id = is_array($raw) ? ($raw['id'] ?? null) : null;
            if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]+$/', $id) || isset($held[$id])) {
                continue;
            }
            $type = $raw['type'] ?? null;
            $config = $raw['config'] ?? [];
            $nodeType = is_string($type) && $registry->has($type) ? $registry->nodeType($type) : null;
            $held[$id] = [
                'type' => $type,
                'config' => Json::isObject($config) ? $config : [],
                'node' => $nodeType instanceof Node ? $nodeType : null,
            ];
        }

        return $held;
    }

    /**
     * The nodes of a raw graph, stored or typed, that have an id, each with its config as an array; what is not sound is
     * passed over.
     *
     * @return list<array{id: string, type: mixed, config: array<string, mixed>}>
     */
    public static function stored(mixed $graph): array
    {
        $nodes = [];
        foreach (is_array($graph) && is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            if (is_array($node) && is_string($node['id'] ?? null)) {
                $nodes[] = ['id' => $node['id'], 'type' => $node['type'] ?? null, 'config' => is_array($node['config'] ?? null) ? $node['config'] : []];
            }
        }

        return $nodes;
    }

    /**
     * The edges of a raw graph that have a from, a port and a to, in their order, a repeated one each time. With
     * $listed, a graph whose edges have keys of their own has none, as a page draws it.
     *
     * @return list<array{from: string, port: string, to: string}>
     */
    public static function storedEdges(mixed $graph, bool $listed = false): array
    {
        $stored = self::list(is_array($graph) ? ($graph['edges'] ?? null) : null);

        $edges = [];
        foreach ($listed && ! array_is_list($stored) ? [] : $stored as $edge) {
            if (is_array($edge) && is_string($edge['from'] ?? null) && is_string($edge['port'] ?? null) && is_string($edge['to'] ?? null)) {
                $edges[] = ['from' => $edge['from'], 'port' => $edge['port'], 'to' => $edge['to']];
            }
        }

        return $edges;
    }

    /**
     * The node that the first of these edges to leave $id by $port leads to, or null where none does.
     *
     * @param  list<array{from: string, port: string, to: string}>  $edges  a graph's own, or those of storedEdges()
     */
    public static function leadsTo(array $edges, string $id, string $port): ?string
    {
        foreach ($edges as $edge) {
            if ($edge['from'] === $id && $edge['port'] === $port) {
                return $edge['to'];
            }
        }

        return null;
    }

    /**
     * The nodes of a raw graph as a page draws them, by id, the first of a repeated id winning: a type that is no string
     * is empty, and so is a config that is no object. Nodes with keys of their own are none.
     *
     * @return array<int|string, array{type: string, config: array<string, mixed>}>
     */
    public static function storedNodes(mixed $graph): array
    {
        $stored = self::list(is_array($graph) ? ($graph['nodes'] ?? null) : null);

        $nodes = [];
        foreach (array_is_list($stored) ? $stored : [] as $node) {
            if (is_array($node) && is_string($node['id'] ?? null) && ! isset($nodes[$node['id']])) {
                $config = $node['config'] ?? null;
                $nodes[$node['id']] = [
                    'type' => is_string($node['type'] ?? null) ? $node['type'] : '',
                    'config' => Json::isObject($config) ? $config : [],
                ];
            }
        }

        return $nodes;
    }

    /**
     * The dot paths a type reads with this config, each once in the order it says: none for a type that is no `Node` or
     * that throws, and none of what it answers that is no string of UTF-8, which could not be sent in an answer.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function reads(NodeType $type, array $config): array
    {
        if (! $type instanceof Node) {
            return [];
        }

        try {
            $paths = $type->reads(FailureSettings::without($config));
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_unique(array_filter(
            is_array($paths) ? $paths : [],
            fn (mixed $path) => is_string($path) && mb_check_encoding($path, 'UTF-8'),
        )));
    }

    /**
     * The sentences of each trigger's `input` list that cannot be read, by the trigger's id. Not part of check() or
     * fromArray(): a run reads such a list as none, and such a version still runs.
     *
     * @return array<int|string, list<string>>
     */
    public static function inputProblems(mixed $graph): array
    {
        $graph = is_array($graph) ? $graph : [];

        $problems = [];
        $held = [];
        foreach (self::list($graph['nodes'] ?? []) as $raw) {
            $id = is_array($raw) ? ($raw['id'] ?? null) : null;
            if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]+$/', $id) || isset($held[$id])) {
                continue;
            }
            $held[$id] = true;
            $type = $raw['type'] ?? null;
            if (! in_array($type, InputFields::TRIGGERS, true)) {
                continue;
            }
            $config = $raw['config'] ?? [];
            $config = Json::isObject($config) ? $config : [];

            $sentences = InputFields::problems($config['input'] ?? null, $type === ChatTrigger::TYPE);
            if ($sentences !== []) {
                $problems[$id] = $sentences;
            }
        }

        return $problems;
    }

    /**
     * Every problem of a graph, each as its node (null: the graph's own) and the sentence without the node's id, and
     * what fromArray() builds from. With $tolerant (check()) a type that throws is that node's problem, and an answer
     * that is not a list is left out; without it (fromArray()) whatever a type throws goes out.
     *
     * @return array{problems: list<array{?string, string}>, nodes: array, layout: array, triggers: list<string>, edges: list<array>, callsModel: bool, uses: array}
     */
    private static function scan(mixed $graph, Registry $registry, bool $tolerant): array
    {
        $graph = is_array($graph) ? $graph : [];
        $problems = [];
        $failed = [];
        $ask = function (string $id, callable $call, mixed $otherwise) use ($tolerant, &$problems, &$failed) {
            if (! $tolerant) {
                return $call();
            }
            try {
                return $call();
            } catch (\Throwable $e) {
                if (! isset($failed[$id])) {
                    $failed[$id] = true;
                    $problems[] = [$id, 'the node type could not read this config ('.(new \ReflectionClass($e))->getShortName().')'];
                }

                return $otherwise;
            }
        };
        // What a type answers is a list of strings; a tolerant reading drops what is not.
        $strings = fn (mixed $answer) => $tolerant && $answer !== null
            ? self::strings($answer)
            : $answer;

        if (($graph['schema'] ?? null) !== 1) {
            $problems[] = [null, 'schema must be 1'];
        }

        $nodes = [];
        $layout = [];
        $triggers = [];
        $callsModel = false;
        $uses = [];
        foreach (self::list($graph['nodes'] ?? []) as $index => $raw) {
            $id = is_array($raw) ? ($raw['id'] ?? null) : null;
            if (! is_string($id) || $id === '') {
                $problems[] = [null, "node {$index} has no string id"];

                continue;
            }
            if (! preg_match('/^[A-Za-z0-9_-]+$/', $id)) {
                $problems[] = [null, "node id \"{$id}\" may hold only letters, digits, - and _"];

                continue;
            }
            if (isset($nodes[$id])) {
                $problems[] = [$id, 'duplicate id'];

                continue;
            }

            $config = $raw['config'] ?? [];
            if (! Json::isObject($config)) {
                $problems[] = [$id, 'config must be an object'];
                $config = [];
            }
            $position = self::position($raw['position'] ?? null);
            if ($position !== null) {
                $layout[$id] = $position;
            }
            $nodes[$id] = [
                'id' => $id,
                'type' => $raw['type'] ?? null,
                'config' => $config,
            ];

            $type = $nodes[$id]['type'];
            if (! is_string($type) || ! $registry->has($type)) {
                $problems[] = [$id, 'unknown type "'.(is_string($type) ? $type : '').'"'];

                continue;
            }

            $nodeType = $registry->nodeType($type);
            $own = FailureSettings::without($config);
            foreach ($strings($ask($id, fn () => $nodeType->problems($own), [])) as $problem) {
                $problems[] = [$id, $problem];
            }
            $uses["node:{$type}"] = true;
            foreach ($strings($ask($id, fn () => $nodeType->uses($own), [])) as $component) {
                $uses[$component] = true;
            }
            if ($ask($id, fn () => $nodeType->trigger(), false)) {
                $triggers[] = $id;
            }
            $callsModel = $callsModel || $ask($id, fn () => $nodeType->callsModel(), false);
        }

        foreach ($nodes as $id => $node) {
            if (array_key_exists('feedback_for', $node['config'])) {
                $target = $node['config']['feedback_for'];
                if (! is_string($target) || ($nodes[$target]['type'] ?? null) !== 'agent') {
                    $problems[] = [(string) $id, 'feedback_for must be the id of an agent node'];
                }
            }
        }

        $chatTrigger = array_filter($nodes, fn (array $node) => $node['type'] === ChatTrigger::TYPE) !== [];
        foreach ($chatTrigger ? $nodes : [] as $id => $node) {
            if (is_string($node['type']) && $registry->has($node['type']) && $registry->waits($node['type'])) {
                $problems[] = [(string) $id, self::CHAT_CANNOT_WAIT];
            }
        }

        if (count($triggers) !== 1) {
            $problems[] = [null, 'a graph needs exactly one trigger, found '.count($triggers)];
        }

        $edges = [];
        foreach (self::list($graph['edges'] ?? []) as $index => $raw) {
            $edge = [];
            foreach (['from', 'port', 'to'] as $key) {
                if (! is_array($raw) || ! is_string($raw[$key] ?? null)) {
                    $problems[] = [null, "edge {$index}: {$key} must be a string"];
                } else {
                    $edge[$key] = $raw[$key];
                }
            }
            if (count($edge) === 3) {
                $edges[] = $edge;
            }
        }

        foreach ($edges as $edge) {
            $label = "edge {$edge['from']}.{$edge['port']} -> {$edge['to']}";
            $fromOk = isset($nodes[$edge['from']]);
            if (! $fromOk) {
                $problems[] = [null, "{$label}: no node {$edge['from']}"];
            }
            if (! isset($nodes[$edge['to']])) {
                $problems[] = [null, "{$label}: no node {$edge['to']}"];
            }
            if ($fromOk && self::knows($registry, $nodes[$edge['from']])) {
                $from = $nodes[$edge['from']];
                $ports = $strings($ask((string) $edge['from'], fn () => self::ports($registry, $from), null));
                if ($ports !== null && ! in_array($edge['port'], $ports, true)) {
                    $problems[] = [null, "{$label}: node {$edge['from']} has no port {$edge['port']}"];
                }
            }
        }

        foreach ($nodes as $id => $node) {
            if (self::knows($registry, $node)) {
                $wired = array_column(array_filter($edges, fn (array $edge) => $edge['from'] === (string) $id), 'port');
                foreach ($strings($ask((string) $id, fn () => FailureSettings::problems($registry->nodeType($node['type']), $node['config'], $wired), [])) as $problem) {
                    $problems[] = [(string) $id, $problem];
                }
            }
        }

        $seen = [];
        foreach ($edges as $edge) {
            $key = $edge['from']."\0".$edge['port'];
            if (isset($seen[$key]) && isset($nodes[$edge['from']])) {
                $problems[] = [null, "{$edge['from']}.{$edge['port']}: more than one edge leaves this port"];
            }
            $seen[$key] = true;
        }

        $bounded = [];
        foreach ($nodes as $id => $node) {
            if (self::knows($registry, $node)) {
                $bounded[$id] = $strings($ask((string) $id, fn () => $registry->nodeType($node['type'])->bounds(), []));
            }
        }
        array_push($problems, ...self::astray($nodes, $edges, $triggers, $bounded, $registry));

        return [
            'problems' => $problems,
            'nodes' => $nodes,
            'layout' => $layout,
            'triggers' => $triggers,
            'edges' => $edges,
            'callsModel' => $callsModel,
            'uses' => $uses,
        ];
    }

    /**
     * What is wrong with the ways through a graph: a node no edge reaches, a cycle that may never end, and a loop that
     * cannot be played.
     *
     * @param  array<int|string, array{id: string, type: mixed, config: array<string, mixed>}>  $nodes
     * @param  list<array{from: string, port: string, to: string}>  $edges
     * @param  list<string>  $triggers
     * @param  array<int|string, list<string>>  $bounded  each node's bounding ports
     * @return list<array{?string, string}>
     */
    private static function astray(
        array $nodes,
        array $edges,
        array $triggers,
        array $bounded,
        Registry $registry,
    ): array {
        $problems = [];
        if (count($triggers) === 1) {
            foreach (array_keys(array_diff_key($nodes, self::reach($triggers[0], $edges))) as $id) {
                $problems[] = [(string) $id, 'no edge reaches this node from the trigger'];
            }
        }
        if (self::hasCycleWithout($bounded, $nodes, $edges)) {
            $problems[] = [null, 'a cycle passes through no port that bounds it'];
        }
        $ports = fn (string $id) => self::portsRead($registry, $nodes[$id]);

        return [...$problems, ...LoopSteps::problems(['nodes' => array_values($nodes), 'edges' => $edges], $ports)];
    }

    /** The trigger node: ['id', 'type', 'config']. */
    public function trigger(): array
    {
        return $this->nodes[$this->triggerId];
    }

    public function node(string $id): array
    {
        return $this->nodes[$id] ?? throw new \OutOfBoundsException("No node {$id} in this graph.");
    }

    /** The node the edge from that port leads to, or null. */
    public function next(string $id, string $port): ?string
    {
        return self::leadsTo($this->edges, $id, $port);
    }

    /** @return list<array> sorted by id */
    public function nodes(): array
    {
        return array_values($this->nodes);
    }

    public function callsModel(): bool
    {
        return $this->callsModel;
    }

    /**
     * The host components this graph names, sorted: `node:<type>` for every node type in it, and what each node's
     * config names (its tools, guard, history builder). A version's hash takes the declared versions of these alone.
     *
     * @return list<string>
     */
    public function uses(): array
    {
        return $this->uses;
    }

    /**
     * The behaviour form, which is what a version stores and hashes: no positions, nodes sorted by id,
     * edges by from, port and to, and keys sorted at every level; every other list keeps its order.
     */
    public function toArray(): array
    {
        return Canonical::sorted([
            'schema' => 1,
            'nodes' => array_values($this->nodes),
            'edges' => $this->edges,
        ]);
    }

    /**
     * Where an editor draws each node that was given a position, by id: not behaviour, so not hashed, and free to
     * change. A node without one has no entry: it was not placed, which is not the same as placed at the origin.
     *
     * @return array<string, array{x: int|float, y: int|float}>
     */
    public function layout(): array
    {
        return $this->layout;
    }

    /** Whether any node gave a position. */
    public function hasLayout(): bool
    {
        return $this->layout !== [];
    }

    /** @return array{x: int|float, y: int|float}|null null unless both are numbers, or numeric strings (stored as numbers) */
    private static function position(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $position = [];
        foreach (['x', 'y'] as $axis) {
            $number = self::coordinate($raw[$axis] ?? null);
            if ($number === null) {
                return null;
            }
            $position[$axis] = $number;
        }

        return $position;
    }

    /** A coordinate as a position holds it: an int, a finite float, or a numeric string as its number; null for anything else. */
    public static function coordinate(mixed $value): int|float|null
    {
        if (is_string($value) && is_numeric($value)) {
            $value += 0;
        }

        return (is_int($value) || (is_float($value) && is_finite($value))) ? $value : null;
    }

    private static function list(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function knows(Registry $registry, array $node): bool
    {
        return is_string($node['type']) && $registry->has($node['type']);
    }

    /**
     * The ports of a node as a tolerant reading hears them: null where its type is not registered or ports() throws.
     *
     * @param  array{type: mixed, config: array<string, mixed>}  $node
     * @return ?list<string>
     */
    public static function portsRead(Registry $registry, array $node): ?array
    {
        if (! self::knows($registry, $node)) {
            return null;
        }

        try {
            return self::strings(self::ports($registry, $node));
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string> what a type answers, what is no string dropped */
    private static function strings(mixed $answer): array
    {
        return array_values(array_filter(is_array($answer) ? $answer : [], 'is_string'));
    }

    private static function ports(Registry $registry, array $node): array
    {
        return FailureSettings::ports($registry->nodeType($node['type']), $node['config']);
    }

    /**
     * The ids a run can come to from the node $from of a stored graph, $from among them, when it leaves that node by
     * any port but $not; an edge that does not read is passed over.
     *
     * @return array<int|string, true>
     */
    public static function reachedBut(mixed $graph, string $from, string $not): array
    {
        $edges = array_filter(self::storedEdges($graph), fn (array $edge) => $edge['from'] !== $from || $edge['port'] !== $not);

        return self::reach($from, $edges);
    }

    /**
     * The ids a run can come to from the node $from of a stored graph when it leaves that node by $port, without passing
     * it again and without $from itself; an edge that does not read is passed over.
     *
     * @return array<int|string, true>
     */
    public static function reachedBy(mixed $graph, string $from, string $port): array
    {
        $edges = array_filter(self::storedEdges($graph), fn (array $edge) => $edge['from'] !== $from || $edge['port'] === $port);

        return array_diff_key(self::reach($from, $edges), [$from => true]);
    }

    /** @return array<string, true> */
    private static function reach(string $from, array $edges): array
    {
        $reached = [$from => true];
        $queue = [$from];
        while ($queue !== []) {
            $id = array_shift($queue);
            foreach ($edges as $edge) {
                if ($edge['from'] === $id && ! isset($reached[$edge['to']])) {
                    $reached[$edge['to']] = true;
                    $queue[] = $edge['to'];
                }
            }
        }

        return $reached;
    }

    /**
     * A cycle that ends is one that leaves some node by a port that node bounds; so with every such
     * edge cut, any cycle left is one that may never end.
     *
     * @param  array<string, list<string>>  $bounded  each node's bounding ports
     */
    private static function hasCycleWithout(array $bounded, array $nodes, array $edges): bool
    {
        $adjacent = [];
        foreach ($edges as $edge) {
            if (isset($nodes[$edge['from']], $nodes[$edge['to']])
                && ! in_array($edge['port'], $bounded[$edge['from']] ?? [], true)) {
                $adjacent[$edge['from']][] = $edge['to'];
            }
        }

        $state = [];
        $visit = function (string $id) use (&$visit, &$state, $adjacent): bool {
            $state[$id] = 1;
            foreach ($adjacent[$id] ?? [] as $to) {
                if (($state[$to] ?? 0) === 1 || (($state[$to] ?? 0) === 0 && $visit($to))) {
                    return true;
                }
            }
            $state[$id] = 2;

            return false;
        };

        foreach (array_keys($nodes) as $id) {
            if (($state[$id] ?? 0) === 0 && $visit($id)) {
                return true;
            }
        }

        return false;
    }
}
