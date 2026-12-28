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

    /** A run refused because it would be deeper than the chain's bound. */
    public const string CHAIN = 'chain';

    /** A run refused because its chain had spent its budget. */
    public const string CHAIN_BUDGET = 'chain_budget';

    /** A run refused because it was asked for while an evaluation played a run or a check was called. */
    public const string EVALUATING = 'evaluating';

    /** A run refused because its input does not fit the fields its version's trigger names. */
    public const string INPUT = 'input';

    /** A run a step of the type `fail` ended. */
    public const string ENDED = 'ended';
}
