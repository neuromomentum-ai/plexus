<?php

namespace NeuroMomentum\Plexus\Queued;

use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * The only reader of `plexus.queued`. Each sub-key is defaulted here by itself: a host's config is merged one level
 * deep, so a host that sets one sub-key, or has no `queued` key at all, must still read the other defaults.
 */
final class Config
{
    /** Minutes a run may wait on the queue before it counts as expired: at least 1, whatever is configured. */
    public static function expireMinutes(): int
    {
        return max(1, (int) (config('plexus.queued.expire_minutes') ?? 15));
    }

    /** The seconds a queued run may be played for when its flow sets no time_limit of its own: at least 1. */
    public static function timeLimit(): int
    {
        return max(1, (int) (config('plexus.queued.time_limit') ?? 240));
    }

    /** The queue the jobs of runs go to: their own, or the one the evaluations use (null names the default). */
    public static function queue(): ?string
    {
        $own = config('plexus.queued.queue');

        return $own === null || $own === '' ? PlexusConfig::queueName() : $own;
    }
}
