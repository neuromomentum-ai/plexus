<?php

namespace NeuroMomentum\Plexus\Runs;

/**
 * The words a run's `failure` column holds. They are stored and read by hosts as strings, so they never change.
 */
final class RunFailure
{
    public const string LIMIT = 'limit';

    public const string EXPIRED = 'expired';

    public const string NODE = 'node';

    public const string QUEUE = 'queue';

    public const string STOPPED = 'stopped';
}
