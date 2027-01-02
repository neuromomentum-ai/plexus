<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Reporting;

/** The runs this process is playing now, the innermost last, and the checks being called. In memory only. */
final class Playing
{
    /** @var list<Run> */
    private array $runs = [];

    /** How many checking() are running, one inside another. */
    private int $checks = 0;

    /** @var list<\Closure(): mixed> what afterPlay() was given and has not been done, in the order given */
    private array $putOff = [];

    /** How many withEnding() are running, one inside another. */
    private int $endings = 0;

    /** Whether the list of what was put off is being done. */
    private bool $settling = false;

    /** Notes $run for as long as $work takes and takes the note away however $work ends. Answers what $work answers. */
    public function during(Run $run, \Closure $work): mixed
    {
        $this->runs[] = $run;
        try {
            return $work();
        } finally {
            array_pop($this->runs);
            $this->settle();
        }
    }

    /** Runs $work, a play and the telling of its ending, and then does what the play put off, however $work ends. */
    public function withEnding(\Closure $work): void
    {
        $this->endings++;
        try {
            $work();
        } finally {
            $this->endings--;
            $this->settle();
        }
    }

    /**
     * Does $work at once where no run is being played, else once the outermost play of this process, or withEnding()
     * around it, has ended, however it ended. At once too, with all that waits, where $ended, the run whose ending
     * $work is about, is still noted as played: its job's timeout kills the process. A throw is reported only.
     *
     * @param  \Closure(): mixed  $work
     */
    public function afterPlay(\Closure $work, ?Run $ended = null): void
    {
        $this->putOff[] = $work;
        // A run that ended again inside a listener of its own event is still noted too: at once does no harm there.
        $this->settle($ended !== null && $this->plays($ended));
    }

    /** Runs $work, the call of an evaluation's check; evaluating() is true meanwhile. Answers what $work answers. */
    public function checking(\Closure $work): mixed
    {
        $this->checks++;
        try {
            return $work();
        } finally {
            $this->checks--;
        }
    }

    /** The innermost run being played, or null when none is. */
    public function run(): ?Run
    {
        return $this->runs === [] ? null : $this->runs[array_key_last($this->runs)];
    }

    /** The innermost run being played as an origin, or null when none is. */
    public function origin(): ?Origin
    {
        $run = $this->run();

        return $run === null ? null : Origin::of($run);
    }

    /** Whether any run being played is an evaluation's, or a check is being called. */
    public function evaluating(): bool
    {
        if ($this->checks > 0) {
            return true;
        }
        foreach ($this->runs as $run) {
            if ($run->getAttribute('triggered_by') === StartedBy::EVALUATION) {
                return true;
            }
        }

        return false;
    }

    private function plays(Run $run): bool
    {
        foreach ($this->runs as $played) {
            if ($played->is($run)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does what was put off, unless it is being done already: a mail notes its run by during() too. While a run is
     * being played, or its ending told, it does so only with $amid.
     */
    private function settle(bool $amid = false): void
    {
        if ($this->settling || (! $amid && ($this->runs !== [] || $this->endings > 0))) {
            return;
        }

        $this->settling = true;
        while (($work = array_shift($this->putOff)) !== null) {
            try {
                $work();
            } catch (\Throwable $failure) {
                Reporting::quietly($failure);
            }
        }
        $this->settling = false;
    }
}
