<?php

namespace NeuroMomentum\Plexus\Events;

use NeuroMomentum\Plexus\Models\Run;

/**
 * Raised once for each stored row asked for through the queue, each refused call of a flow outside an evaluation and
 * each run that ends after a wait: done, failed, refused, expired, abandoned or not handed over. The run is the row as
 * the ending left it. None for a stop at a wait (RunWaiting is raised), nor for a run of Plexus::run() or a called run
 * that never waits.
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
