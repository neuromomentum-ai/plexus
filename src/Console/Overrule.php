<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\OverruleRefused;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Registry;

class Overrule extends Command
{
    use PrintsGate;
    use PrintsUnreadableCases;

    protected $signature = 'plexus:overrule {evaluation : An evaluation\'s id} {case : A case id} {run : The run number of the result} {--by= : Who overrules, or who withdraws} {--note= : Why} {--withdraw : Withdraw the result\'s overrule instead}';

    protected $description = 'Overrule a result the judge alone flagged, so it counts as a pass';

    public function handle(Registry $registry, Overruling $overruling): int
    {
        $withdraw = (bool) $this->option('withdraw');
        $by = trim((string) $this->option('by'));
        $note = trim((string) $this->option('note'));
        // A withdrawal keeps who made it in the play's history; it asks no note.
        if ($withdraw && $by === '') {
            $this->error('A withdrawal needs --by (who withdraws).');

            return self::FAILURE;
        }
        if (! $withdraw && ($by === '' || $note === '')) {
            $this->error('An overrule needs both --by (who) and --note (why).');

            return self::FAILURE;
        }

        // Checked here, not left to the database: PostgreSQL refuses to compare an integer key with "abc".
        foreach (['evaluation', 'run'] as $argument) {
            if (! ctype_digit((string) $this->argument($argument))) {
                $this->error('The '.$argument.' must be a whole number.');

                return self::FAILURE;
            }
        }

        $evaluation = Evaluation::find((int) $this->argument('evaluation'));
        if ($evaluation === null) {
            $this->error("There is no evaluation {$this->argument('evaluation')}.");

            return self::FAILURE;
        }

        // A collation that ignores case or trailing blanks (MySQL's, MariaDB's) would find answering-1 by ANSWERING-1:
        // the database narrows, and the case id as stored decides, on every driver.
        $case = (string) $this->argument('case');
        $result = $evaluation->results()->where('case_id', $case)->where('run_index', (int) $this->argument('run'))->get()
            ->first(fn ($result) => $result->case_id === $case);
        if ($result === null) {
            $this->error("The evaluation has no result for {$this->argument('case')} run {$this->argument('run')}.");

            return self::FAILURE;
        }

        $refusal = $withdraw ? $overruling->whyNotWithdrawn($evaluation, $result) : $overruling->whyNot($evaluation, $result);
        if ($refusal !== null) {
            return $this->refuse($refusal, $evaluation, $registry);
        }

        try {
            $outcome = $withdraw ? $overruling->withdraw($evaluation, $result, $by) : $overruling->overrule($evaluation, $result, $by, $note);
        } catch (OverruleRefused $refused) {
            // Something changed in between: the rules, asked again under the rows' locks, refused it. Any other error
            // is not a rule's sentence, and is let out.
            return $this->refuse($refused->getMessage(), $evaluation, $registry);
        }

        $this->line('Gate before:');
        $this->gateTable($outcome['before']);
        $this->line('Gate after:');
        $this->gateTable($outcome['after']);

        // What the write came to is the engine's sentence, as the dashboard says it; the command says it only of a change
        // of the evaluation's status, as it always has.
        if ($outcome['changed']) {
            $this->line($outcome['said']);
        }

        return self::SUCCESS;
    }

    /** The refusal as a sentence; for cases that no longer validate here, with each of their problems after it. */
    private function refuse(string $refusal, Evaluation $evaluation, Registry $registry): int
    {
        $flow = $evaluation->flow()->first();
        if ($flow !== null && $refusal === InvalidCases::unreadable($flow->slug)) {
            $problems = $flow->caseSetOrProblems($registry)[1];
            if ($problems !== null) {
                return $this->unreadableCases($flow->slug, new InvalidCases($problems));
            }
        }

        $this->error($refusal);

        return self::FAILURE;
    }
}
