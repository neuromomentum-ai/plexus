<?php

namespace NeuroMomentum\Plexus\Evaluation;

/**
 * The words the API sends as a play's `mark`. They are not stored, but a client reads them as strings, so they never change.
 */
final class PlayMark
{
    public const string OVERRULED = 'overruled';

    public const string PASSED = 'passed';

    public const string ERROR = 'error';

    public const string JUDGE = 'judge';

    public const string CHECK = 'check';
}
