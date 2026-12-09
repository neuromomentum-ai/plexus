<?php

namespace NeuroMomentum\Plexus\Exceptions;

class InvalidCases extends \RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(private readonly array $problems)
    {
        parent::__construct('Invalid cases: '.implode('; ', $problems));
    }

    /** What the console and the dashboard say of a flow whose stored cases no longer validate here, before the problems. */
    public static function unreadable(string $slug): string
    {
        return "The flow {$slug}'s stored cases no longer validate here:";
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }
}
