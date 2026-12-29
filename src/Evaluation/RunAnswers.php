<?php

namespace NeuroMomentum\Plexus\Evaluation;

use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\SubflowNode;

/**
 * What was answered and called in some runs, in the shape a case holds: what CaseAnswers would have had to give for
 * them to go as they went.
 */
final class RunAnswers
{
    /** @var array<string, list<array{answer: string, note?: string}>> */
    private array $approvals = [];

    /** @var array<string, list<string>> */
    private array $subflows = [];

    /** @var array<string, true> the nodes with a call that an evaluation plays for real */
    private array $played = [];

    /**
     * @param  iterable<Run>  $turns  the runs of a case's turns, oldest first
     * @return array{
     *   approvals: array<string, list<array{answer: string, note?: string}>>,
     *   subflows: array<string, list<string>>
     * }
     */
    public static function of(iterable $turns): array
    {
        $read = new self;
        foreach ($turns as $turn) {
            $read->walk($turn, called: false);
        }

        return ['approvals' => $read->approvals, 'subflows' => $read->subflows];
    }

    /** One run's standing steps in order; $called for a run that a step called. */
    private function walk(Run $run, bool $called): void
    {
        foreach (Halt::standing($run) as $step) {
            match ($step->type) {
                'approval' => $this->approval($step),
                SubflowNode::TYPE => $this->call($step, $called),
                default => null,
            };
        }
    }

    private function approval(Step $step): void
    {
        $output = self::output($step);
        if (! in_array($output['answer'] ?? null, CaseAnswers::ANSWERS, true)) {
            return;
        }
        $note = $output['note'] ?? null;
        $this->approvals[$step->node_id][] = ['answer' => $output['answer']]
            + (is_string($note) && $note !== '' ? ['note' => $note] : []);
    }

    /** A call's result where a case can say it; else the call is played, so the called run is walked here. */
    private function call(Step $step, bool $called): void
    {
        $node = $step->node_id;
        if (! $called && ! isset($this->played[$node]) && in_array($step->port, CaseAnswers::RESULTS, true)) {
            $this->subflows[$node][] = $step->port;

            return;
        }
        $this->played[$node] = true;

        $id = $step->calledRun(null) ?? $step->calledRun(self::waitOf($step));
        $run = $id !== null ? Run::query()->with(Halt::standingRelations())->find($id) : null;
        if ($run !== null) {
            $this->walk($run, called: true);
        }
    }

    /** The latest wait of the step, read for a call whose output names no run yet. */
    private static function waitOf(Step $step): ?Wait
    {
        if (! Wait::migrated()) {
            return null;
        }

        return Wait::query()->where('run_id', $step->run_id)->where('step', $step->sequence)
            ->orderByDesc('id')->first(['id', 'kind', 'shown']);
    }

    /** What the step put out; nothing where it stored no object. */
    private static function output(Step $step): array
    {
        $output = $step->getAttribute('output');

        return is_array($output) ? $output : [];
    }
}
