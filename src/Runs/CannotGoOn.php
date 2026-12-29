<?php

namespace NeuroMomentum\Plexus\Runs;

use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Models\Run;

/** A run that cannot go on: the code of why, and the sentence a person is told. */
class CannotGoOn extends \RuntimeException
{
    public const string LIMIT = 'limit';

    public const string KEPT_NONE = 'kept_none';

    public const string KEPT_NONE_STOPPED = 'kept_none_stopped';

    public const string TAKEN = 'taken';

    public const string BROKE_OFF = 'broke_off';

    public const string ENDED = 'ended';

    public const string EVALUATION = 'evaluation';

    public const string QUEUE = 'queue';

    public const string CONVERSATION = 'conversation';

    public const string GONE = 'gone';

    public const string NOT_FAILED = 'not_failed';

    public const string ALREADY = 'already';

    public const string NOT_MIGRATED = 'not_migrated';

    private function __construct(public readonly string $reason, string $sentence)
    {
        parent::__construct($sentence);
    }

    public static function limit(int $steps): self
    {
        return new self(self::LIMIT, "This run reached the limit of {$steps} steps. Raise the limit in Settings and it can go on.");
    }

    public static function keptNone(): self
    {
        return new self(self::KEPT_NONE, 'This run failed before Plexus kept the state of a failed run, so it cannot go on. Run the flow again.');
    }

    public static function keptNoneStopped(): self
    {
        return new self(self::KEPT_NONE_STOPPED, 'This run was stopped before Plexus kept the state of a stopped run, so it cannot go on. Run the flow again.');
    }

    public static function taken(int $caller): self
    {
        return new self(self::TAKEN, "This run was started by run {$caller}, which already took its failure. It cannot go on.");
    }

    public static function brokeOff(): self
    {
        return new self(self::BROKE_OFF, 'This run broke off in the middle of a step and kept no state, so it cannot go on. Run the flow again.');
    }

    public static function ended(string $step): self
    {
        return new self(self::ENDED, "No step failed in this run: the step {$step} ended it. It cannot go on.");
    }

    public static function evaluation(): self
    {
        return new self(self::EVALUATION, 'This run was played by an evaluation, so it cannot go on.');
    }

    public static function queue(): self
    {
        return new self(self::QUEUE, RunNow::NO_QUEUE);
    }

    public static function conversation(): self
    {
        return new self(self::CONVERSATION, 'This run is a turn of a conversation that has later turns, so it cannot go on.');
    }

    public static function gone(): self
    {
        return new self(self::GONE, Run::GONE);
    }

    public static function notFailed(): self
    {
        return new self(self::NOT_FAILED, 'Only a run that failed or was stopped can go on.');
    }

    public static function already(): self
    {
        return new self(self::ALREADY, 'This run has already gone on.');
    }

    public static function notMigrated(): self
    {
        return new self(self::NOT_MIGRATED, 'A run cannot go on until the migrations are run.');
    }
}
