<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Support\Collection;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\ApprovalNode;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\WaitAnswer;

/**
 * A wait as the dashboard shows it. Read, never written; what the run held when it stopped (`context`) is never read
 * nor shown, and what is asked and how many rounds are read from the run's version, whose graph is not trusted.
 */
final class WaitResource
{
    /** How many minutes after it should have gone on a waiting run reads as late. */
    public const LATE_MINUTES = 5;

    /** The columns a wait is read by: every one but `context`. */
    public const COLUMNS = ['id', 'run_id', 'flow_id', 'node_id', 'step', 'kind', 'round', 'shown', 'due_at', 'answer', 'note', 'answered_by', 'answered_at', 'resumed_at'];

    public static function late(int $minutes): string
    {
        return "The run should have gone on {$minutes} minutes ago. Check that php artisan plexus:schedule runs every minute and that a queue worker plays the queue.";
    }

    /** late() for a run minutesLate() counts as late, by the server's clock; null otherwise. */
    public static function lateness(Run $run, ?Wait $latest): ?string
    {
        $minutes = self::minutesLate($run, $latest);

        return $minutes === null ? null : self::late($minutes);
    }

    /**
     * The whole minutes since a run still `waiting` should have gone on: its latest wait open past its `due_at`, or
     * answered to go on and not taken on since its `answered_at`; null under LATE_MINUTES. Reads the rows alone.
     */
    public static function minutesLate(Run $run, ?Wait $latest): ?int
    {
        if ($run->status !== RunStatus::WAITING || $latest === null) {
            return null;
        }

        $since = match (true) {
            $latest->answer === null => $latest->due_at,
            in_array($latest->answer, WaitAnswer::GOES_ON, true) && $latest->resumed_at === null => $latest->answered_at,
            default => null,
        };
        if ($since === null) {
            return null;
        }

        $minutes = intdiv(now()->getTimestamp() - $since->getTimestamp(), 60);

        return $minutes >= self::LATE_MINUTES ? $minutes : null;
    }

    /** The rounds a wait's node allows when it is an approval in this graph; null for any other node. */
    public static function rounds(Wait $wait, mixed $graph): ?int
    {
        $node = Wait::node($graph, $wait->node_id);

        return ($node['type'] ?? null) === 'approval' ? ApprovalNode::rounds(is_array($node['config'] ?? null) ? $node['config'] : []) : null;
    }

    /**
     * `step` is the sequence of the wait's step and `waiting_since` that step's start, null when the steps hold none.
     *
     * @param  Collection<int, Step>  $steps  the run's steps, read once by the caller
     * @return array{id: int, node_id: string, kind: string, round: int, rounds: ?int, question: ?string, shown: ?string, due_at: ?string, answer: ?string, note: ?string, answered_by: ?string, answered_at: ?string, resumed_at: ?string, step: int, waiting_since: ?string}
     */
    public function row(Wait $wait, mixed $graph, Collection $steps): array
    {
        $step = $steps->first(fn (Step $step) => (int) $step->sequence === $wait->step);

        return [
            'id' => $wait->getKey(),
            'node_id' => $wait->node_id,
            'kind' => $wait->kind,
            'round' => $wait->round,
            'rounds' => self::rounds($wait, $graph),
            'question' => $wait->asked($graph),
            'shown' => $wait->shown,
            'due_at' => EvaluationResource::date($wait->due_at),
            'answer' => $wait->answer,
            'note' => $wait->note,
            'answered_by' => $wait->answered_by,
            'answered_at' => EvaluationResource::date($wait->answered_at),
            'resumed_at' => EvaluationResource::date($wait->resumed_at),
            'step' => $wait->step,
            'waiting_since' => EvaluationResource::date($step?->started_at),
        ];
    }

    /**
     * The row of the list of what waits, with `shown` cut. It needs the wait's flow, its run's version and its run's
     * steps loaded.
     *
     * @return array<string, mixed>
     */
    public function listed(Wait $wait): array
    {
        $row = $this->row($wait, $wait->run?->version?->graph, $wait->run?->steps ?? new Collection);
        $shown = $row['shown'];
        $row['shown'] = is_string($shown) && mb_strlen($shown) > RunResource::CUT ? mb_substr($shown, 0, RunResource::CUT).'…' : $shown;

        return $row + [
            'run_id' => (int) $wait->run_id,
            'flow' => $wait->flow === null ? null : ['slug' => $wait->flow->slug, 'name' => $wait->flow->name],
        ];
    }
}
