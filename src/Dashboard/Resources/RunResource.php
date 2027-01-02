<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\AgentNode;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\SubflowNode;
use NeuroMomentum\Plexus\Queued\Config;
use NeuroMomentum\Plexus\Runs\LoopItems;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\Tries;
use NeuroMomentum\Plexus\Skills\Loads;

/**
 * A run as the dashboard shows it. Read, never written; and what is stored is data, not a shape to trust: a run's
 * input or output may be null, empty or lack what the page looks for, and then there is nothing to show, not an error.
 *
 * @phpstan-import-type Item from LoopItems
 */
final class RunResource
{
    /** The characters of a text a list shows before it is cut. */
    public const CUT = 200;

    /** The relations of a run that detail() needs loaded. */
    public const array DETAIL_RELATIONS = ['flow', 'version', 'steps'];

    public function __construct(private readonly WaitResource $waits, private readonly GoOnResource $goingOn) {}

    /**
     * The list's row. It needs the run's flow and version loaded, and of the run only the columns it shows and its
     * input and output; it never reads a step. Whether a step called a model comes as `called_model` from the list's
     * own query, or from the steps when they are loaded. `$latest` is the run's latest wait, read by the caller.
     *
     * @param  array<int, array<string, mixed>>  $called  as WaitResource::runs() answers them of that wait
     * @param  ?array{go_on: ?array<string, mixed>, went_on: bool}  $sentOn  as GoOnResource::of() says of the run
     * @return array<string, mixed>
     */
    public function summary(Run $run, ?Wait $latest = null, array $called = [], ?array $sentOn = null): array
    {
        $input = $run->input;
        $output = $run->output;

        return [
            'id' => $run->getKey(),
            'status' => $run->status,
            'failure' => $run->failure,
            'flow' => ['slug' => $run->flow->slug, 'name' => $run->flow->name],
            'version' => ['id' => $run->version->getKey(), 'number' => $run->version->number, 'hash' => $run->version->hash],
            'triggered_by' => $run->triggered_by,
            'started_at' => EvaluationResource::date($run->started_at),
            'duration_ms' => $run->duration_ms,
            'cost_usd' => $run->cost_usd,
            'asked' => self::words($input),
            'answered' => self::words($output),
            'ended_at' => self::endedAt($output),
            // A run whose cost is null called no model, or called one with no price: this tells the two apart.
            'called_model' => $run->relationLoaded('steps')
                ? $run->steps->contains(fn (Step $step) => $step->model !== null)
                : (bool) $run->getAttribute('called_model'),
            'expired' => self::readsExpired($run),
            'failed_steps' => $run->failedSteps(),
            // What a waiting run waits for, under the word of the list; the version's graph says the rounds.
            'wait' => $run->status === RunStatus::WAITING && $latest !== null ? [
                'kind' => $latest->kind,
                'round' => $latest->round,
                'rounds' => WaitResource::rounds($latest, $run->version->graph),
                'due_at' => EvaluationResource::date($latest->due_at),
                'late_minutes' => WaitResource::minutesLate($run, $latest),
                'run' => $called[$latest->awaited() ?? 0] ?? null,
            ] : null,
            'go_on' => $sentOn['go_on'] ?? null,
            'went_on' => $sentOn['went_on'] ?? false,
        ];
    }

    /**
     * Whether a run reads as expired: one already closed as expired, or one still `queued` that has waited the minutes
     * or more, by the rule of `Run::waitedTooLong()`. Said, never done: the row is left as it is. It
     * reads only the status, the failure and the two times of `Run::clockFrom()`, which the list already holds.
     */
    public static function readsExpired(Run $run): bool
    {
        if ($run->status === RunStatus::FAILED) {
            return $run->failure === RunFailure::EXPIRED;
        }

        return $run->waitedTooLong();
    }

    /**
     * What a write on a run answers: the run read again, as its page reads it, and the reader's `can`.
     *
     * @return array{run: array, can: array{approve: bool, goOn: bool, case: bool}}
     */
    public function answered(Run $run, Request $request): array
    {
        $read = Run::query()->useWritePdo()->with(self::DETAIL_RELATIONS)->findOrFail($run->getKey());

        return ['run' => $this->detail($read, $request), 'can' => $this->can($request)];
    }

    /**
     * The reader's `can` of a run's page; `goOn` says whether the host has the table a run goes on from.
     *
     * @return array{approve: bool, goOn: bool, case: bool}
     */
    public function can(Request $request): array
    {
        return [
            'approve' => Abilities::allows($request, 'approvePlexus'),
            'goOn' => Halt::migrated(),
            'case' => Abilities::allows($request, 'casePlexus'),
        ];
    }

    /**
     * The summary and what the page of one run shows. Its steps are one query, their tools' calls one, its waits one, the runs these
     * called or wait for at most two, the evaluation link at most two, and then its kept states, with a failed or queued
     * run's verdict and a stopped run's wait and called run; an unmigrated database is asked for neither waits nor states.
     *
     * @return array<string, mixed>
     */
    public function detail(Run $run, Request $request): array
    {
        /** @var EloquentCollection<int, Wait> $waits */
        $waits = Wait::migrated() ? $run->waits()->get(WaitResource::COLUMNS) : new EloquentCollection;
        $latest = $waits->last();
        $awaiting = Wait::migrated() ? Wait::waitingFor($run) : null;
        $calls = self::calls($run, $waits);
        $called = $this->waits->runs($waits, array_values($calls));
        $output = $run->output;
        $graph = $run->version->graph;
        $allowed = self::turnsAllowed($graph);
        $sentOn = $this->goingOn->of($request, new Collection([$run]), page: true)[$run->getKey()];
        $halts = $sentOn['halts'];
        /** @var EloquentCollection<int, Step> $steps */
        $steps = $run->steps;
        $tools = StepTools::of($run, $steps);
        $again = self::triedAgain($steps, $graph, $halts->pluck('after_step')->all());
        [$items, $loops] = LoopItems::read($steps, $halts, $graph);
        $abandoned = self::abandoned($run);
        // Being played: running, and not for longer than a run is let run. An abandoned run says no time at work.
        $played = $run->status === RunStatus::RUNNING && ! $abandoned;

        // The page's offer says more than the list's.
        $goOn = ['go_on' => $this->goingOn->detail($run, $sentOn, $items, $loops)];

        return array_replace($this->summary($run, $latest, $called, $sentOn), $goOn) + [
            'finished_at' => EvaluationResource::date($run->finished_at),
            'input' => $run->input,
            'output' => $output,
            'error' => $run->errorSaid(),
            // The engine's rule: only true is the flow's own words; a key of any other value is not; none is not known.
            'fixed' => is_array($output) && array_key_exists('fixed', $output) ? $output['fixed'] === true : null,
            'caller' => $run->caller,
            'tag' => $run->tag,
            'thread_id' => $run->thread_id,
            'thread' => $run->thread_id === null ? null : self::thread($run->thread_id),
            'evaluation' => $this->evaluation($run),
            'steps' => $steps->map(fn (Step $step) => $this
                ->step($step, $allowed, $played, $called[$calls[$step->getKey()] ?? 0] ?? null)
                + ['tried_again' => $again[$step->getKey()] ?? null, 'undone' => Halt::undid($halts, $step), 'tools' => $tools[$step->getKey()] ?? null]
                + self::inLoop($step, $items[$step->sequence] ?? null, $graph))->all(),
            // An object also where there is none: a page reads it by the loop's id.
            'loops' => (object) $loops,
            'queued_at' => EvaluationResource::date($run->queued_at),
            // Until when a waiting run may wait: the rule of `Run::inQueue()`, said as a time.
            'expires_at' => $run->status === RunStatus::QUEUED
                ? EvaluationResource::date($run->clockFrom()?->copy()->addMinutes(Config::expireMinutes()))
                : null,
            // What closing it would store; a run already closed carries it in `error`.
            'expired_error' => $run->status === RunStatus::QUEUED && self::readsExpired($run) ? Run::expiredSentence($run->queuedToGoOn()) : null,
            // How long a run being played has run so far, by the server's clock, so a page need not trust its own.
            'running_ms' => $played ? self::since($run->clockFrom()) : null,
            'abandoned' => $abandoned,
            'waits' => $waits->map(fn (Wait $wait) => $this->waits->row($wait, $graph, $steps, $called)
                + LoopItems::said($items[$wait->step] ?? null))->all(),
            'late' => WaitResource::lateness($run, $latest),
            // The run that called this one and waits for it.
            'awaited_by' => $awaiting === null ? null : (int) $awaiting->run_id,
            'halts' => $halts->map(self::halt(...))->all(),
        ];
    }

    /**
     * What a step says of its loop: its item, and that it was skipped; nothing outside a loop.
     *
     * @param  ?Item  $item
     * @return array{item?: Item, skipped?: true}
     */
    public static function inLoop(Step $step, ?array $item, mixed $graph): array
    {
        return LoopItems::said($item) + (LoopItems::skipped($step, $item, $graph) ? ['skipped' => true] : []);
    }

    /** @return array<string, mixed> a state the run was sent on from */
    private static function halt(Halt $halt): array
    {
        return [
            'failure' => $halt->failure,
            'halted_at' => EvaluationResource::date($halt->halted_at),
            'went_on_at' => EvaluationResource::date($halt->went_on_at),
            'after_step' => $halt->after_step,
        ];
    }

    /** @return array<string, mixed> the thread of a run, with its runs */
    private static function thread(string $id): array
    {
        return [
            'id' => $id,
            // Null when the thread's row is gone, or it holds no key.
            'key' => Thread::query()->whereKey($id)->value('thread_key'),
            'runs' => self::ofThread($id, withStart: true),
        ];
    }

    /**
     * The runs of a thread, oldest first, in one query: where each ended is read from its stored output as the
     * list reads it. A thread whose row is gone still has the runs that carry its id.
     *
     * @return list<array<string, mixed>>
     */
    public static function ofThread(string $threadId, bool $withStart = false): array
    {
        return Run::query()
            ->where('thread_id', $threadId)
            ->select(['id', 'status', 'started_at', 'output'])
            ->orderBy('id')
            ->get()
            ->map(fn (Run $run) => ['id' => $run->getKey(), 'status' => $run->status]
                + ($withStart ? ['started_at' => EvaluationResource::date($run->started_at)] : [])
                + ['ended_at' => self::endedAt($run->output)])
            ->all();
    }

    /** Where a run ended, as its stored output says; null when it does not. */
    public static function endedAt(mixed $output): ?string
    {
        return is_array($output) && is_string($output['ended_at'] ?? null) ? $output['ended_at'] : null;
    }

    /** The text of an input or an output, cut by characters; null when there is none or it is not text. */
    private static function words(mixed $stored): ?string
    {
        $text = is_array($stored) ? ($stored['text'] ?? null) : null;

        if (! is_string($text)) {
            return null;
        }

        return mb_strlen($text) > self::CUT ? mb_substr($text, 0, self::CUT).'…' : $text;
    }

    /**
     * The result that names this run says which case and run index it played; a run on an evaluation's thread that
     * no result names (an earlier turn) names the evaluation alone.
     *
     * @return array{id: int, case_id: string|null, run_index: int|null, result_id: int|null}|null
     */
    private function evaluation(Run $run): ?array
    {
        $result = EvaluationResult::query()->where('plexus_run_id', $run->getKey())->orderBy('id')->first();

        if ($result !== null) {
            return [
                'id' => $result->evaluation_id,
                'case_id' => $result->case_id,
                'run_index' => $result->run_index,
                'result_id' => $result->getKey(),
            ];
        }

        $meta = $run->thread_id === null ? null : Thread::query()->find($run->thread_id)?->meta;
        $id = is_array($meta) ? ($meta['evaluation'] ?? null) : null;

        return is_int($id) ? ['id' => $id, 'case_id' => null, 'run_index' => null, 'result_id' => null] : null;
    }

    /**
     * @param  array<string, int>  $allowed  the model turns each agent node of the run's version is allowed, by node id
     * @param  ?array<string, mixed>  $called  the run the step called
     * @return array<string, mixed>
     */
    private function step(Step $step, array $allowed, bool $played, ?array $called): array
    {
        return [
            'sequence' => $step->sequence,
            'node_id' => $step->node_id,
            'type' => $step->type,
            'port' => $step->port,
            'duration_ms' => $step->duration_ms,
            'cost_usd' => $step->cost_usd,
            'provider' => $step->provider,
            'model' => $step->model,
            'input_tokens' => (int) $step->input_tokens,
            'output_tokens' => (int) $step->output_tokens,
            'cache_read_tokens' => (int) $step->cache_read_tokens,
            'cache_write_tokens' => (int) $step->cache_write_tokens,
            'input' => $step->input,
            'output' => $step->output,
            'error' => $step->error,
            'failure' => $step->failure,
            'loaded_skills' => self::loadedSkills($step),
            'turns' => self::turns($step, $allowed[$step->node_id] ?? null),
            'kept_skills' => self::keptSkills($step),
            // The step at work: one not yet finished of a run being played. A step left unfinished by a run that
            // ended otherwise is not at work, and says no time.
            'running_ms' => $played && $step->finished_at === null ? self::since($step->started_at) : null,
            'called' => $called,
            // The case gave the call its result, and no run was called.
            'said' => $step->type === SubflowNode::TYPE && is_array($step->output) && ($step->output['run'] ?? null) === null && ($step->output['error'] ?? null) === CaseAnswers::SAID,
        ];
    }

    /**
     * The runs the sub-flow steps of a run called, by the id of the step: the one its output names, or else the one
     * its wait is for.
     *
     * @param  EloquentCollection<int, Wait>  $waits  the run's waits
     * @return array<int, int>
     */
    private static function calls(Run $run, EloquentCollection $waits): array
    {
        $waited = $waits->keyBy('step');
        $calls = [];
        foreach ($run->steps->where('type', SubflowNode::TYPE) as $step) {
            /** @var Step $step */
            $called = $step->calledRun($waited->get((int) $step->sequence));
            if ($called !== null) {
                $calls[$step->getKey()] = $called;
            }
        }

        return $calls;
    }

    /**
     * Whether a run reads as abandoned: still running, but started, or taken on after a wait, the abandoned minutes ago
     * or more, whichever is later, by the rule of `Run::readsAbandoned()` and the server's clock. No worker plays it any more; nothing is written to its row.
     */
    private static function abandoned(Run $run): bool
    {
        return $run->readsAbandoned();
    }

    /** The milliseconds from a time to now, by the server's clock: never less than nothing, and null for no time. */
    private static function since(?CarbonInterface $from): ?int
    {
        return $from === null ? null : max(0, now()->getTimestampMs() - $from->getTimestampMs());
    }

    /**
     * The try that followed each failed row of a step that was tried again, by the id of the failed row, as Tries
     * numbers it.
     *
     * @param  EloquentCollection<int, Step>  $steps  in the order of the run
     * @param  list<int>  $ends  the last step's number at each ending the run went on from
     * @return array<int, array{number: int, of: int}>
     */
    private static function triedAgain(EloquentCollection $steps, mixed $graph, array $ends): array
    {
        $configs = array_column(Graph::stored($graph), 'config', 'id');
        $numbers = Tries::numbers($steps, $ends);
        $again = [];
        $before = null;
        foreach ($steps as $step) {
            $try = $numbers[$step->getKey()];
            $asked = $try > 1 ? FailureSettings::asked($configs[$step->node_id] ?? []) : 0;
            if ($asked > 0) {
                $again[$before->getKey()] = ['number' => $try, 'of' => $asked + 1];
            }
            $before = $step;
        }

        return $again;
    }

    /**
     * The model turns each agent node of a version's graph is allowed: its `max_steps`, 1 when it has none. A node
     * whose `max_steps` is not what a config may hold is left out, and so is anything that is not an agent node.
     *
     * @return array<string, int>
     */
    private static function turnsAllowed(mixed $graph): array
    {
        $allowed = [];
        foreach (Graph::stored($graph) as $node) {
            if ($node['type'] !== 'agent') {
                continue;
            }

            $steps = $node['config']['max_steps'] ?? AgentNode::USUAL_STEPS;
            if (is_int($steps) && $steps >= 1) {
                $allowed[$node['id']] = $steps;
            }
        }

        return $allowed;
    }

    /**
     * The model turns an agent's step took, as its output recorded them, of those its node is allowed; null for a step
     * that recorded none or is of another type. `allowed` is null when the version does not hold the node as an agent.
     * `at_limit`: the last allowed turn called a tool; never with one turn, where the call goes to the flow by design.
     *
     * @return array{taken: int, allowed: int|null, at_limit: bool}|null
     */
    private static function turns(Step $step, ?int $allowed): ?array
    {
        $output = self::ofAgent($step, $step->output);
        $taken = $output['turns'] ?? null;
        if (! is_int($taken) || $taken < 1) {
            return null;
        }

        return [
            'taken' => $taken,
            'allowed' => $allowed,
            'at_limit' => $allowed !== null && $allowed >= 2 && $taken >= $allowed && ($output['finish'] ?? null) === 'tool_calls',
        ];
    }

    /**
     * The skills an agent's step loaded, in the order first loaded, each once; what is stored is not trusted, so a step
     * whose output is odd loaded nothing.
     *
     * @return list<string>
     */
    private static function loadedSkills(Step $step): array
    {
        return Loads::of(self::ofAgent($step, $step->output)['tool_calls'] ?? null);
    }

    /**
     * The skills an agent was given from earlier turns of its thread: the names its stored input's messages carry as
     * `loaded`, in the order first met, each once. Only an agent is sent them, and only on assistant messages.
     *
     * @return list<string>
     */
    private static function keptSkills(Step $step): array
    {
        $messages = self::ofAgent($step, $step->input)['messages'] ?? null;
        $kept = [];
        foreach (is_array($messages) ? $messages : [] as $message) {
            $loaded = is_array($message) && ($message['role'] ?? null) === 'assistant' ? ($message['loaded'] ?? null) : null;
            foreach (is_array($loaded) ? $loaded : [] as $name) {
                if (is_string($name) && ! in_array($name, $kept, true)) {
                    $kept[] = $name;
                }
            }
        }

        return $kept;
    }

    /**
     * What an agent's step stored as its input or its output; empty for a step of another type and for what is no array.
     *
     * @return array<array-key, mixed>
     */
    private static function ofAgent(Step $step, mixed $stored): array
    {
        return $step->type === 'agent' && is_array($stored) ? $stored : [];
    }
}
