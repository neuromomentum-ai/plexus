<?php

namespace NeuroMomentum\Plexus\Graph;

/**
 * Problems kept by node id, worded without the id: as lines that name the node, and two such sets as one. A node id
 * made only of digits is an integer key, as PHP's arrays make it, and prints as the same digits.
 */
final class NodeProblems
{
    /**
     * @param  array<int|string, list<string>>  $byNode
     * @return list<string> each problem as "{id}: {problem}", node by node, in the order given
     */
    public static function lines(array $byNode): array
    {
        $lines = [];
        foreach ($byNode as $id => $problems) {
            foreach ($problems as $problem) {
                $lines[] = "{$id}: {$problem}";
            }
        }

        return $lines;
    }

    /**
     * @param  array<int|string, list<string>>  $into
     * @param  array<int|string, list<string>>  $more
     * @return array<int|string, list<string>> $into with each of $more's problems after its node's own; a node new to $into comes last
     */
    public static function merged(array $into, array $more): array
    {
        foreach ($more as $id => $problems) {
            foreach ($problems as $problem) {
                $into[$id][] = $problem;
            }
        }

        return $into;
    }
}
