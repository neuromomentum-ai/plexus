<?php

namespace NeuroMomentum\Plexus\Events;

use NeuroMomentum\Plexus\Models\Run;

/**
 * Raised once for each stored row that was asked for through the queue, by whoever's write ended it and by nobody
 * else: done, failed, refused, expired, abandoned or not handed over. The run is the row as the ending left it. A run
 * played inside Plexus::run() raises none.
 */
final class RunEnded
{
    public function __construct(public readonly Run $run) {}
}
