<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\ForEachNode;

/**
 * Which steps of a stored graph are the steps of a loop, and what is wrong with its loops.
 *
 * @phpstan-type Stored array{type: string, config: array<string, mixed>}
 * @phpstan-type Edge array{from: string, port: string, to: string}
 */
final class LoopSteps
{
    /**
     * @param  array<int|string, Stored>  $nodes
     * @param  list<Edge>  $edges
     * @param  array<int|string, list<string>>  $loops
     * @param  array<int|string, list<string>>  $within
     * @param  \Closure(string): ?list<string>  $ports
     */
    private function __construct(
        private readonly array $nodes,
        private readonly array $edges,
        private readonly array $loops,
        private readonly array $within,
        private readonly \Closure $ports,
    ) {}

    /**
     * The steps of each loop by its id: what a run can come to by the port `each` without passing the loop again, in
     * the graph's order. Never throws.
     *
     * @return array<int|string, list<string>>
     */
    public static function of(mixed $graph): array
    {
        $nodes = Graph::storedNodes($graph);

        $loops = [];
        foreach ($nodes as $id => $node) {
            if ($node['type'] === ForEachNode::TYPE) {
                $steps = array_intersect_key($nodes, Graph::reachedBy($graph, (string) $id, ForEachNode::EACH));
                $loops[$id] = array_map(strval(...), array_keys($steps));
            }
        }

        return $loops;
    }

    /**
     * The steps of each loop as of() answers them, without those that are reached from outside it too and what only
     * those lead to: a wrong edge out of a loop makes no step after it one in it. Never throws.
     *
     * @return array<int|string, list<string>>
     */
    public static function within(mixed $graph): array
    {
        $within = [];
        foreach (self::of($graph) as $loop => $steps) {
            $shared = self::shared((string) $loop, $steps, $graph);
            $left = array_filter(Graph::storedEdges($graph), fn (array $edge) => ! in_array($edge['to'], $shared, true));
            $reached = Graph::reachedBy(['edges' => $left], (string) $loop, ForEachNode::EACH);
            $within[$loop] = array_values(array_filter($steps, fn (string $id) => isset($reached[$id])));
        }

        return $within;
    }

    /**
     * The loop of each step of one, by the step's id; a step of two is given the first in the graph's order.
     *
     * @return array<int|string, string>
     */
    public static function loopOf(mixed $graph): array
    {
        $loopOf = [];
        foreach (self::of($graph) as $loop => $steps) {
            $loopOf += array_fill_keys($steps, (string) $loop);
        }

        return $loopOf;
    }

    /**
     * What is wrong with the loops of a graph, each as its node and the sentence without the node's id. `$ports`
     * answers a node's ports as Graph::portsRead() reads them; a type of that name with no port `each` is no loop.
     *
     * @param  \Closure(string): ?list<string>  $ports
     * @return list<array{string, string}>
     */
    public static function problems(mixed $graph, \Closure $ports): array
    {
        $isLoop = fn (int|string $id) => in_array(ForEachNode::EACH, $ports((string) $id) ?? [], true);
        $loops = array_filter(self::of($graph), $isLoop, ARRAY_FILTER_USE_KEY);
        $read = new self(Graph::storedNodes($graph), Graph::storedEdges($graph), $loops, self::within($graph), $ports);

        return array_merge(...array_map(
            fn (int|string $loop) => $read->said((string) $loop, self::shared((string) $loop, $loops[$loop], $graph)),
            array_keys($loops),
        ));
    }

    /**
     * What is wrong with one loop, `$shared` being its steps that are reached from outside it too.
     *
     * @param  list<string>  $shared
     * @return list<array{string, string}>
     */
    private function said(string $loop, array $shared): array
    {
        if (Graph::leadsTo($this->edges, $loop, ForEachNode::EACH) === null) {
            return [[$loop, 'the port each leads nowhere']];
        }

        return [
            ...$this->comesBack($loop) ? [] : [[$loop, 'the steps of the loop do not come back to it']],
            // The steps after a loop that shares one count as its own, and their open ports are no fault of theirs.
            ...$shared === [] ? $this->open($loop) : [],
            ...$this->misplaced($loop),
            ...$this->notes($loop),
            ...array_map(
                fn (string $id) => [$id, "is reached both from inside the loop {$loop} and from outside it"],
                $shared,
            ),
        ];
    }

    private function comesBack(string $loop): bool
    {
        foreach ($this->edges as $edge) {
            if ($edge['to'] === $loop && in_array($edge['from'], $this->loops[$loop], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ports of a loop's steps that no edge leaves. One said elsewhere is left out: the failure's port that is on,
     * and the port `each` of a step that is itself a loop.
     *
     * @return list<array{string, string}>
     */
    private function open(string $loop): array
    {
        $problems = [];
        foreach ($this->loops[$loop] as $id) {
            $said = [];
            if (($this->nodes[$id]['config'][FailureSettings::ON_FAILURE] ?? null) === FailureSettings::PORT) {
                $said[] = FailureSettings::PORT;
            }
            if (isset($this->loops[$id])) {
                $said[] = ForEachNode::EACH;
            }
            foreach (array_diff(($this->ports)($id) ?? [], $said) as $port) {
                if (Graph::leadsTo($this->edges, $id, $port) === null) {
                    $problems[] = [$id, "the port {$port} leads nowhere. "
                        ."A step of the loop {$loop} leads on to a step or back to {$loop}."];
                }
            }
        }

        return $problems;
    }

    /**
     * The steps of a type that no loop may hold: another loop, then a step that ends the run.
     *
     * @return list<array{string, string}>
     */
    private function misplaced(string $loop): array
    {
        $loops = [];
        $outputs = [];
        foreach ($this->within[$loop] as $id) {
            if (isset($this->loops[$id])) {
                $loops[] = [$id, "a loop cannot stand inside the loop {$loop}. "
                    .'Put it into a flow of its own and call that flow with a Sub-flow step.'];
            } elseif ($this->nodes[$id]['type'] === 'output') {
                $outputs[] = [$id, "an Output step ends the run, so it cannot stand in the loop {$loop}. "
                    .'Put it after the loop.'];
            }
        }

        return [...$loops, ...$outputs];
    }

    /**
     * The nodes outside a loop that would hand a note to an agent in it, which an item starts without.
     *
     * @return list<array{string, string}>
     */
    private function notes(string $loop): array
    {
        $problems = [];
        foreach ($this->nodes as $id => $node) {
            $agent = $node['config']['feedback_for'] ?? null;
            if (
                in_array($agent, $this->within[$loop], true) && $this->nodes[$agent]['type'] === 'agent'
                && ! in_array((string) $id, $this->loops[$loop], true)
            ) {
                $problems[] = [(string) $id, "feedback_for names {$agent}, a step of the loop {$loop}. "
                    .'No note passes into a loop.'];
            }
        }

        return $problems;
    }

    /**
     * The steps of a loop that an edge leads to from a node outside it, the loop's own port `each` left out.
     *
     * @param  list<string>  $steps
     * @return list<string>
     */
    private static function shared(string $loop, array $steps, mixed $graph): array
    {
        $nodes = Graph::storedNodes($graph);
        $entered = [];
        foreach (Graph::storedEdges($graph) as ['from' => $from, 'port' => $port, 'to' => $to]) {
            $isInside = in_array($from, $steps, true) || ($from === $loop && $port === ForEachNode::EACH);
            if (! $isInside && isset($nodes[$from])) {
                $entered[] = $to;
            }
        }

        return array_values(array_intersect($steps, $entered));
    }
}
