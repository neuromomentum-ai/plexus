<?php

namespace NeuroMomentum\Plexus\Exceptions;

use RuntimeException;

class ImmutableVersion extends RuntimeException
{
    /** @param  list<string>  $fields */
    public static function changing(array $fields): self
    {
        return new self('A stored version cannot change: '.implode(', ', $fields).'. Make a new version instead.');
    }
}
