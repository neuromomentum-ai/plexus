<?php

namespace NeuroMomentum\Plexus\Evaluation;

/** What the checks of a case made of one output; $why is empty when it passed, and $fatal says a check failed it outright. */
final class Verdict
{
    public function __construct(public readonly bool $pass, public readonly string $why = '', public readonly bool $fatal = false) {}
}
