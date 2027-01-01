<?php

namespace NeuroMomentum\Plexus\Engine;

use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Mail\MailFailures;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\Draft;
use NeuroMomentum\Plexus\Support\Reporting;
use NeuroMomentum\Plexus\Triggers\Firings;

/** Who is told that a run ended. */
final class Ending
{
    /**
     * Tells the breaker, the triggers and the mails about failures of a run played where it was asked for. Only of an
     * ending this play wrote: a run that waited may have been ended since, by one who told them.
     */
    public function played(Flow $flow, Run $run): void
    {
        if ($run->endedByItsPlay) {
            app(Breaker::class)->report($flow, $run);
            app(Firings::class)->ofRun($run, $flow);
            app(MailFailures::class)->ended($run);
        }
    }

    /**
     * Tells the triggers, then raises RunEnded and tells the mails (raise()): a listener that throws loses no firing.
     * With $reporting, what it throws is reported and not let out.
     */
    public function told(Run $run, ?Flow $flow = null, bool $reporting = false): void
    {
        app(Firings::class)->ofRun($run, $flow);
        $this->raise($run, $reporting);
    }

    /**
     * As told(), with the event raised once the writes on the run's connection have committed, and $then after it
     * however it ended.
     */
    public function toldOnceCommitted(Run $run, bool $reporting, \Closure $then): void
    {
        // Outside the closure: whether triggers are heard is asked now, and the firing waits for the commit itself.
        app(Firings::class)->ofRun($run);
        DB::connection($run->getConnectionName())->afterCommit(function () use ($run, $reporting, $then) {
            try {
                $this->raise($run, $reporting);
            } finally {
                $then();
            }
        });
    }

    /**
     * Raises RunEnded, but for a draft's run, with the run as the origin of what a listener starts, then tells the mails
     * about failures: a mail server that hangs loses no event, and a listener that throws loses no mail. With
     * $reporting, what a listener throws is reported and not let out.
     */
    public function raise(Run $run, bool $reporting = false): void
    {
        try {
            if (! Draft::is($run)) {
                app(Playing::class)->during($run, fn () => event(new RunEnded($run)));
            }
        } catch (\Throwable $error) {
            $reporting ? Reporting::quietly($error) : throw $error;
        } finally {
            app(MailFailures::class)->ended($run);
        }
    }
}
