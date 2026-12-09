<?php

namespace NeuroMomentum\Plexus\Exceptions;

class InvalidSettings extends \RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(private readonly array $problems)
    {
        parent::__construct('Invalid settings: '.implode('; ', $problems));
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }
}
