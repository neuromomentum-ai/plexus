<?php

namespace NeuroMomentum\Plexus\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use NeuroMomentum\Plexus\Queued\HaltedRuns;

/** Plays a failed run on from its kept state. */
class GoOnRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * $turn says which going on from the kept state $halt this is. $timeout and $asked are those of a first start's job
     * ({@see RunQueued}).
     */
    public function __construct(public int $halt, public int $turn, public int $timeout, public int $asked) {}

    public function handle(HaltedRuns $runs): void
    {
        $runs->play($this->halt, $this->turn, $this->asked, $this->timeout);
    }

    /** Called by the queue when it gives this job up; it closes what this going on left, and nothing else. */
    public function failed(?\Throwable $exception): void
    {
        app(HaltedRuns::class)->abandon($this->halt, $this->turn);
    }
}
