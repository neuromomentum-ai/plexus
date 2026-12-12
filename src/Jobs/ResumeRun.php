<?php

namespace NeuroMomentum\Plexus\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use NeuroMomentum\Plexus\Queued\WaitingRuns;

/**
 * Takes a run on once its wait is answered, and plays it on. A conditional write on the wait and its run lets one copy
 * take it, so a second delivery takes nothing. failed() closes the run as abandoned only for a wait taken on and still
 * the run's latest; with retry_after below the timeout the playing copy then stores no ending.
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
