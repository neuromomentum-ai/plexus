<?php

namespace NeuroMomentum\Plexus\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use NeuroMomentum\Plexus\Queued\QueuedRuns;

/**
 * Plays one queued run. A conditional write on the row lets one copy play, so a second delivery plays nothing.
 * failed() closes the row as abandoned, so retry_after must exceed the job's timeout (docs/guides/background-runs.md),
 * or a live play ends unstored.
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
