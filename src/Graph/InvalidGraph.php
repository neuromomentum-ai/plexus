<?php

namespace NeuroMomentum\Plexus\Graph;

class InvalidGraph extends \RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(private readonly array $problems)
    {
        parent::__construct('Invalid graph: '.implode('; ', $problems));
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }
}
