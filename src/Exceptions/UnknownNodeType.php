<?php

namespace NeuroMomentum\Plexus\Exceptions;

class UnknownNodeType extends \RuntimeException
{
    public static function named(string $type): self
    {
        return new self("Unknown node type \"{$type}\".");
    }
}
