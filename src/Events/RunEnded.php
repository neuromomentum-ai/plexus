<?php

namespace NeuroMomentum\Plexus\Events;

use NeuroMomentum\Plexus\Models\Run;

/**
 * Raised at each ending of a row asked for through the queue, of a refused call of a flow outside an evaluation and of
 * a run that waited or went on: done, failed, refused, expired, abandoned or not handed over. None for a stop at a wait
 * (RunWaiting is raised), a draft's run from the editor or what it calls, nor for other runs of Plexus::run() or calls.
 */
final class RunEnded
{
    /**
     * How many of the run's steps failed and were left by their port `error`, read from the run object the event was
     * given; 0 where that object holds no count.
     */
    public readonly int $failedSteps;

    public function __construct(
        /** The row as the ending left it. */
        public readonly Run $run,
    ) {
        $this->failedSteps = $run->failedSteps();
    }
}
