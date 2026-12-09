<?php

namespace NeuroMomentum\Plexus\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use NeuroMomentum\Plexus\Queued\QueuedRuns;

/**
 * Plays one queued run. It holds two integers, not a model: the row is read afresh when it runs.
 *
 * What makes one player of a run the only one is the conditional write a job makes on the row before it plays,
 * never the queue: no unique lock, no cache, no middleware, no retry. A copy of a job whose run is already taken, or
 * closed, plays nothing and raises nothing, so a job delivered twice plays its run once.
 *
 * failed() closes the run when the queue gives the job up: a worker killed in the middle of a play leaves its job
 * reserved, and the queue fails it once retry_after has passed, without handle(). The row is closed as abandoned,
 * whether it was taken (the worker died) or never was, and only if it is still queued or running. With retry_after
 * longer than the job's timeout, as docs/guides/background-runs.md asks, a job the queue gives up is one whose worker is dead. With a
 * shorter one the queue fails the second delivery while the first copy is still in its model call: the row is then
 * closed once, as abandoned, and the play that ends after it finds the row closed, stores nothing of its ending and
 * raises nothing; its steps are kept, and nothing is played twice.
 */
class RunQueued implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * $timeout is set where the job is dispatched: the flow's deadline plus 30 seconds. $asked is the asking time as
     * Unix seconds: a second guard against a run played long after it was asked for, which reads no wall clock.
     */
    public function __construct(public int $run, public int $timeout, public int $asked) {}

    public function handle(QueuedRuns $runs): void
    {
        $runs->play($this->run, $this->asked, $this->timeout);
    }

    /** Called by the queue when it gives this job up; it closes what the dead worker left, and nothing else. */
    public function failed(?\Throwable $exception): void
    {
        app(QueuedRuns::class)->abandon($this->run);
    }
}
