<?php

namespace NeuroMomentum\Plexus\Runs;

use NeuroMomentum\Plexus\Models\Run;

/** Whether a run is a draft's run from the editor, by itself or by the run that called it. */
final class Draft
{
    /** No query for a run that nothing called, one for each call on the way up; a run whose caller is gone is none. */
    public static function is(Run $run): bool
    {
        return Unwatched::top($run)?->triggered_by === StartedBy::DRAFT;
    }
}
