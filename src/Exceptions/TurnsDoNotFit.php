<?php

namespace NeuroMomentum\Plexus\Exceptions;

final class TurnsDoNotFit extends \RuntimeException
{
    /** @param  list<string>  $problems one a turn, each "{case}, turn {k}: {sentence}" */
    public function __construct(public readonly int $version, private readonly array $problems)
    {
        parent::__construct(self::sentence(count($problems), $version).' '.implode('; ', $problems));
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** What the console and the dashboard say before the problems. */
    public static function sentence(int $turns, int $version): string
    {
        $count = $turns === 1 ? '1 turn does not fit' : "{$turns} turns do not fit";

        return "{$count} the input version {$version} names, so nothing is played:";
    }
}
