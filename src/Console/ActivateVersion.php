<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Exceptions\CannotActivate;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\Trigger;

class ActivateVersion extends Command
{
    protected $signature = 'plexus:activate {flow} {version : A version number}';

    protected $description = 'Make a version the one a flow runs';

    public function handle(Plexus $plexus, Registry $registry): int
    {
        try {
            $flow = $plexus->flow($this->argument('flow'));
        } catch (UnknownFlow $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $version = $flow->versions()->where('number', (int) $this->argument('version'))->first();
        if ($version === null) {
            $this->error("The flow {$flow->slug} has no version {$this->argument('version')}.");

            return self::FAILURE;
        }

        $comesOn = Mode::comesOn($flow, $version, $registry);
        try {
            $version->activate();
        } catch (CannotActivate $error) {
            $this->reconciled($version);
            $this->error($error->getMessage());

            return self::FAILURE;
        } catch (InvalidGraph $error) {
            $this->reconciled($version);
            // The stored graph does not validate here: a node type, tool or guard it names is not registered.
            foreach ($error->problems() as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }

        $this->reconciled($version);

        // Said, not refused: cases are in no hash, so whether a pass on the old set still counts is the person's call.
        $played = $version->evaluation['cases_hash'] ?? null;
        if ($played !== null && $played !== $flow->fresh()->cases_hash) {
            $this->line('The flow\'s case set has been replaced since the evaluation that passed this version.');
        }

        $this->line("{$flow->slug} version {$version->number} is active.");
        if ($comesOn) {
            $noRuns = Mode::noRuns(Trigger::of($version)->kind);
            if ($noRuns === null) {
                $this->line('Its trigger is on: it starts runs from now on.');
            } else {
                $this->line("Its trigger is on. {$noRuns}");
            }
        }

        // Said after the rest: a pass that rests on a person's word over the judge's flag is not read as the judge's own.
        $overruled = $version->passedBy()?->overruledLine();
        if ($overruled !== null) {
            $this->line($overruled);
        }

        return self::SUCCESS;
    }

    /** What asking the rule did to the version's mark, as the model said it; the command decides nothing of its own. */
    private function reconciled(Version $version): void
    {
        if ($version->reconciled !== null) {
            $this->line($version->reconciled);
        }
    }
}
