<?php

namespace NeuroMomentum\Plexus\Exceptions;

/**
 * A host's check, or its validator, failed while a case was read: it threw, or, in an evaluation's play, it answered
 * neither a string, null nor a Fatal. The check is named; for a throw the host's own exception is the previous one, to
 * be reported, and for a wrong answer the previous one is an UnexpectedValueException. A page names the check; an
 * evaluation and `plexus:cases` let a thrown exception out as it is, and a play's wrong answer comes out as this one.
 * A wrong answer to a set's example is no throw: it is a fault of the set, which names the check. A write asked from
 * a flow's stored set tells this as a set that does not read.
 */
class CheckThrew extends \RuntimeException
{
    public function __construct(public readonly string $check, \Throwable $previous)
    {
        parent::__construct("The check {$check} could not be asked: it failed on the application's side.", 0, $previous);
    }
}
