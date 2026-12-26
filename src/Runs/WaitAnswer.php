<?php

namespace NeuroMomentum\Plexus\Runs;

/**
 * The words a wait's `answer` column holds; null while the run waits. They are stored and read by hosts as strings, so
 * they never change.
 */
final class WaitAnswer
{
    public const string YES = 'yes';

    public const string NO = 'no';

    /** A person was waited for and no one answered before the limit. */
    public const string NONE = 'none';

    /** The time waited for has passed. */
    public const string PASSED = 'passed';

    /** The run waited for has ended. */
    public const string ENDED = 'ended';

    /** The run was stopped while it waited. */
    public const string STOPPED = 'stopped';

    /** The answers after which the run goes on. */
    public const array GOES_ON = [self::YES, self::NO, self::NONE, self::PASSED, self::ENDED];
}
