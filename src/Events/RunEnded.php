<?php

namespace NeuroMomentum\Plexus\Events;

use NeuroMomentum\Plexus\Models\Run;

/**
 * Raised at each ending of a row asked for through the queue, of a refused call of a flow outside an evaluation and of
 * a run that waited or went on: done, failed, refused, expired, abandoned or not handed over. None for a stop at a wait
 * (RunWaiting is raised), nor for other runs of Plexus::run() or called runs. The run is the row as the ending left it.
 */
final class RunEnded
{
    /**
     * How many of the run's steps failed and were left by their port `error`, read from the run object the event was
     * given; 0 where that object holds no count.
     */
    public readonly int $failedSteps;

    public function __construct(public readonly Run $run)
    {
        $this->failedSteps = $run->failedSteps();
    }
}
