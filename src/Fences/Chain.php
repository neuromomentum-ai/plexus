<?php

namespace NeuroMomentum\Plexus\Fences;

use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/** The bound on how deep a chain of runs may be, never on how many runs it holds. */
final class Chain
{
    /** The refusal of a start whose run would be deeper than the bound, or null: no origin, or within the bound. */
    public static function refusal(?Origin $origin): ?Refusal
    {
        if ($origin === null) {
            return null;
        }

        $max = PlexusConfig::chainMaxDepth();
        $depth = $origin->next();

        return $depth > $max
            ? new Refusal(RunFailure::CHAIN, "A chain of runs may be {$max} deep here, and this run would be at depth {$depth}. The bound is plexus.chain.max_depth.")
            : null;
    }
}
