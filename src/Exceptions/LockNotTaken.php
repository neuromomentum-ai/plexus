<?php

namespace NeuroMomentum\Plexus\Exceptions;

use RuntimeException;

/** A lock by name was not had within its seconds; what it guards went on without it. Reported, never answered. */
final class LockNotTaken extends RuntimeException
{
    public function __construct(public readonly string $what, int $seconds)
    {
        $unit = $seconds === 1 ? 'second' : 'seconds';

        parent::__construct("Plexus's lock {$what} was not had within {$seconds} {$unit}; what it guards went on without it.");
    }
}
