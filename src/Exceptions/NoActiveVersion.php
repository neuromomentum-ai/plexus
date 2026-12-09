<?php

namespace NeuroMomentum\Plexus\Exceptions;

use RuntimeException;

class NoActiveVersion extends RuntimeException
{
    public static function of(string $slug): self
    {
        return new self("The flow {$slug} has no active version.");
    }
}
