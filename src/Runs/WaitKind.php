<?php

namespace NeuroMomentum\Plexus\Runs;

/**
 * The words a wait's `kind` column holds: what the run waits for. They are stored and read by hosts as strings, so they
 * never change.
 */
final class WaitKind
{
    /** A person's answer, until a limit. */
    public const string PERSON = 'person';

    /** A time. */
    public const string TIME = 'time';

    /** The end of a run this one called. */
    public const string RUN = 'run';

    /** Every kind a wait's row can hold, in the order the waits' filter names them. */
    public const array ALL = [self::PERSON, self::TIME, self::RUN];
}
