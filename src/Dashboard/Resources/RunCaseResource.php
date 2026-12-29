<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Support\Collection;
use NeuroMomentum\Plexus\Evaluation\RunAnswers;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Support\Json;

/** What a case takes from a run: its turns, its answer, and what was answered and called in it. */
final class RunCaseResource
{
    /** What an output holds that is no part of an answer: the way the run went, and an example's earlier answers. */
    private const NOT_ANSWERED = ['route', 'earlier'];

    /** What is read of an earlier run: `status` says what a going on undid. */
    private const EARLIER_COLUMNS = ['id', 'status', 'input', 'output'];

    /**
     * @return array{
     *   run: array{id: int, started_at: ?string, version: ?int, status: string},
     *   turns: list<object>,
     *   earlier: list<object>,
     *   answer: ?object,
     *   approvals: object,
     *   subflows: object,
     *   steps: list<array{node_id: string, port: ?string, failure: ?string}>
     * }
     */
    public function of(Run $run): array
    {
        $earlier = self::earlier($run);
        $turns = $earlier->concat([$run]);
        $answered = Json::objectsAt(RunAnswers::of($turns), ['approvals', 'subflows']);

        return [
            'run' => [
                'id' => $run->getKey(),
                'started_at' => EvaluationResource::date($run->started_at),
                'version' => $run->version?->getAttribute('number'),
                'status' => $run->status,
            ],
            'turns' => $turns->map(fn (Run $turn) => self::object($turn, 'input'))->all(),
            'earlier' => $earlier->map(fn (Run $turn) => self::answer($turn))->all(),
            'answer' => $run->status === RunStatus::DONE ? self::answer($run) : null,
            'approvals' => $answered['approvals'],
            'subflows' => $answered['subflows'],
            'steps' => Halt::standing($run)
                ->map(fn (Step $step) => [
                    'node_id' => $step->node_id, 'port' => $step->port, 'failure' => $step->failure,
                ])
                ->all(),
        ];
    }

    /**
     * The done runs of the flow that came before this one in its thread, the oldest first; none without a thread.
     *
     * @return Collection<int, Run>
     */
    private static function earlier(Run $run): Collection
    {
        if ($run->thread_id === null) {
            return new Collection;
        }

        return Run::query()->with(Halt::standingRelations())
            ->where('flow_id', $run->flow_id)->where('thread_id', $run->thread_id)->where('id', '<', $run->getKey())
            ->where('status', RunStatus::DONE)->orderBy('id')->get(self::EARLIER_COLUMNS)->toBase();
    }

    /** A stored column that holds an object, as it is; the empty object where it holds anything else. */
    private static function object(Run $run, string $column): object
    {
        $stored = Json::stored($run, $column);

        return is_object($stored) ? $stored : new \stdClass;
    }

    /** What the run answered, without what is no part of an answer. */
    private static function answer(Run $run): object
    {
        $output = self::object($run, 'output');
        foreach (self::NOT_ANSWERED as $key) {
            unset($output->{$key});
        }

        return $output;
    }
}
