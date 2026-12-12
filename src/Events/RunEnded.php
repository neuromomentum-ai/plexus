<?php

namespace NeuroMomentum\Plexus\Events;

use NeuroMomentum\Plexus\Models\Run;

/**
 * Raised once for each stored row asked for through the queue, and for each run that ends after a wait:
 * done, failed, refused, expired, abandoned or not handed over. The run is the row as the ending left it.
 * A run that stops at a wait raises none (RunWaiting is raised); nor does a run of Plexus::run() that never waits.
 */
final class RunEnded
{
    public function __construct(public readonly Run $run) {}
}
