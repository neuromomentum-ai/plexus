<?php

namespace NeuroMomentum\Plexus\Runs;

/** The words a kept state's `place` column holds: where its run goes on. They are stored, so they never change. */
final class HaltPlace
{
    /** From the start of the flow. */
    public const string START = 'start';

    /** At a step, which is played. */
    public const string STEP = 'step';

    /** At a step that takes its answer. */
    public const string ANSWER = 'answer';

    /** Back to wait. */
    public const string WAIT = 'wait';

    /** Nowhere: the ending kept no state. */
    public const string NONE = 'none';

    /** The places at a step. */
    public const array AT_A_STEP = [self::STEP, self::ANSWER];
}
