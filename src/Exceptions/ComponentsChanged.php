<?php

namespace NeuroMomentum\Plexus\Exceptions;

/** A component a version uses (one its graph names, or a global) is not at the version it was hashed with: what was made is not what would run. */
class ComponentsChanged extends \RuntimeException
{
    public const SENTENCE = 'A component this version uses has changed since it was made: draft it again and evaluate it.';

    public function __construct()
    {
        parent::__construct(self::SENTENCE);
    }
}
