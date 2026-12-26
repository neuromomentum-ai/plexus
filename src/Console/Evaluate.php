<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Evaluation\Estimate;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\NotReplayable;
use NeuroMomentum\Plexus\Exceptions\TurnsDoNotFit;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;

class Evaluate extends Command
{
    use PrintsGate;
    use PrintsUnreadableCases;

    protected $signature = 'plexus:eval {flow} {version? : A version number; the latest by default} {--runs= : How many times each case is played; the case set\'s own number by default} {--limit= : The most the evaluation may cost, in USD, such as 2.50: it ends in an error once it has cost that} {--yes : Play without asking} {--replay= : The id of an evaluation of the flow that ended in an error, to play only what it lacks}';

    protected $description = 'Play a flow\'s cases against a version, and judge the result by its gate';

    public function handle(Plexus $plexus, Evaluator $evaluator, Registry $registry): int
    {
        try {
            $flow = $plexus->flow($this->argument('flow'));
        } catch (UnknownFlow $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $limit = null;
        if ($this->option('limit') !== null) {
            $limit = Estimate::limit($this->option('limit'));
            if ($limit === null) {
                $this->error('--limit must be a number of USD with a point, more than 0, such as 2.50.');

                return self::FAILURE;
            }
        }

        if ($this->option('replay') !== null) {
            return $this->replay($flow, $evaluator, $registry, $limit);
        }

        $number = $this->argument('version');
        $version = $number !== null
            ? $flow->versions()->where('number', (int) $number)->first()
            : $flow->versions()->orderByDesc('number')->first();
        if ($version === null) {
            $this->error($number !== null ? "The flow {$flow->slug} has no version {$number}." : "The flow {$flow->slug} has no version.");

            return self::FAILURE;
        }

        try {
            $changed = $version->componentsChanged();
        } catch (InvalidGraph $error) {
            // A node type, tool or guard the stored graph names is not registered here.
            foreach ($error->problems() as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }
        if ($changed) {
            $this->error(ComponentsChanged::SENTENCE);

            return self::FAILURE;
        }

        try {
            $set = $flow->caseSet($registry);
        } catch (InvalidCases $error) {
            return $this->unreadableCases($flow->slug, $error);
        }
        if ($set === null) {
            $this->error("The flow {$flow->slug} has no cases to play; store some with plexus:cases.");

            return self::FAILURE;
        }
        $misfits = InputFields::turnsMisfit($version, $set);
        if ($misfits !== []) {
            $this->error(TurnsDoNotFit::sentence(count($misfits), $version->number));
            foreach ($misfits as $misfit) {
                $this->line($misfit);
            }

            return self::FAILURE;
        }

        $runs = $set->runs();
        if ($this->option('runs') !== null) {
            $given = (string) $this->option('runs');
            if (! ctype_digit($given) || (int) $given < 1) {
                $this->error('--runs must be a whole number of 1 or more.');

                return self::FAILURE;
            }
            $runs = (int) $given;
        }

        $cases = count($set->cases());
        $this->line("{$cases} cases × {$runs} runs");
        $this->line('Estimated cost: '.Estimate::line(Estimate::of($flow, $cases * $runs)));
        foreach (Estimate::unpriced($version, $set, $registry) as $missing) {
            $this->line("Not in the estimate: no price for {$missing}.");
        }
        if ($limit !== null) {
            $this->line("Spending limit: {$limit} USD");
        }
        if ($runs < $set->runs()) {
            $this->line("An evaluation of fewer runs than the set's {$set->runs()} cannot pass the version.");
        }

        if (! $this->option('yes') && ! $this->confirm('Play it?')) {
            return self::SUCCESS;
        }

        return $this->played($version, fn () => $limit === null
            ? $evaluator->play($version, $runs, $this->progress())
            : $this->playLimited($evaluator, $evaluator->open($version, $runs, $limit)));
    }

    /** Plays again what an evaluation of this flow that ended in an error lacks, asking first as a new one does. */
    private function replay(Flow $flow, Evaluator $evaluator, Registry $registry, ?string $limit): int
    {
        // A replay plays the evaluation's own version and runs: another of either would make a mixed record.
        if ($this->argument('version') !== null || $this->option('runs') !== null) {
            $this->error('--replay takes no version and no --runs: it plays what the evaluation lacks.');

            return self::FAILURE;
        }

        $id = (string) $this->option('replay');
        $evaluation = ctype_digit($id) ? Evaluation::find((int) $id) : null;
        // Compared as numbers: a driver may return a foreign key as a string.
        if ($evaluation === null || (int) $evaluation->flow_id !== (int) $flow->getKey()) {
            $this->error("Evaluation {$id} is not of the flow {$flow->slug}.");

            return self::FAILURE;
        }

        try {
            [$version, , $set] = $evaluator->replayable($evaluation, true);
        } catch (InvalidGraph $error) {
            foreach ($error->problems() as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        } catch (InvalidCases $error) {
            // Told with its problems, in its own words.
            return $this->unreadableCases($flow->slug, $error);
        } catch (CheckThrew $threw) {
            // As a new evaluation's start lets it out: the host's exception, not a refusal of the evaluator's.
            throw $threw->getPrevious();
        } catch (NotReplayable|ComponentsChanged $error) {
            // The evaluator's own sentence; anything else is the host's or the database's, and comes out as it is.
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $missing = $evaluator->missing($evaluation, $set);
        $this->line("{$missing} results to replay");
        $this->line('Estimated cost: '.Estimate::line(Estimate::of($flow, $missing)));
        foreach (Estimate::unpriced($version, $set, $registry) as $unpriced) {
            $this->line("Not in the estimate: no price for {$unpriced}.");
        }
        if ($limit !== null) {
            $this->line("Spending limit: {$limit} USD");
        }

        if (! $this->option('yes') && ! $this->confirm('Play it?')) {
            return self::SUCCESS;
        }

        return $this->played($version, fn () => $limit === null
            ? $evaluator->replay($evaluation, $this->progress())
            : $this->playLimited($evaluator, $evaluator->reopen($evaluation, $limit)));
    }

    /**
     * Reports the evaluation that $plays answers, and answers the exit code. Components that changed while the command
     * asked its question are told in one sentence.
     *
     * @param  \Closure(): Evaluation  $plays
     */
    private function played(Version $version, \Closure $plays): int
    {
        try {
            $evaluation = $plays();
        } catch (ComponentsChanged $changed) {
            $this->error($changed->getMessage());

            return self::FAILURE;
        }

        $this->report($evaluation, $version);

        return $evaluation->status === EvaluationStatus::PASSED ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Plays an open evaluation a result at a time, so that it is closed once it has cost its limit. Every play is for
     * the turn open() or reopen() gave it: should the evaluation be stopped and replayed from the browser meanwhile,
     * the new turn has a player of its own, and this one ends rather than play beside it.
     */
    private function playLimited(Evaluator $evaluator, Evaluation $evaluation): Evaluation
    {
        $progress = $this->progress();
        $turn = $evaluation->turn;
        while (($result = $evaluator->playOne($evaluation, $turn)) !== null) {
            $progress($result);
        }

        return $evaluation->refresh();
    }

    /** One line a result, as soon as it is stored. */
    private function progress(): \Closure
    {
        return function (EvaluationResult $result) {
            $line = "{$result->case_id} run {$result->run_index}: {$result->result}";
            $this->line($result->why === null ? $line : "{$line}: {$result->why}");
        };
    }

    /**
     * What the evaluation became. One still running at the end of this command's play is one closed and reopened
     * meanwhile as a later turn (a stop or an abandoned close, then a replay): that turn's player plays what is left,
     * and this command plays no more.
     */
    private function statusLine(Evaluation $evaluation): void
    {
        $this->line("The evaluation {$evaluation->status}.");
        if ($evaluation->status === EvaluationStatus::RUNNING) {
            $this->line('It was reopened elsewhere while this command played: this command played no more of it.');
        }
    }

    private function report(Evaluation $evaluation, $version): void
    {
        $gate = $evaluation->gate;
        $this->newLine();

        // An evaluation closed before its end, such as one that reached its limit, was never judged: it has no gate.
        if ($gate === null) {
            $this->line('cost: '.number_format((float) $evaluation->cost_usd, 4, '.', '').' USD'.($evaluation->cost_partial ? ' (partial: some calls have no price)' : ''));
            $this->statusLine($evaluation);
            if ($evaluation->ended_because !== null) {
                $this->line($evaluation->ended_because);
            }

            return;
        }

        $this->gateTable($gate);

        $compared = $evaluation->compared;
        if ($compared === null) {
            $this->line('Nothing to compare with: the flow has no evaluated active version.');
        } else {
            foreach ($compared['worse'] as $moved) {
                $this->line("worse: {$moved['id']} {$moved['before']} -> {$moved['after']}");
            }
            foreach ($compared['better'] as $moved) {
                $this->line("better: {$moved['id']} {$moved['before']} -> {$moved['after']}");
            }
            if ($compared['worse'] === [] && $compared['better'] === []) {
                $this->line("No case moved since evaluation {$compared['with']}.");
            }
            if (($compared['cases_hash'] ?? $evaluation->cases_hash) !== $evaluation->cases_hash) {
                $this->line('The evaluation compared with played another case set.');
            }
        }

        $this->line('cost: '.number_format((float) $evaluation->cost_usd, 4, '.', '').' USD'.($evaluation->cost_partial ? ' (partial: some calls have no price)' : ''));
        $this->statusLine($evaluation);

        if ($evaluation->settled !== null) {
            $this->line($evaluation->settled);
        }
        if ($evaluation->status === EvaluationStatus::PASSED) {
            return;
        }

        if ($gate['errors'] > 0) {
            $this->line("{$gate['errors']} results errored, and an error fails the evaluation.");
        }
        if ($gate['failed'] > 0) {
            $this->line("{$gate['failed']} results failed, and a failure fails the evaluation.");
        }
        foreach ($gate['groups'] as $name => $group) {
            if (! $group['ok']) {
                $this->line("{$name} is below its threshold: {$group['passed']} of {$group['total']} passed, it needs ".self::percent($group['threshold']).'.');
            }
        }
    }
}
