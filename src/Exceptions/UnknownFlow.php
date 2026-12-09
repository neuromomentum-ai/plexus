<?php

namespace NeuroMomentum\Plexus\Exceptions;

use RuntimeException;

class UnknownFlow extends RuntimeException
{
    public static function named(string $slug): self
    {
        return new self("There is no flow {$slug}.");
    }
}
