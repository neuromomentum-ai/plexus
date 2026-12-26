<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Versions\Pins;

/** Plays a called flow's version inside the play of the run that calls it. */
final class Call
{
    /** Where Listener::migrated() is false: there is no origin to keep and no bound to meet. */
    public const NOT_MIGRATED = 'A flow cannot be called until the migrations are run.';

    /**
     * The called run as it stands when the call returns: done, failed, waiting or refused, stored in each case.
     * $from is the calling flow's slug. With $answers (an evaluation's play) the run is an evaluation's and the
     * called flow's fences are not asked.
     *
     * @throws \RuntimeException NOT_MIGRATED, and where no run is being played
     */
    public function play(Flow $flow, Version $version, #[\SensitiveParameter] array $input, string $from, ?float $deadline, ?CaseAnswers $answers = null): Run
    {
        if (! Listener::migrated()) {
            throw new \RuntimeException(self::NOT_MIGRATED);
        }
        $origin = app(Playing::class)->origin() ?? throw new \RuntimeException('A flow is called from a run, and no run is being played.');
        $caller = Pins::PREFIX.$from;
        $refused = fn (Refusal $refusal) => $this->refused($flow, $version, $input, $caller, $origin, $answers !== null, $refusal);

        try {
            InputFields::check($version, $input);
        } catch (InputDoesNotFit $misfit) {
            return $refused(new Refusal(RunFailure::INPUT, $misfit->sentences()));
        }

        $this->noteSpent($origin->run);

        // Reckoned before the lock is asked: the wait for it counts against the time.
        $due = min($deadline ?? INF, microtime(true) + QueuedRuns::seconds($flow));
        $attributes = ['caller' => $caller] + $origin->columns();
        $interpreter = app(Interpreter::class);

        if ($answers !== null) {
            $refusal = Chain::refusal($origin);

            return $refusal === null
                ? $interpreter->run($version, $input, null, StartedBy::EVALUATION, $due, $attributes, answers: $answers)
                : $refused($refusal);
        }

        // Stored first and played after, so that a flow with a limit is never locked across a model call.
        $admitted = Chain::refusal($origin) ?? app(Fences::class)->admit(
            $flow, $version, null, $caller, null,
            fn () => $interpreter->begin($version, $input, null, StartedBy::SUBFLOW, $attributes),
        );
        if ($admitted instanceof Refusal) {
            return $refused($admitted);
        }

        $run = $interpreter->proceed($admitted, $version, $input, null, $due, $flow->setting('budget') !== null);

        app(Ending::class)->played($flow, $run);

        return $run;
    }

    /**
     * Writes on the calling run what its steps cost so far, for the chain's budget to count; its ending writes the whole.
     * A row may hold more than its steps do, where a step that waited went on with a model of no price: it keeps it.
     */
    private function noteSpent(int $run): void
    {
        // sum() answers 0 where no step has a cost.
        $spent = Step::query()->useWritePdo()->where('run_id', $run)->aggregate('sum', ['cost_usd']);
        if ($spent !== null) {
            Run::query()->whereKey($run)->where('status', RunStatus::RUNNING)
                ->where(fn ($query) => $query->whereNull('cost_usd')->orWhere('cost_usd', '<', $spent))
                ->update(['cost_usd' => $spent]);
        }
    }

    /** The refused run, stored; in an evaluation nothing is raised for it. */
    private function refused(Flow $flow, Version $version, #[\SensitiveParameter] array $input, string $caller, Origin $origin, bool $evaluating, Refusal $refusal): Run
    {
        return $evaluating
            ? Run::create(Run::refusedNow($flow, $version, StartedBy::EVALUATION, $caller, null, $input, $refusal, $origin))
            : app(QueuedRuns::class)->refuse($flow, $version, $input, StartedBy::SUBFLOW, $caller, null, null, $refusal, $origin, reporting: true);
    }
}
