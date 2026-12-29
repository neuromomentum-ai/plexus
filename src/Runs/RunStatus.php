<?php

namespace NeuroMomentum\Plexus\Runs;

/**
 * The words a run's `status` column holds. They are stored and read by hosts as strings, so they never change.
 */
final class RunStatus
{
    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string WAITING = 'waiting';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    public const string REFUSED = 'refused';

    /** Every status a run's row can hold. */
    public const array ALL = [self::QUEUED, self::RUNNING, self::WAITING, self::DONE, self::FAILED, self::REFUSED];

    /** The statuses of a run that has not ended. */
    public const array UNDER_WAY = [self::QUEUED, self::RUNNING, self::WAITING];

    /** The statuses of a run that did not end well. */
    public const array UNWELL = [self::FAILED, self::REFUSED];

    /** The statuses a run can go on from: failed, or queued, where it has waited past its minutes. */
    public const array GOES_ON = [self::FAILED, self::QUEUED];
}
