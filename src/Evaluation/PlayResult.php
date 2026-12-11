<?php

namespace NeuroMomentum\Plexus\Evaluation;

/**
 * The words a play's `result` column holds. They are stored and read by hosts as strings, so they never change.
 */
final class PlayResult
{
    public const string PASS = 'pass';

    public const string WARN = 'warn';

    public const string FAIL = 'fail';

    public const string ERROR = 'error';

    /** Every result a play's row can hold, as an export writes it too. */
    public const array ALL = [self::PASS, self::WARN, self::FAIL, self::ERROR];

    /** The results of a play that missed: the only ones an overrule may turn. */
    public const array MISSES = [self::WARN, self::FAIL];
}
