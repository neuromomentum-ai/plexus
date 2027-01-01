<?php

namespace NeuroMomentum\Plexus\Runs;

use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;

/** Whether no one was watching a run, so that its failure is news to everyone. */
final class Unwatched
{
    /** The kinds a person asks for: watched until the run has waited, unless the application queued it. */
    private const array BY_A_PERSON = [StartedBy::MANUAL, StartedBy::DRAFT];

    /**
     * A called run is judged by the run that called it, up to one that no flow called; where a caller's row is gone,
     * it was watched. Asks one query for each call on the way up, and one for the waits of a run a person asked for.
     */
    public static function is(Run $run): bool
    {
        $run = self::top($run);

        return $run !== null && ! self::ruledOut($run)
            && (! in_array($run->triggered_by, self::BY_A_PERSON, true) || self::queuedByTheApplication($run) || self::waited($run));
    }

    /** The run that started the chain of calls a run stands in, itself where nothing called it; null where one is gone. */
    public static function top(Run $run): ?Run
    {
        while ($run !== null && $run->triggered_by === StartedBy::SUBFLOW) {
            // From the writer: a caller a replica does not hold yet is not one that is gone.
            $run = Run::query()->useWritePdo()->whereKey($run->calledBy())
                ->first(['id', 'triggered_by', 'queued_at', 'caller', 'origin_run_id']);
        }

        return $run;
    }

    /**
     * Whether the run's own row already says that someone was watching, with no query. A called run's row does not, nor
     * does that of a run asked for by hand, which may have waited.
     */
    public static function ruledOut(Run $run): bool
    {
        return ! in_array($run->triggered_by, [...self::BY_A_PERSON, ...StartedBy::UNATTENDED], true);
    }

    /** Whether the application's code or the console queued this run, where the dashboard does it for a person. */
    private static function queuedByTheApplication(Run $run): bool
    {
        // As stored: a host that has not run the migration has no queued_at, which a strict model would throw at.
        $stored = $run->getAttributes();

        return ($stored['queued_at'] ?? null) !== null && ! RunNow::askedBy($run->triggered_by, $stored['caller'] ?? null);
    }

    /** Whether the run has stopped at a wait: who asked for it was given a run that waits, and may be gone since. */
    private static function waited(Run $run): bool
    {
        // Its resumed_at says less: "Go on" writes it too.
        return Wait::migrated() && Wait::madeAfter($run->getKey(), 0);
    }
}
