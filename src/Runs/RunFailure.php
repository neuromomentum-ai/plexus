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

    /**
     * The failures whose error a caller from outside may read: a sentence of Plexus or of the flow's author. The error
     * of a stopped run names the person who stopped it, and that of any other may be an exception's own message.
     */
    public const array SAID = [self::LIMIT, self::EXPIRED, self::QUEUE, self::ENDED];

    /** The failures of a refused run, whose error is the sentence its caller was refused with. */
    public const array REFUSED = [
        'rate', 'budget', 'resting', 'unpriced', 'overlap',
        self::CHAIN, self::CHAIN_BUDGET, self::EVALUATING, self::INPUT,
    ];

    /** A failure's code in words, for a failed run and for a refused one, as the dashboard says them. */
    public const array WORDS = [
        'provider' => "the model's provider",
        'structure' => 'an answer not in the shape asked for',
        'size' => 'too much to send to the model',
        self::NODE => 'an error in a node',
        self::LIMIT => 'a limit of steps or time',
        self::QUEUE => 'the queue did not take it',
        self::EXPIRED => 'it waited too long on the queue',
        'rate' => 'a limit of runs',
        'budget' => 'its budget was spent',
        'resting' => "the provider's rest",
        'unpriced' => 'a model with no price',
        'overlap' => 'the run before it had not ended',
        self::CHAIN => 'the chain of runs reached its depth',
        self::CHAIN_BUDGET => "the chain's budget was spent",
        self::INPUT => 'its input did not fit',
        self::ENDED => 'a step of the flow ended it',
        self::STOPPED => 'stopped',
    ];

    /** $code in words; a code with none is given as stored, and null or '' as ''. */
    public static function words(?string $code): string
    {
        return self::WORDS[$code ?? ''] ?? $code ?? '';
    }
}
