<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\StartedBy;

/** The runs this process is playing now, the innermost last. In memory only. */
final class Playing
{
    /** @var list<Run> */
    private array $runs = [];

    /** Notes $run for as long as $work takes and takes the note away however $work ends. Answers what $work answers. */
    public function during(Run $run, \Closure $work): mixed
    {
        $this->runs[] = $run;
        try {
            return $work();
        } finally {
            array_pop($this->runs);
        }
    }

    /** The innermost run being played as an origin, or null when none is. */
    public function origin(): ?Origin
    {
        return $this->runs === [] ? null : Origin::of($this->runs[array_key_last($this->runs)]);
    }

    /** Whether any run being played is an evaluation's (triggered_by is StartedBy::EVALUATION). */
    public function evaluating(): bool
    {
        foreach ($this->runs as $run) {
            if ($run->getAttribute('triggered_by') === StartedBy::EVALUATION) {
                return true;
            }
        }

        return false;
    }
}
