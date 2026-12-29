<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use ErrorException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\Ending;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Fired;
use NeuroMomentum\Plexus\Triggers\Firings;
use NeuroMomentum\Plexus\Triggers\NamedFlows;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/** What the end of a run of one flow starts: a run of each flow whose trigger listens to it, or a firing recorded. */
class FlowEndedTest extends TestCase
{
    use ClosureFlow;
    use HookedFlow;
    use ListeningFlow;
    use ReadsStoredJson;
    use RefreshDatabase;
    use ScheduledFlow;
    use WaitingFlow;
    use WithoutChainMigration;

    /** More plays than any test here needs: one that would go round fails. */
    private const PLAYS = 20;

    /** What the run of `first` gives. */
    private array $output = ['text' => 'Done.'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo('2026-12-13 08:00:20');
    }

    /** A stored run of the flow that ended `done` with this output, whose end nothing was told of. */
    private function stored(Flow $flow, mixed $output): Run
    {
        return Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'manual',
            'status' => 'done', 'input' => [], 'output' => $output, 'started_at' => now(), 'finished_at' => now(),
        ])->fresh();
    }

    /** @return list<Run> the runs of the flow in the order stored */
    private function runs(Flow $flow): array
    {
        return Run::query()->where('flow_id', $flow->getKey())->orderBy('id')->get()->all();
    }

    /** @return array<string, array{0: list<string>, 1: mixed, 2: array<string, mixed>}> the paths, the output, the fields */
    public static function outputs(): array
    {
        $order = ['order' => ['id' => 7, 'total' => 5]];

        return [
            'a path it lacks, and one under a number' => [['a', 'b', 'a.b'], ['a' => 1], ['a' => 1]],
            'a null it holds' => [['a'], ['a' => null], ['a' => null]],
            'a list' => [['a'], ['x', 'y'], []],
            'a text' => [['a'], 'Late.', []],
            'no output' => [['a'], null, []],
            'a group and a field under it' => [['order', 'order.id'], $order, $order],
            'a field and the group above it' => [['order.id', 'order'], $order, $order],
            'a name that holds a dot' => [['order.id'], ['order.id' => 7], ['order' => ['id' => 7]]],
            'a group and such a name under it' => [['order.note', 'order'], $order + ['order.note' => 'Late.'], ['order' => $order['order'] + ['note' => 'Late.']]],
            'a text and such a name under it' => [['order.id', 'order'], ['order' => 'late', 'order.id' => 7], ['order' => ['id' => 7]]],
        ];
    }

    // Fails without: inputOf() setting each path the output holds under the same path, a path before those under it
    #[DataProvider('outputs')]
    public function test_a_path_the_output_lacks_is_left_out(array $paths, mixed $output, array $fields): void
    {
        $first = $this->flowThat('first');
        $after = $this->listeningToFlow(fields: $paths);

        $this->app->make(Firings::class)->ofRun($this->stored($first, $output));

        $this->assertSameStored($fields, $this->runs($after)[0]->input['fields']);
    }

    // Fails without: ofRun() ending where the run's flow is gone, asked without the relation that a strict model refuses
    public function test_a_flow_deleted_since_its_run_began_fires_nothing_and_nothing_errors(): void
    {
        Exceptions::fake();
        $first = $this->flowThat('first');
        $after = $this->listeningToFlow();
        $run = $this->stored($first, []);
        $first->delete();

        $this->app->make(Firings::class)->ofRun($run);

        $this->assertSame([], $this->runs($after));
        $this->assertFalse($run->relationLoaded('flow'));
        Exceptions::assertNothingReported();
    }

    // Fails without: the flow read where the run's relation was loaded without its slug
    public function test_a_run_whose_flow_was_loaded_without_its_slug_fires_all_the_same(): void
    {
        Exceptions::fake();
        $first = $this->flowThat('first');
        $after = $this->listeningToFlow();

        $this->app->make(Firings::class)->ofRun($this->stored($first, [])->load('flow:id,name'));

        $this->assertCount(1, $this->runs($after));
        Exceptions::assertNothingReported();
    }

    // Fails without: the listeners asked first and none ending it, and the named flow given to NamedFlows
    public function test_a_firing_costs_one_statement_where_nobody_listens_and_asks_nothing_to_know_the_named_flow(): void
    {
        $first = $this->flowThat('first');
        $run = $this->stored($first, []);
        $this->assertTrue(Listener::migrated());
        $end = fn () => $this->app->make(Firings::class)->ofRun($run, $first);

        $statements = $this->statementsOf($end);

        $this->assertCount(1, $statements);
        $this->assertMatchesRegularExpression('/^select \* from .plexus_listeners. where .kind. = \? and .source. = \?/', $statements[0]);

        $after = $this->listeningToFlow();
        // The next request knows no flow by its slug yet.
        $this->app->forgetInstance(NamedFlows::class);
        $this->assertSame([], preg_grep('/plexus_flows.* .slug. in/', $this->statementsOf($end)));
        $this->assertCount(1, $this->runs($after));
    }

    /** The active flow `first`, whose run gives what $this->output holds as its node is reached. */
    private function first(array $settings = [], string $trigger = 'trigger.manual'): Flow
    {
        $flow = $this->flowThat('first', null, $settings, $trigger);
        $this->app->make(Registry::class)->node(new ClosureNode('does-first', fn () => new Outcome('out', $this->output)));

        return $flow;
    }

    private function play(Run $run): Run
    {
        $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);

        return $run->fresh();
    }

    /** Plays the queued runs one after another, those they queue too. */
    private function playAll(): void
    {
        for ($plays = 0; ($run = Run::query()->where('status', 'queued')->orderBy('id')->first()) !== null; $plays++) {
            $this->assertLessThan(self::PLAYS, $plays, 'The runs go on starting one another.');
            $this->play($run);
        }
    }

    /** Answers the run's wait with a yes and takes the run on to its end. */
    private function approved(Run $run): Run
    {
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);
        $this->app->make(WaitingRuns::class)->resume($wait->getKey(), 270);

        return $run->fresh();
    }

    /** @return list<?int> the three columns of the origin as the row holds them */
    private function originOf(Run|Firing $row): array
    {
        return array_map(
            fn (string $column) => ($value = $row->getRawOriginal($column)) === null ? null : (int) $value,
            ['origin_run_id', 'origin_depth', 'chain_run_id'],
        );
    }

    /** @return list<array{0: string, 1: ?string, 2: int}> the status, the failure and the depth of each run, in the order stored */
    private function depths(Flow ...$flows): array
    {
        return Run::query()->whereIn('flow_id', array_map(fn (Flow $flow) => $flow->getKey(), $flows))->orderBy('id')->get()
            ->map(fn (Run $run) => [$run->status, $run->failure, $this->originOf($run)[1]])->all();
    }

    private function watched(Flow $flow): int
    {
        return Listener::query()->where('flow_id', $flow->getKey())->sole()->watched;
    }

    private function assertNothingCame(Flow $flow): void
    {
        $this->assertSame([[], 0, 0], [$this->runs($flow), Firing::count(), $this->watched($flow)]);
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['on' => ['on'], 'off' => ['off'], 'trial' => ['trial']];
    }

    // Fails without: the call in Plexus::run(), and the origin made of the run that ended
    public function test_a_run_that_ends_done_queues_one_run_of_the_listening_flow(): void
    {
        $this->output = ['summary' => 'ok', 'order' => ['id' => 7, 'secret' => 'x'], 'note' => 'n'];
        $this->first();
        $after = $this->listeningToFlow(fields: ['summary', 'order.id']);

        $ended = $this->plexus()->run('first', ['text' => 'Hi']);

        [$run] = $this->runs($after);
        $input = ['flow' => 'first', 'run' => $ended->getKey(), 'status' => 'done', 'failure' => null, 'fields' => ['summary' => 'ok', 'order' => ['id' => 7]]];
        $this->assertSame(['flow', 'flow:first', 'queued'], [$run->triggered_by, $run->caller, $run->status]);
        $this->assertSameStored($input, $run->input);
        $this->assertSame([$ended->getKey(), 1, $ended->getKey()], $this->originOf($run));
        Queue::assertPushed(RunQueued::class, 1);

        $this->play($run);
        $this->assertSameStored([$input], $this->given);
    }

    /** @return array<string, array{string}> */
    public static function starts(): array
    {
        return array_map(fn (string $start) => [$start], array_combine($starts = ['run', 'thread', 'queue', 'schedule', 'webhook', 'wait'], $starts));
    }

    // Fails without: the call in Plexus::run(), and Ending telling the triggers for QueuedRuns and WaitingRuns
    #[DataProvider('starts')]
    public function test_it_fires_however_the_run_was_started(string $start): void
    {
        $flow = match ($start) {
            'schedule' => $this->scheduled([$this->entry()]),
            'webhook' => $this->hooked(),
            'wait' => $this->waits()->flow,
            default => $this->first(trigger: $start === 'thread' ? 'trigger.chat' : 'trigger.manual'),
        };
        $this->fake($this->answer('Hello.'));
        $after = $this->listeningToFlow($flow->slug);

        $ended = match ($start) {
            'run' => $this->plexus()->run('first', []),
            'thread' => $this->plexus()->run('first', ['text' => 'Hi'], $this->plexus()->thread('first', 'a')),
            'queue' => $this->play($this->plexus()->queue('first', [])),
            'schedule' => $this->tick('2026-12-14 06:00:10') === null ? null : $this->play($this->runs($flow)[0]),
            'webhook' => $this->hook('decide', $this->token(flow: $flow)[1])->assertStatus(202) === null ? null : $this->play($this->runs($flow)[0]),
            'wait' => $this->approved($this->plexus()->run('waits', [])),
        };

        $this->assertSame('done', $ended->status, (string) $ended->error);
        $this->assertSame([$ended->getKey()], array_map(fn (Run $run) => $run->input['run'], $this->runs($after)));
    }

    // Fails without: `failed` among the endings that fire, with the failure in the input
    public function test_a_run_that_fails_fires_failed_with_its_failure(): void
    {
        $this->flowThat('first', fn () => throw new RuntimeException('No such order.'));
        $after = $this->listeningToFlow(on: ['failed'], fields: ['text']);

        $ended = $this->plexus()->run('first', []);

        $this->assertSameStored(
            ['flow' => 'first', 'run' => $ended->getKey(), 'status' => 'failed', 'failure' => 'node', 'fields' => []],
            $this->runs($after)[0]->input,
        );
    }

    // Fails without: Ending telling the triggers for QueuedRuns, Prune and WaitingRuns
    public function test_an_expired_and_a_stopped_run_fire_failed(): void
    {
        $this->first();
        $after = $this->listeningToFlow(on: ['failed']);
        $ofWaits = $this->listeningToFlow('waits', ['failed'], slug: 'after-waits');
        $this->waits();
        [$job, $swept] = [$this->plexus()->queue('first', []), $this->plexus()->queue('first', [])];

        $this->travel(2)->days();
        $this->play($job);
        $this->artisan('plexus:prune')->assertSuccessful();
        $this->plexus()->stop($this->plexus()->run('waits', []), 'ada');

        $endings = fn (Flow $flow) => array_map(fn (Run $run) => [$run->input['run'], $run->input['failure']], $this->runs($flow));
        $this->assertSame([[$job->getKey(), 'expired'], [$swept->getKey(), 'expired']], $endings($after));
        $this->assertSame(['stopped'], array_column($endings($ofWaits), 1));
    }

    // Fails without: the rows prune closes in one statement kept apart from those it closes one by one and tells the triggers of
    public function test_a_run_that_prune_closes_as_abandoned_fires_nothing(): void
    {
        $first = $this->first();
        $after = $this->listeningToFlow(on: ['failed']);
        $run = $this->stored($first, null);
        $run->update(['status' => 'running', 'finished_at' => null, 'started_at' => now()->subDays(2)]);

        $this->artisan('plexus:prune')->assertSuccessful();

        $this->assertSame('failed', $run->fresh()->status);
        $this->assertNothingCame($after);
    }

    /** The flow `decide`, started each minute and by its rate limit once an hour. */
    private function limitedSchedule(): void
    {
        $this->scheduled([$this->entry(cron: '* * * * *')], [
            'limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]],
            'refused' => ['rate' => 'Come back later.'],
        ]);
        $this->fake($this->answer('Hello.'));
    }

    /** The two minutes of `decide`: the run of the first, played, and the refusal of the second. */
    private function refusedAtTheSecondMinute(): Run
    {
        $this->tick('2026-12-14 08:00:10');
        $this->play(Run::query()->where('status', 'queued')->sole());
        $this->tick('2026-12-14 08:01:10');

        return Run::query()->where('status', 'refused')->sole();
    }

    // Fails without: `refused` among the endings that fire, and the refusal's words read as its output
    public function test_a_stored_refusal_fires_refused_and_holds_only_its_text(): void
    {
        $this->limitedSchedule();
        $after = $this->listeningToFlow('decide', ['refused'], ['text', 'summary']);

        $refused = $this->refusedAtTheSecondMinute();

        $this->assertSameStored(
            ['flow' => 'decide', 'run' => $refused->getKey(), 'status' => 'refused', 'failure' => 'rate', 'fields' => ['text' => 'Come back later.']],
            $this->runs($after)[0]->input,
        );
        $this->assertCount(1, $this->runs($after));
    }

    // Fails without: a field the output lacks left out of the input, where not_equals would meet a null
    public function test_a_stored_refusal_does_not_meet_a_condition_on_a_field_it_lacks(): void
    {
        $this->limitedSchedule();
        $after = $this->listeningToFlow('decide', ['refused'], ['summary'], when: [['field' => 'summary', 'not_equals' => 'late']]);

        $this->assertSame('rate', $this->refusedAtTheSecondMinute()->failure);

        $this->assertNothingCame($after);
    }

    // Fails without: the trigger's `on` asked of a flow's end
    #[DataProvider('modes')]
    public function test_an_ending_the_trigger_does_not_list_starts_nothing_and_records_nothing(string $mode): void
    {
        $this->first();
        $after = $this->listeningToFlow(on: ['failed', 'refused'], mode: $mode);

        $this->plexus()->run('first', []);

        $this->assertNothingCame($after);
    }

    // Fails without: the conditions asked of the input with its fields, before the mode
    #[DataProvider('modes')]
    public function test_an_ending_that_does_not_meet_the_conditions_starts_nothing_and_records_nothing(string $mode): void
    {
        $this->first();
        $after = $this->listeningToFlow(fields: ['category'], mode: $mode, when: [['field' => 'category', 'equals' => 'complaint']]);

        $this->output = ['category' => 'billing'];
        $this->plexus()->run('first', []);
        $this->assertNothingCame($after);

        $this->output = ['category' => 'complaint'];
        $this->plexus()->run('first', []);
        $trial = $mode === 'trial' ? 1 : 0;
        $this->assertSame([$mode === 'on' ? 1 : 0, $trial, $trial], [count($this->runs($after)), Firing::count(), $this->watched($after)]);
    }

    // Fails without: a failed run's `fields` left empty, where not_equals would meet a null
    public function test_a_failed_run_with_no_output_meets_no_condition(): void
    {
        $this->flowThat('first', fn () => throw new RuntimeException('No such order.'));
        $after = $this->listeningToFlow(on: ['failed'], fields: ['text'], when: [['field' => 'text', 'not_equals' => 'ok']]);

        $this->plexus()->run('first', []);

        $this->assertNothingCame($after);
    }

    // Fails without: the conditions asked before a run is, where the fences count a start
    public function test_the_conditions_are_asked_before_the_fences(): void
    {
        $this->first();
        $after = $this->listeningToFlow(fields: ['category'], when: [['field' => 'category', 'equals' => 'complaint']]);
        $this->oneAnHour($after);

        foreach (['billing', 'complaint', 'praise', 'other', 'none'] as $category) {
            $this->output = ['category' => $category];
            $this->plexus()->run('first', []);
        }

        $this->assertSame(['queued'], array_map(fn (Run $run) => $run->status, $this->runs($after)));
    }

    // Fails without: ofRun() leaving out a run that waits
    public function test_a_run_that_waits_has_not_ended(): void
    {
        $this->waits();
        $after = $this->listeningToFlow('waits');

        $statements = $this->statementsOf(function () use (&$run) {
            $run = $this->plexus()->run('waits', []);
        });
        $this->assertSame('waiting', $run->status);
        $this->assertSame([], preg_grep('/plexus_listeners/', $statements));

        $this->approved($run);
        $this->assertCount(1, $this->runs($after));
    }

    // Fails without: ofRun() leaving out a run that is not stored
    public function test_a_refusal_that_is_not_stored_fires_nothing(): void
    {
        $this->first(['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]);
        $after = $this->listeningToFlow(on: ['refused']);
        $this->plexus()->run('first', [], caller: 'ada');

        $refused = [$this->plexus()->run('first', [], caller: 'ada'), $this->plexus()->queue('first', [], 'ada')];
        array_map($this->app->make(Firings::class)->ofRun(...), $refused);

        $this->assertSame(['refused', 'refused'], array_column($refused, 'status'));
        $this->assertNothingCame($after);
    }

    // Fails without: without() asked as the run ends (asked at the commit, after it ended, the stopped run would be heard)
    public function test_inside_without_triggers_nothing_fires(): void
    {
        $this->first();
        $after = $this->listeningToFlow(on: ['done', 'failed']);
        $this->waits();
        $ofWaits = $this->listeningToFlow('waits', ['done', 'failed'], slug: 'after-waits');
        $waiting = [$this->plexus()->run('waits', []), $this->plexus()->run('waits', [])];

        DB::transaction(fn () => $this->plexus()->withoutTriggers(function () use ($waiting) {
            $this->plexus()->run('first', []);
            $this->plexus()->stop($waiting[0], 'ada');
        }));

        $this->assertNothingCame($after);
        $this->assertNothingCame($ofWaits);

        DB::transaction(fn () => $this->plexus()->stop($waiting[1], 'ada'));
        $this->assertCount(1, $this->runs($ofWaits));
    }

    // Fails without: Playing::evaluating() asked as the run ends, and not at the commit
    public function test_a_tool_of_an_evaluated_flow_that_answers_a_wait_fires_nothing(): void
    {
        $this->waits();
        $after = $this->listeningToFlow('waits');
        $waiting = $this->plexus()->run('waits', []);
        $ended = null;
        $evaluated = $this->flowThat('evaluated', function () use ($waiting, &$ended) {
            $ended = $this->approved($waiting);
        });

        DB::transaction(fn () => $this->app->make(Interpreter::class)->run($evaluated->activeVersion, [], null, StartedBy::EVALUATION));

        $this->assertSame('done', $ended->status, (string) $ended->error);
        $this->assertNothingCame($after);
    }

    // Fails without: the firing kept with the ending, the ended run and its fields where the mode is trial
    public function test_trial_records_what_it_would_have_started(): void
    {
        $this->output = ['summary' => 'ok', 'note' => 'n'];
        $this->first();
        $after = $this->listeningToFlow(fields: ['summary'], mode: 'trial');

        $ended = $this->plexus()->run('first', []);

        $firing = Firing::sole();
        $this->assertSame(['flow', 'first', 'done', (string) $ended->getKey()], [$firing->kind, $firing->source, $firing->event, $firing->subject]);
        $this->assertSameStored(
            ['flow' => 'first', 'run' => $ended->getKey(), 'status' => 'done', 'failure' => null, 'fields' => ['summary' => 'ok']],
            $firing->input,
        );
        $this->assertSame([$ended->getKey(), 1, $ended->getKey()], $this->originOf($firing));
        $this->assertSame([[], 1], [$this->runs($after), $this->watched($after)]);
    }

    // Fails without: Mode::of() asked of a flow trigger, which reads a mode nobody gave as trial
    public function test_a_trigger_nobody_turned_on_only_records(): void
    {
        $this->first();
        $after = $this->listeningToFlow(mode: null);

        $this->plexus()->run('first', []);

        $this->assertSame([[], 1], [$this->runs($after), Firing::count()]);
    }

    // Fails without: a flow whose mode is off left out
    public function test_off_starts_nothing_and_records_nothing(): void
    {
        $this->first();
        $after = $this->listeningToFlow(mode: 'off');

        $this->plexus()->run('first', []);

        $this->assertNothingCame($after);
    }

    // Fails without: Worker::works() asked before a run is asked for, and only of a trigger that is on
    public function test_a_queue_that_would_play_inside_the_caller_starts_nothing_and_a_trial_is_recorded_all_the_same(): void
    {
        $this->first();
        $on = $this->listeningToFlow();
        $trial = $this->listeningToFlow(mode: 'trial', slug: 'watches');
        config(['plexus.queue.connection' => 'sync']);

        $this->plexus()->run('first', []);

        $this->assertSame([[], [], 1], [$this->runs($on), $this->runs($trial), Firing::sole()->flow_id === $trial->getKey() ? 1 : 0]);
    }

    // Fails without: the firing made anew for each listening flow with the fields its own trigger names
    public function test_two_flows_that_listen_to_one_flow_each_get_a_run_with_their_own_fields(): void
    {
        $this->output = ['summary' => 'ok', 'category' => 'billing'];
        $this->first();
        $one = $this->listeningToFlow(fields: ['summary'], slug: 'one');
        $two = $this->listeningToFlow(fields: ['category'], slug: 'two');
        $three = $this->listeningToFlow(fields: ['category'], slug: 'three', when: [['field' => 'category', 'equals' => 'complaint']]);

        $this->plexus()->run('first', []);

        $this->assertSame(
            [[['summary' => 'ok']], [['category' => 'billing']], []],
            array_map(fn (Flow $flow) => array_map(fn (Run $run) => $run->input['fields'], $this->runs($flow)), [$one, $two, $three]),
        );
    }

    // Fails without: the firing deferred to the commit of the transaction the run ended in, and dropped at its rollback
    public function test_nothing_fires_before_the_commit_and_nothing_after_a_rollback(): void
    {
        $this->first();
        $after = $this->listeningToFlow();

        DB::transaction(function () use ($after) {
            $this->plexus()->run('first', []);
            $this->assertSame([], $this->runs($after));
        });
        $this->assertCount(1, $this->runs($after));

        try {
            DB::transaction(function () {
                $this->plexus()->run('first', []);

                throw new RuntimeException('Undone.');
            });
        } catch (RuntimeException) {
        }
        $this->assertCount(1, $this->runs($after));
    }

    // Fails without: the origin made of the ended run, whose depth ends what the flow would go on starting
    public function test_a_flow_that_listens_to_its_own_end_stops_at_the_depth_bound(): void
    {
        config(['plexus.chain.max_depth' => 3]);
        $flow = $this->listeningToFlow('after');

        $this->plexus()->run('after', []);
        $this->playAll();

        $this->assertSame([['done', null, 0], ['done', null, 1], ['done', null, 2], ['done', null, 3], ['refused', 'chain', 4]], $this->depths($flow));
        Queue::assertPushed(RunQueued::class, 3);
    }

    // Fails without: the minute's key given to the refusal of a start asked for at a flow's end
    public function test_a_flow_that_listens_to_its_own_refusal_stores_one_refusal_a_minute(): void
    {
        $flow = $this->listeningToFlow('after', ['refused']);
        $this->oneAnHour($flow);
        $ask = fn () => $this->app->make(QueuedRuns::class)->ask($flow, [], caller: 'flow:after', keepRefused: true);
        $keys = fn () => array_map(fn (Run $run) => $run->request_key, array_slice($this->runs($flow), 1));

        $this->assertSame('queued', $ask()->status);
        $ask();
        $first = [null, 'flow:after:refused:rate:2026-12-13T08:00'];
        $this->assertSame($first, $keys());
        $ask();
        $this->assertSame([...$first, null], $keys());

        $this->travelTo('2026-12-13 08:01:20');
        $ask();
        $this->assertSame([...$first, null, null, 'flow:after:refused:rate:2026-12-13T08:01'], $keys());
    }

    // Fails without: ofRun() hearing a refusal that the handling of another firing stores
    public function test_a_refusal_stored_as_a_firing_is_handled_fires_in_its_turn(): void
    {
        $this->first();
        $after = $this->listeningToFlow();
        $this->oneAnHour($after);
        $told = $this->listeningToFlow('after', ['refused'], slug: 'told');

        $this->plexus()->run('first', []);
        $this->plexus()->run('first', []);

        [$queued, $refused] = $this->runs($after);
        $this->assertSame(['queued', 'refused'], [$queued->status, $refused->status]);
        [$run] = $this->runs($told);
        $this->assertSame([$refused->getKey(), 2, $refused->getRawOriginal('chain_run_id')], [$run->input['run'], ...array_slice($this->originOf($run), 1)]);
    }

    // Fails without: the origin made of the ended run, whichever flow it is of
    public function test_two_flows_that_listen_to_each_others_end_stop_at_the_depth_bound(): void
    {
        config(['plexus.chain.max_depth' => 3]);
        $one = $this->listeningToFlow('two', slug: 'one');
        $two = $this->listeningToFlow('one', slug: 'two');

        $this->plexus()->run('one', []);
        $this->playAll();

        $this->assertSame([['done', null, 0], ['done', null, 1], ['done', null, 2], ['done', null, 3], ['refused', 'chain', 4]], $this->depths($one, $two));
    }

    // Fails without: the origin given to the asking, whose chain has spent its budget
    public function test_the_started_run_joins_the_chain_and_meets_its_budget(): void
    {
        $this->decide(['chain_budget' => 0.000001]);
        $this->fake($this->answer('Hello.'), $this->answer('Hello.'));
        $after = $this->listeningToFlow('decide');

        $this->plexus()->run('decide', ['text' => 'Hi']);
        $this->plexus()->run('decide', ['text' => 'Hi']);

        $this->assertSame([['refused', 'chain_budget', 1]], $this->depths($after));
    }

    // Fails without: ofRun()'s own catch, around the capture that precedes the handling
    public function test_a_fault_in_the_capture_is_reported_and_the_run_is_answered(): void
    {
        Exceptions::fake();
        $this->first();
        $this->app->bind(Listener::MIGRATED, fn () => throw new RuntimeException('The cache cannot be read.'));

        $run = $this->plexus()->run('first', []);

        $this->assertSame(['done', 'done'], [$run->status, $run->fresh()->status]);
        $this->assertSame(['The cache cannot be read.'], array_map(fn (Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
    }

    // Fails without: settle()'s catch, the only one around a handling that waited for the commit
    public function test_a_fault_in_the_firing_is_reported_and_the_run_is_answered(): void
    {
        Exceptions::fake();
        $this->first();
        $this->app->extend(Firings::class, fn () => new class extends Firings
        {
            public function handle(Fired $fired): array
            {
                throw new RuntimeException('The listeners cannot be read.');
            }
        });

        $run = DB::transaction(fn () => $this->plexus()->run('first', []));

        $this->assertSame(['done', 'done'], [$run->status, $run->fresh()->status]);
        $this->assertSame(['The listeners cannot be read.'], array_map(fn (Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
    }

    // Fails without: the catch around each listening flow
    public function test_one_listening_flows_fault_leaves_the_other_its_run(): void
    {
        Exceptions::fake();
        $this->first();
        $broken = $this->listeningToFlow(slug: 'broken');
        $after = $this->listeningToFlow();
        // Past the settings' check, as a row written by hand.
        Flow::query()->whereKey($broken->getKey())->update(['settings' => json_encode($broken->settings + ['limits' => 'none'])]);

        $this->assertSame('done', $this->plexus()->run('first', [])->status);

        $this->assertSame([ErrorException::class], array_map(fn (Throwable $fault) => $fault::class, Exceptions::reported()));
        $this->assertSame([0, 1], [count($this->runs($broken)), count($this->runs($after))]);
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function endedByAListener(): array
    {
        $limits = ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 5, 'per_hours' => 1]]];

        return [
            'stopped' => ['stopped', []],
            'stopped, under a limit' => ['stopped', $limits],
            'played to its end and read again' => ['played', []],
            'played to its end and read again, under a limit' => ['played', $limits],
        ];
    }

    // Fails without: Plexus::run() telling the triggers only of an ending its own play wrote
    #[DataProvider('endedByAListener')]
    public function test_a_run_that_a_listener_of_run_waiting_ends_fires_once(string $how, array $settings): void
    {
        $this->waits($settings);
        $after = $this->listeningToFlow('waits', ['done', 'failed']);
        $told = $this->listeningToFlow('waits', ['done', 'failed'], slug: 'told');
        Event::listen(RunWaiting::class, function (RunWaiting $event) use ($how) {
            if ($how === 'stopped') {
                $this->plexus()->stop($event->run, 'ada');
            } else {
                $this->approved($event->run);
                $event->run->refresh();
            }
        });

        $run = $this->plexus()->run('waits', []);

        $this->assertSame($how === 'stopped' ? 'failed' : 'done', $run->status, (string) $run->error);
        $this->assertSame([1, 1], [count($this->runs($after)), count($this->runs($told))]);
    }

    // Fails without: Plexus::run() telling the breaker only of an ending its own play wrote
    public function test_a_providers_failure_after_a_wait_that_a_listener_ends_counts_once(): void
    {
        $this->waits(['breaker' => ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10]]);
        $this->app->make(Registry::class)->node(new ClosureNode('publish', fn () => throw new AgentFailed('The model call ended in an error.', null, 'provider')));
        Event::listen(RunWaiting::class, function (RunWaiting $event) {
            $this->approved($event->run);
            $event->run->refresh();
        });

        $run = $this->plexus()->run('waits', []);

        $this->assertSame('provider', $run->failure);
        $this->assertCount(1, Cache::get('plexus:breaker:'.$this->flow->getKey())['failures']);
    }

    /** @return array<string, array{string}> */
    public static function raisers(): array
    {
        return ['a queued run' => ['queue'], 'a run that waited' => ['wait'], 'a run prune closes' => ['prune']];
    }

    /**
     * A run that one of raisers() is yet to end, and a flow that listens to its end.
     *
     * @return array{0: Flow, 1: Closure(): mixed} the flow that listens, and what ends the run
     */
    private function yetToEnd(string $raiser): array
    {
        $flow = $raiser === 'wait' ? $this->waits()->flow : $this->first();
        $after = $this->listeningToFlow($flow->slug, ['done', 'failed']);
        $run = $raiser === 'wait' ? $this->plexus()->run('waits', []) : $this->plexus()->queue('first', []);

        return [$after, fn () => match ($raiser) {
            'queue' => $this->play($run),
            'wait' => $this->approved($run),
            'prune' => $this->travel(2)->days() ?? $this->artisan('plexus:prune')->assertSuccessful()->run(),
        }];
    }

    // Fails without: Ending telling the triggers before it raises RunEnded for QueuedRuns and WaitingRuns, and at all
    // for Prune, which reports the throw
    #[DataProvider('raisers')]
    public function test_a_hosts_listener_of_run_ended_that_throws_does_not_lose_the_firing(string $raiser): void
    {
        Exceptions::fake();
        [$after, $end] = $this->yetToEnd($raiser);
        $heard = 0;
        Event::listen(RunEnded::class, function () use (&$heard) {
            $heard++;

            throw new RuntimeException('The host cannot be told.');
        });

        try {
            $end();
        } catch (RuntimeException) {
        }

        $this->assertSame([1, 1], [$heard, count($this->runs($after))]);
    }

    // Fails without: the triggers told before RunEnded is raised, however the run was ended
    #[DataProvider('raisers')]
    public function test_a_listener_of_run_ended_finds_the_run_the_trigger_asked_for(string $raiser): void
    {
        [$after, $end] = $this->yetToEnd($raiser);
        $found = [];
        Event::listen(RunEnded::class, function () use ($after, &$found) {
            $found[] = count($this->runs($after));
        });

        $end();

        $this->assertSame([1], $found);
    }

    // Fails without: told() telling the triggers and then raising RunEnded
    public function test_ending_tells_the_triggers_before_the_event(): void
    {
        $this->flowThat('first', fn () => throw new RuntimeException('No such order.'));
        $failed = $this->plexus()->run('first', []);
        $this->listeningToFlow(on: ['failed']);
        $told = [];
        Run::created(function () use (&$told) {
            $told[] = 'trigger';
        });
        Event::listen(RunEnded::class, function () use (&$told) {
            $told[] = 'event';
        });

        $this->app->make(Ending::class)->told($failed);

        $this->assertSame(['trigger', 'event'], $told);
    }

    // Fails without: toldOnceCommitted() doing $then after the event, also where a listener throws
    public function test_what_follows_an_ending_is_done_after_the_event_though_a_listener_throws(): void
    {
        $this->first();
        $told = [];
        Event::listen(RunEnded::class, function () use (&$told) {
            $told[] = 'event';

            throw new RuntimeException('The host cannot be told.');
        });

        try {
            $run = $this->plexus()->run('first', []);
            $this->app->make(Ending::class)->toldOnceCommitted($run, false, function () use (&$told) {
                $told[] = 'then';
            });
        } catch (RuntimeException $thrown) {
            $told[] = $thrown->getMessage();
        }

        $this->assertSame(['event', 'then', 'The host cannot be told.'], $told);
    }

    // Fails without: Listener::migrated() asked before the listeners are read
    public function test_without_the_migration_a_runs_end_asks_nothing_of_the_tables(): void
    {
        Exceptions::fake();
        $this->first();

        [$status, $statements] = $this->withoutChainMigration(function () {
            $statements = $this->statementsOf(function () use (&$run) {
                $run = $this->plexus()->run('first', []);
            });

            return [$run->status, $statements];
        });

        $this->assertSame('done', $status);
        $this->assertSame([], preg_grep('/(from|into) .plexus_(listeners|firings)./', $statements));
        Exceptions::assertNothingReported();
    }
}
