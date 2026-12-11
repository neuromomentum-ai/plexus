<?php

namespace NeuroMomentum\Plexus\Runs;

/**
 * The words a run's `triggered_by` column holds. They are stored and read by hosts as strings, so they never change.
 */
final class StartedBy
{
    public const string MANUAL = 'manual';

    public const string CHAT = 'chat';

    public const string SCHEDULE = 'schedule';

    public const string WEBHOOK = 'webhook';

    public const string EVALUATION = 'evaluation';

    /** Every kind of start a run's row can hold, in the order the runs' filter accepts them. */
    public const array ALL = [self::MANUAL, self::CHAT, self::EVALUATION, self::SCHEDULE, self::WEBHOOK];

    /** The kinds a queued run can be asked by. */
    public const array QUEUED = [self::MANUAL, self::SCHEDULE, self::WEBHOOK];

    /** The kinds no one was watching. */
    public const array UNATTENDED = [self::SCHEDULE, self::WEBHOOK];
}
