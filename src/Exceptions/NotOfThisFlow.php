<?php

namespace NeuroMomentum\Plexus\Exceptions;

use InvalidArgumentException;

/** A version or thread given to Plexus::run() that belongs to another flow. */
class NotOfThisFlow extends InvalidArgumentException
{
    public static function given(string $kind, string $owner, string $flow): self
    {
        return new self("The {$kind} belongs to the flow {$owner}, not to {$flow}.");
    }
}
