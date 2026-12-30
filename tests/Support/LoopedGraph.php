<?php

namespace NeuroMomentum\Plexus\Tests\Support;

/** A stored graph with a loop in it. */
trait LoopedGraph
{
    /** The graph with a loop put after its trigger, whose one step comes back to it by the port `a` alone. */
    private function withLoop(array $graph): array
    {
        $case = ['port' => 'a', 'path' => 'nodes.each_item.number', 'equals' => '1'];
        $graph['nodes'][] = ['id' => 'each_item', 'type' => 'foreach', 'config' => ['list' => 'input.history']];
        $graph['nodes'][] = ['id' => 'first', 'type' => 'condition', 'config' => ['cases' => [$case]]];
        $graph['edges'][0]['to'] = 'each_item';
        $graph['edges'][] = ['from' => 'each_item', 'port' => 'each', 'to' => 'first'];
        $graph['edges'][] = ['from' => 'first', 'port' => 'a', 'to' => 'each_item'];
        $graph['edges'][] = ['from' => 'each_item', 'port' => 'done', 'to' => 'decide'];

        return $graph;
    }
}
