<?php

namespace NeuroMomentum\Plexus\Exceptions;

/**
 * A host's check or validator failed while a case was read: it threw, or, in a play, answered neither a string,
 * null nor a Fatal. The check is named; the previous exception is the host's own, or an UnexpectedValueException.
 * A wrong answer to a set's example is a fault of the set, not a throw.
 */
class CheckThrew extends \RuntimeException
{
    public function __construct(public readonly string $check, \Throwable $previous)
    {
        parent::__construct("The check {$check} could not be asked: it failed on the application's side.", 0, $previous);
    }
}
