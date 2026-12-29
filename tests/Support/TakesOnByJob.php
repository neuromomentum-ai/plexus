<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Bus;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Run;

/** Takes an answered run on by its job, for a test that fakes ResumeRun on the bus and uses WaitingFlow. */
trait TakesOnByJob
{
    /** Plays the one job handed over for the run's latest wait, as a worker does, and answers the run as it is stored. */
    private function takenOn(Run $run): Run
    {
        $wait = $this->waitOf($run)->getKey();
        $job = Bus::dispatched(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $wait)->sole();
        $this->app->forgetScopedInstances();
        $this->app->call([$job, 'handle']);

        return $run->fresh();
    }
}
