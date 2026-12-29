<?php

namespace NeuroMomentum\Plexus\Events;

use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;

/**
 * Raised once each time a run stops at a node that waits, or a stopped run is put back to wait, after the commit that
 * stored the wait, whoever started the run. The run is the row as the stop left it, `waiting`; the wait is the row it waits in. A waiting run has not ended:
 * it raises no RunEnded until it does.
 */
final class RunWaiting
{
    public function __construct(public readonly Run $run, public readonly Wait $wait) {}
}
