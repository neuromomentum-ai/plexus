<?php

namespace NeuroMomentum\Plexus\Evaluation;

/**
 * The words an evaluation's `status` column holds. They are stored and read by hosts as strings, so they never change.
 */
final class EvaluationStatus
{
    public const string RUNNING = 'running';

    public const string PASSED = 'passed';

    public const string FAILED = 'failed';

    public const string ERROR = 'error';

    /** The statuses of an evaluation its gate judged: the ones that count for a version. */
    public const array JUDGED = [self::PASSED, self::FAILED];
}
