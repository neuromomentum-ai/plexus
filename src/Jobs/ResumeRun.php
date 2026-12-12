<?php

namespace NeuroMomentum\Plexus\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use NeuroMomentum\Plexus\Queued\WaitingRuns;

/**
 * Takes a run on once its wait is answered, and plays it on. It holds two integers, not a model: the wait and its run
 * are read afresh when it runs.
 *
 * What makes one taker of a wait the only one is the conditional write a job makes on the wait and on its run before it
 * plays, never the queue: no unique lock, no cache, no middleware, no retry. A copy of a job, or a job of a wait whose
 * run has waited again since, takes nothing and raises nothing.
 *
 * failed() closes the run as abandoned when the queue gives the job up, and the step the run left open at its wait
 * with it, only when the wait was taken on and is still the run's latest: a run that still waits is left for the sweep,
 * and a late job of an earlier round leaves the round that plays alone. A copy of the job for the same wait, given up
 * after the other copy took the run on, cannot be told from it: the run is then closed once, as abandoned, while that
 * copy plays, which stores nothing of its ending and raises nothing; its steps are kept, as with RunQueued when the
 * queue's retry_after is shorter than the job's timeout.
 */
class ResumeRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** $timeout is set where the job is dispatched: the flow's deadline plus 30 seconds. */
    public function __construct(public int $wait, public int $timeout) {}

    public function handle(WaitingRuns $runs): void
    {
        $runs->resume($this->wait, $this->timeout);
    }

    /** Called by the queue when it gives this job up; it closes what the dead worker took on, and nothing else. */
    public function failed(?\Throwable $exception): void
    {
        app(WaitingRuns::class)->abandon($this->wait);
    }
}
