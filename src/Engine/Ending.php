<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Support\Reporting;
use NeuroMomentum\Plexus\Triggers\Firings;

/** Who is told that a run ended. */
final class Ending
{
    /**
     * Tells the breaker and the triggers of a run played where it was asked for. Only of an ending this play wrote: a
     * run that waited may have been ended since, by one who told them.
     */
    public function played(Flow $flow, Run $run): void
    {
        if ($run->endedByItsPlay) {
            app(Breaker::class)->report($flow, $run);
            app(Firings::class)->ofRun($run, $flow);
        }
    }

    /**
     * Raises RunEnded with the run as the origin of what a listener starts. With $reporting, what a listener throws is
     * reported and not let out.
     */
    public function raise(Run $run, bool $reporting = false): void
    {
        try {
            app(Playing::class)->during($run, fn () => event(new RunEnded($run)));
        } catch (\Throwable $error) {
            $reporting ? Reporting::quietly($error) : throw $error;
        }
    }
}
