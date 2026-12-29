<?php

namespace NeuroMomentum\Plexus\Runs;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use NeuroMomentum\Plexus\Models\Step;

/** The number of the try each step row of a run was. */
final class Tries
{
    /**
     * By the row's id: 1, or one more than the row before it where that is of the same node, failed, left by no port,
     * and no going on lies between them.
     *
     * @param  EloquentCollection<int, Step>  $steps  in the order of the run
     * @param  list<int>  $ends  the last step's number at each ending the run went on from
     * @return array<int, int>
     */
    public static function numbers(EloquentCollection $steps, array $ends): array
    {
        $numbers = [];
        $try = 1;
        $before = null;
        foreach ($steps as $step) {
            $again = $before !== null && $before->node_id === $step->node_id
                && $before->failure !== null && $before->port === null
                && ! array_filter($ends, fn (int $end) => $before->sequence <= $end && $end < $step->sequence);
            $try = $again ? $try + 1 : 1;
            $numbers[$step->getKey()] = $try;
            $before = $step;
        }

        return $numbers;
    }
}
