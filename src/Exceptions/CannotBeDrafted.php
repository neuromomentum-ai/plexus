<?php

namespace NeuroMomentum\Plexus\Exceptions;

/** A version this application can run, as it is stored, cannot be drafted again: the rules of a draft refuse what it holds. */
class CannotBeDrafted extends \RuntimeException
{
    /** @param  list<string>  $problems  what the draft refuses, one sentence each */
    public function __construct(int $number, private readonly array $problems)
    {
        parent::__construct("No draft can be made of version {$number} as it is stored: ".implode(' ', $problems));
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }
}
