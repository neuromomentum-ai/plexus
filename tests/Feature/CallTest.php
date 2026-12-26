<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\Call;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\RecordedLock;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** A run's call of another flow's version: a run of its own, which the called flow's fences and the chain's bounds may refuse. */
class CallTest extends TestCase
{
    use ClosureFlow;
    use ListeningFlow;
    use RefreshDatabase;
    use TakesInput;
    use WaitingFlow;
    use WithoutChainMigration;

    private const BUDGET = ['budget' => ['day' => 0.5, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0], 'refused' => ['budget' => 'Come back tomorrow.']];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
    }

    /** The flow `called`, whose one node after its trigger answers what $does answers. */
    private function called(?Closure $does = null, array $settings = []): Flow
    {
        $flow = $this->flowThat('called', settings: $settings);
        if ($does !== null) {
            $this->app->make(Registry::class)->node(new ClosureNode('does-called', $does));
        }

        return $flow;
    }

    /** A run of the flow `caller` that is being played. */
    private function caller(array $attributes = [], array $settings = []): Run
    {
        $flow = $this->flowThat('caller', settings: $settings);

        return Run::create($attributes + [
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'manual',
            'status' => 'running', 'input' => [], 'started_at' => now(),
        ]);
    }

    /** What the flow's active version answers to a call made while $caller is played. */
    private function play(Flow $flow, Run $caller, array $input = [], ?float $deadline = null, ?CaseAnswers $answers = null): Run
    {
        $version = $flow->fresh()->activeVersion;

        return $this->app->make(Playing::class)->during($caller, fn () => $this->app->make(Call::class)->play($flow, $version, $input, 'caller', $deadline, $answers));
    }

    /** A step of the run that cost $usd. */
    private function step(Run $run, float $usd, int $sequence = 1): void
    {
        $run->steps()->create(['sequence' => $sequence, 'node_id' => 'does', 'type' => 'agent', 'model' => 'm1', 'cost_usd' => $usd, 'started_at' => now(), 'finished_at' => now()]);
    }

    /** Stores a run of the flow whose one step cost $usd today. */
    private function spent(Flow $flow, float $usd): void
    {
        $this->step(Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'manual',
            'status' => 'done', 'input' => [], 'cost_usd' => $usd, 'started_at' => now(), 'finished_at' => now(),
        ]), $usd);
    }

    /** @return list<mixed> what is stored of a refused call: its words, its input, its origin and its steps */
    private function refusal(Run $run): array
    {
        $stored = $run->fresh();
        $this->assertNotNull($stored->finished_at);

        return [
            $stored->status, $stored->failure, $stored->triggered_by, $stored->caller, $stored->input, $stored->output['text'],
            (int) $stored->origin_run_id, (int) $stored->origin_depth, (int) $stored->chain_run_id, $stored->steps()->count(),
        ];
    }

    // Fails without: Call::play() playing the version as a run of its own, with the run being played as its origin
    public function test_a_called_run_is_a_run_of_its_own_with_the_caller_as_its_origin(): void
    {
        $flow = $this->called(ClosureNode::spends());
        $caller = $this->caller();
        $before = $caller->fresh()->getAttributes();

        $run = $this->play($flow, $caller, ['order' => 7]);

        $stored = $run->fresh();
        $this->assertSame(['done', 'subflow', 'flow:caller', ['order' => 7]], [$stored->status, $stored->triggered_by, $stored->caller, $stored->input]);
        $this->assertSame([$flow->getKey(), $flow->active_version_id, null], [$stored->flow_id, $stored->version_id, $stored->thread_id]);
        $this->assertSame([$caller->getKey(), 1, $caller->getKey()], array_map(intval(...), [$stored->origin_run_id, $stored->origin_depth, $stored->chain_run_id]));
        $this->assertSame([['start', 'does'], '0.100000'], [$stored->steps()->pluck('node_id')->all(), $stored->cost_usd]);
        $this->assertSame($before, $caller->fresh()->getAttributes());
    }

    // Fails without: Fences::admit() asked for the call, and its refusal stored by QueuedRuns::refuse()
    public function test_the_called_flows_fences_refuse_a_call_and_the_refusal_is_stored(): void
    {
        Event::fake([RunEnded::class]);
        $flow = $this->called(settings: self::BUDGET);
        $this->spent($flow, 0.5);
        $caller = $this->caller();

        $run = $this->play($flow, $caller, ['order' => 7]);

        $this->assertSame(
            ['refused', 'budget', 'subflow', 'flow:caller', ['order' => 7], 'Come back tomorrow.', $caller->getKey(), 1, $caller->getKey(), 0],
            $this->refusal($run),
        );
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: Call asking QueuedRuns::refuse() to report what a listener of the host throws
    public function test_a_listener_that_throws_at_a_refused_call_is_reported_and_the_refusal_is_answered(): void
    {
        Exceptions::fake();
        config(['plexus.chain.max_depth' => 1]);
        $caller = $this->caller(['origin_run_id' => 40, 'origin_depth' => 1, 'chain_run_id' => 40]);
        Event::listen(RunEnded::class, fn () => throw new RuntimeException('The listener broke.'));

        $run = $this->play($this->called(), $caller);

        $this->assertSame('refused', $run->fresh()->status);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $error) => $error->getMessage() === 'The listener broke.');
    }

    // Fails without: Chain::refusal() asked for the call
    public function test_a_call_above_the_chains_depth_is_refused_and_stored(): void
    {
        config(['plexus.chain.max_depth' => 1]);
        $flow = $this->called();
        $caller = $this->caller(['origin_run_id' => 40, 'origin_depth' => 1, 'chain_run_id' => 40]);

        $run = $this->play($flow, $caller);

        $this->assertSame([
            'refused', 'chain', 'subflow', 'flow:caller', [],
            'A chain of runs may be 1 deep here, and this run would be at depth 2. The bound is plexus.chain.max_depth.',
            $caller->getKey(), 2, 40, 0,
        ], $this->refusal($run));
    }

    // Fails without: InputFields::check() asked ahead of the fences, and its misfit stored as a refusal
    public function test_a_call_whose_input_does_not_fit_is_refused_before_its_fences_and_stored(): void
    {
        Event::fake([RunEnded::class]);
        $flow = $this->called(settings: self::BUDGET);
        $this->withInput($flow, [['name' => 'order', 'type' => 'integer', 'required' => true], ['name' => 'note', 'type' => 'string', 'required' => true]]);
        $this->spent($flow, 0.5);
        $caller = $this->caller();

        $run = $this->play($flow, $caller, ['order' => 'seven']);

        $this->assertSame([
            'refused', 'input', 'subflow', 'flow:caller', ['order' => 'seven'], 'order must be a whole number; note is required',
            $caller->getKey(), 1, $caller->getKey(), 0,
        ], $this->refusal($run));
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: what the caller spent so far written to its row before the chain's budget is asked
    public function test_the_callers_cost_so_far_counts_to_the_chains_budget(): void
    {
        $flow = $this->called();
        $caller = $this->caller(settings: ['chain_budget' => 0.5]);
        $this->step($caller, 0.3, 1);
        $this->assertSame('done', $this->play($flow, $caller)->status);
        $this->step($caller, 0.2, 2);

        $run = $this->play($flow, $caller);

        $this->assertSame(['refused', 'chain_budget'], [$run->status, $run->failure]);
        $this->assertSame('0.500000', $caller->fresh()->cost_usd);
    }

    // Fails without: the cost written over a caller still running alone
    public function test_a_caller_closed_meanwhile_keeps_the_cost_it_was_closed_with(): void
    {
        $flow = $this->called();
        $caller = $this->caller();
        $this->step($caller, 0.3, 1);
        Run::query()->whereKey($caller->getKey())->update(['status' => 'failed']);

        $this->play($flow, $caller);

        $this->assertNull($caller->fresh()->cost_usd);
    }

    // Fails without: the cost written only over none or a smaller one
    public function test_a_caller_whose_row_holds_more_than_its_steps_keeps_it(): void
    {
        $flow = $this->called();
        $caller = $this->caller(['cost_usd' => 0.3]);
        $this->step($caller, 0.2);

        $this->play($flow, $caller);

        $this->assertSame('0.300000', $caller->fresh()->cost_usd);
    }

    /** @return array<string, array{string}> */
    public static function sources(): array
    {
        return ['a record' => ['listening'], 'an event' => ['listeningToEvent'], "a flow's end" => ['listeningToFlow']];
    }

    // Fails without: a flow that starts at a source played when it is called, with the input as the call gives it
    #[DataProvider('sources')]
    public function test_a_called_flow_that_starts_at_a_source_is_played_with_the_input_it_is_given(string $listening): void
    {
        $flow = $this->{$listening}();

        $this->assertSame('done', $this->play($flow, $this->caller(), ['order' => 'seven'])->status);
        $this->assertSame([['order' => 'seven']], $this->given);
    }

    /** @return array<string, array{int, ?float, list<string>}> the flow's seconds, the caller's from now, the steps played */
    public static function times(): array
    {
        return [
            "the called flow's own is the smaller" => [1, 60.0, ['start', 'sleeps']],
            'the caller has none' => [1, null, ['start', 'sleeps']],
            "the caller's is past" => [60, -1.0, []],
        ];
    }

    // Fails without: the deadline of a called run as the smaller of its caller's and its own flow's seconds from now
    #[DataProvider('times')]
    public function test_a_called_run_is_played_within_the_smaller_time(int $own, ?float $left, array $played): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('sleeps', function () {
            usleep(1_050_000);

            return new Outcome('out', []);
        }));
        $version = Version::draft(Flow::create(['slug' => 'slow', 'name' => 'Slow']), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'sleeps', 'type' => 'sleeps'],
            ['id' => 'after', 'type' => 'output', 'config' => ['text' => 'Done.']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'sleeps'], ['from' => 'sleeps', 'port' => 'out', 'to' => 'after']]], $registry));
        $version->flow->update(['settings' => ['time_limit' => $own], 'active_version_id' => $version->getKey()]);

        $run = $this->play($version->flow->fresh(), $this->caller(), deadline: $left === null ? null : microtime(true) + $left);

        $this->assertSame(['failed', 'limit', 'The run did not end in time.'], [$run->status, $run->failure, $run->error]);
        $this->assertSame($played, $run->steps()->pluck('node_id')->all());
    }

    // Fails without: the called run stored as the called flow's, whose steps alone hold what it spent
    public function test_a_called_run_counts_to_its_own_flows_budget_and_not_the_callers(): void
    {
        $flow = $this->called(ClosureNode::spends(), self::BUDGET);
        $caller = $this->caller();

        $this->play($flow, $caller);

        $today = now()->startOfDay();
        $this->assertSame([0.1, 0.0], [Spend::of($flow, $today), Spend::of($caller->flow, $today)]);
    }

    /** @return array<string, array{?CaseAnswers, string}> */
    public static function unpriced(): array
    {
        return ['in a run' => [null, 'failed'], "in an evaluation's run" => [new CaseAnswers([]), 'done']];
    }

    // Fails without: a called run played as budgeted where its flow has a budget, and never in an evaluation
    #[DataProvider('unpriced')]
    public function test_a_model_with_no_price_fails_a_called_run_whose_flow_has_a_budget(?CaseAnswers $answers, string $status): void
    {
        $flow = $this->called(ClosureNode::spends('m2'), self::BUDGET);

        $this->assertSame($status, $this->play($flow, $this->caller(), answers: $answers)->status);
    }

    // Fails without: the called run stored under its flow's lock and played after the lock is let go
    public function test_the_called_flows_lock_is_let_go_before_its_run_is_played(): void
    {
        $lock = new RecordedLock;
        $this->app->instance(Lock::class, $lock);
        $flow = $this->called(function () use ($lock) {
            $lock->events[] = 'play';

            return new Outcome('out', []);
        }, ['limits' => [['name' => 'caller', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]);
        $caller = $this->caller();

        $this->assertSame('done', $this->play($flow, $caller)->status);

        $this->assertSame(["take flow.{$flow->getKey()}", "let go flow.{$flow->getKey()}", 'play'], $lock->events);
        $this->assertSame('rate', $this->play($flow, $caller)->failure);
    }

    // Fails without: Firings::ofRun() told of a called run that ended
    public function test_a_called_run_that_ends_fires_its_flows_end(): void
    {
        Event::fake([RunEnded::class]);
        $flow = $this->called();
        $after = $this->listeningToFlow('called');

        $this->play($flow, $this->caller());

        $this->assertSame(1, Run::query()->where('flow_id', $after->getKey())->count());
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: Breaker::report() told of a called run that ended
    public function test_a_providers_failure_in_a_called_run_rests_the_called_flow(): void
    {
        $flow = $this->called(fn () => throw new AgentFailed('The model call ended in an error.'), ['breaker' => ['failures' => 1, 'window_minutes' => 5, 'rest_minutes' => 10]]);

        $this->assertSame('provider', $this->play($flow, $this->caller())->failure);
        $this->assertTrue($this->app->make(Breaker::class)->resting($flow));
    }

    // Fails without: the triggers told only of an ending the call's own play wrote
    public function test_a_called_run_that_a_listener_of_its_wait_stops_fires_once(): void
    {
        $this->waits();
        $flow = $this->flow;
        $after = $this->listeningToFlow('waits', ['failed']);
        Event::listen(RunWaiting::class, fn (RunWaiting $event) => $this->plexus()->stop($event->run, 'ada'));

        $this->assertSame('stopped', $this->play($flow, $this->caller())->failure);
        $this->assertSame(1, Run::query()->where('flow_id', $after->getKey())->count());
    }

    // Fails without: a call in an evaluation played as the evaluation's, past the called flow's fences
    public function test_in_an_evaluation_no_fence_is_asked_and_the_run_is_an_evaluations(): void
    {
        Event::fake([RunEnded::class]);
        $flow = $this->called(ClosureNode::spends(), self::BUDGET);
        $this->spent($flow, 0.5);
        $after = $this->listeningToFlow('called');
        $caller = $this->caller(['triggered_by' => 'evaluation']);

        $run = $this->play($flow, $caller, answers: new CaseAnswers([]))->fresh();

        $this->assertSame(['done', 'evaluation', 'flow:caller'], [$run->status, $run->triggered_by, $run->caller]);
        $this->assertSame([$caller->getKey(), 1], [(int) $run->origin_run_id, (int) $run->origin_depth]);
        $this->assertSame(0.5, Spend::of($flow, now()->startOfDay()));
        $this->assertSame(0, Run::query()->where('flow_id', $after->getKey())->count());
        Event::assertNotDispatched(RunEnded::class);
    }

    /** @return array<string, array{int, array<string, mixed>, string}> the caller's depth, the input, the reason */
    public static function refusedInAnEvaluation(): array
    {
        return ['too deep' => [1, ['order' => 7], 'chain'], 'an input that does not fit' => [0, ['order' => 'seven'], 'input']];
    }

    // Fails without: a refusal of a call in an evaluation stored with its origin and told to nobody
    #[DataProvider('refusedInAnEvaluation')]
    public function test_in_an_evaluation_the_depth_and_the_input_still_refuse_and_nothing_is_raised(int $depth, array $input, string $reason): void
    {
        Event::fake([RunEnded::class]);
        config(['plexus.chain.max_depth' => 1]);
        $flow = $this->called();
        $this->withInput($flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);
        $caller = $this->caller(['triggered_by' => 'evaluation', 'origin_depth' => $depth]);

        $run = $this->play($flow, $caller, $input, answers: new CaseAnswers([]))->fresh();

        $this->assertSame(['refused', $reason, 'evaluation', $input], [$run->status, $run->failure, $run->triggered_by, $run->input]);
        $this->assertSame([$caller->getKey(), $depth + 1], [(int) $run->origin_run_id, (int) $run->origin_depth]);
        $this->assertNotNull($run->finished_at);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the case's answers handed on to the called run
    public function test_in_an_evaluation_a_wait_of_the_called_run_is_answered_by_the_case(): void
    {
        $this->waits();

        $run = $this->play($this->flow, $this->caller(['triggered_by' => 'evaluation']), answers: new CaseAnswers(['pause' => [['answer' => 'yes']]]));

        $this->assertSame(['done', 'publish'], [$run->status, $run->output['ended_at']]);
    }

    // Fails without: Listener::migrated() asked before anything else
    public function test_a_call_where_the_migration_has_not_run_is_refused_before_anything_is_stored(): void
    {
        $flow = $this->called();
        $caller = $this->caller();

        $this->withoutChainMigration(function () use ($flow, $caller) {
            try {
                $this->play($flow, $caller);
                $this->fail('A flow was called without the migration.');
            } catch (RuntimeException $error) {
                $this->assertSame(Call::NOT_MIGRATED, $error->getMessage());
            }
            $this->assertSame(1, Run::count());
        });
    }

    // Fails without: a call that no run makes thrown out, where it would be a run with no origin
    public function test_a_call_outside_a_run_is_thrown_and_nothing_is_stored(): void
    {
        $flow = $this->called();

        try {
            $this->app->make(Call::class)->play($flow, $flow->activeVersion, [], 'caller', null);
            $this->fail('A flow was called where no run is being played.');
        } catch (RuntimeException $error) {
            $this->assertSame('A flow is called from a run, and no run is being played.', $error->getMessage());
        }
        $this->assertSame(0, Run::count());
    }
}
