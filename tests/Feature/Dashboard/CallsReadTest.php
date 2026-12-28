<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\Resources\CallsResource;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What the dashboard is answered of the flows a version calls, of the runs they were called in and of the runs that wait for them. */
class CallsReadTest extends TestCase
{
    use CallingFlow;
    use ReadsStoredJson;
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
    }

    /** What the address answers, read as the next request reads it. */
    private function read(string $address): array
    {
        $this->app->forgetScopedInstances();

        return $this->getJson("/plexus/api/{$address}")->assertOk()->json();
    }

    /** One key of each version in the flow's list, by the version's number. */
    private function listed(string $key, string $slug = 'paid-order-thanks'): array
    {
        return array_column($this->read("flows/{$slug}/versions")['versions'], $key, 'number');
    }

    // Fails without: the called flows left out of both sides, and a global a host named with their prefix kept in
    public function test_the_list_tells_a_changed_component_from_a_newer_version_of_a_called_flow(): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->version('flow:stray', '1');
        $this->customerNote();
        $this->thanks();
        $changed = fn (): array => [$this->listed('components_changed')[1], $this->listed('other_components_changed')[1]];
        $this->assertSame([false, false], $changed());

        $this->customerNote(['input' => []]);
        $this->assertSame([true, false], $changed());

        $registry->version('flow:stray', '2');
        $this->assertSame([true, true], $changed());

        // A version whose node type is gone.
        $this->thanks(looks: fn () => null);
        $this->app->forgetInstance(Registry::class);
        $this->assertNull($this->listed('other_components_changed')[2]);
    }

    /** The call `paid-order-thanks` makes by its node `note`, as a read tells it. */
    private function row(?Version $version, ?Version $active, bool $behind = false, bool $stored = true): array
    {
        $named = fn (?Version $version): ?array => $version === null ? null : ['number' => $version->number, 'hash' => $version->hash];

        return [
            'node' => 'note',
            'flow' => $stored ? ['slug' => 'customer-note', 'name' => 'Customer-note'] : null,
            'version' => $named($version),
            'active' => $named($active),
            'behind' => $behind,
        ];
    }

    // Fails without: `calls` in the list, with the version pinned, the one active now, and null for what is no longer stored
    public function test_the_list_says_which_version_of_a_flow_each_version_calls_and_which_is_active_there(): void
    {
        $this->activated('paid-order-thanks', [['id' => 'start', 'type' => 'trigger.manual']], []);
        $first = $this->customerNote();
        $this->thanks();
        $second = $this->customerNote(['input' => []]);
        $this->thanks();

        $this->assertSame([3 => [$this->row($second, $second)], 2 => [$this->row($first, $second, true)], 1 => []], $this->listed('calls'));

        // Past the model, which keeps a version that is called.
        Version::query()->whereKey($first->getKey())->delete();
        $this->assertSame([$this->row(null, $second, true)], $this->listed('calls')[2]);

        Flow::query()->where('slug', 'customer-note')->delete();
        $this->assertSame([$this->row(null, null, stored: false)], $this->listed('calls')[3]);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> how a called flow starts, and what `takes` says of it */
    public static function starts(): array
    {
        $name = ['name' => 'name', 'type' => 'string'];

        return [
            'named fields' => ['trigger.manual', ['input' => [$name]], ['fields' => [$name]]],
            'no field' => ['trigger.manual', [], []],
            'a chat' => ['trigger.chat', [], []],
            'a record' => ['trigger.record', ['record' => 'orders', 'on' => ['created']], ['source' => 'orders', 'on' => ['created'], 'named' => [['name' => 'id', 'type' => 'integer', 'list' => false]]]],
        ];
    }

    // Fails without: `calls` of one version, with what the version pinned takes; the list, which reads none of it
    #[DataProvider('starts')]
    public function test_a_version_says_what_the_version_it_calls_takes(string $trigger, array $config, array $takes): void
    {
        $this->app->make(Registry::class)->record('orders', Order::class, ['id' => 'integer']);
        $pinned = $this->customerNote($config, trigger: $trigger);
        $caller = $this->thanks();
        $active = $this->customerNote(['input' => [['name' => 'order', 'type' => 'integer']]]);

        $call = $this->read("versions/{$caller->getKey()}")['version']['calls'];

        $takes += ['version' => 1, 'trigger' => $trigger, 'source' => null, 'on' => [], 'named' => [], 'fields' => null];
        $this->assertEquals([$this->row($pinned, $active, true) + ['takes' => $takes]], $call);
        $this->assertSame([$this->row($pinned, $active, true)], $this->listed('calls')[1]);
    }

    // Fails without: `takes` null where the version pinned is no longer stored, and no call of a version that has no such node
    public function test_a_version_says_nothing_of_what_a_version_no_longer_stored_takes(): void
    {
        $note = $this->customerNote();
        $caller = $this->thanks();
        $this->assertSame([], $this->read("versions/{$note->getKey()}")['version']['calls']);

        Flow::query()->where('slug', 'customer-note')->delete();

        $this->assertSame([$this->row(null, null, stored: false) + ['takes' => null]], $this->read("versions/{$caller->getKey()}")['version']['calls']);
    }

    // Fails without: `called_approvals`, the approval nodes of the versions called, each with its flow
    public function test_a_version_names_the_approval_nodes_of_the_versions_it_calls(): void
    {
        $this->asks();
        $caller = $this->thanks();
        $approvals = fn (Version $version): array => $this->read("versions/{$version->getKey()}")['version']['called_approvals'];

        $this->assertSame([['node' => 'ask', 'flow' => ['slug' => 'customer-note', 'name' => 'Customer-note']]], $approvals($caller));
        $this->assertSame([], $approvals(Flow::query()->where('slug', 'customer-note')->sole()->activeVersion));
    }

    /** A run of `paid-order-thanks` that waits for the run it called, and that run, which waits for a person. */
    private function waitingForTheCalled(): array
    {
        config(['plexus.queue.connection' => 'database']);
        $this->asks();
        $this->thanks();
        $caller = $this->thank();

        return [$caller, $this->calledBy($caller)];
    }

    /** What a page shows of a run of `customer-note`, version 1, that was called. */
    private function called(Run $run, ?array $wait = null, bool $model = false, ?string $answer = null): array
    {
        $run = $run->fresh();

        return [
            'id' => $run->getKey(), 'stored' => true, 'flow' => ['slug' => 'customer-note', 'name' => 'Customer-note'], 'version' => 1,
            'status' => $run->status, 'failure' => $run->failure, 'duration_ms' => $run->duration_ms,
            'cost_usd' => $run->cost_usd === null ? null : (float) $run->cost_usd, 'called_model' => $model, 'wait' => $wait, 'answer' => $answer,
        ];
    }

    // Fails without: `run` of a wait for a run, in the list of runs, on the run's page and in the list of what waits
    public function test_a_wait_for_a_run_shows_that_run_and_what_it_waits_for(): void
    {
        $this->freezeSecond();
        [$caller, $called] = $this->waitingForTheCalled();
        Run::query()->whereKey($called->getKey())->update(['cost_usd' => 0.25, 'duration_ms' => 1200]);
        $shown = $this->called($called, ['kind' => 'person', 'due_at' => now()->addDays(3)->utc()->toIso8601String()]);

        $listed = array_map(fn (array $run) => $run['wait']['run'], $this->read('runs')['runs']);
        $page = $this->read("runs/{$caller->getKey()}")['run'];
        $waits = array_column($this->read('waits')['waits'], null, 'run_id');

        $this->assertEquals([null, $shown], $listed);
        $this->assertEquals([$shown, $shown], [$page['wait']['run'], $page['waits'][0]['run']]);
        $this->assertEquals([$shown, null, null], [$waits[$caller->getKey()]['run'], $waits[$caller->getKey()]['shown'], $waits[$caller->getKey()]['question']]);
        $this->assertSame([null, 'Dear Ann.'], [$waits[$called->getKey()]['run'], $waits[$called->getKey()]['shown']]);
        $this->assertNull($page['waits'][0]['shown']);
    }

    // Fails without: a run that is no longer stored said to be so by its id
    public function test_a_wait_for_a_run_that_is_no_longer_stored_says_so(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();
        Run::query()->whereKey($called->getKey())->delete();

        $this->assertSame([
            'id' => $called->getKey(), 'stored' => false, 'flow' => null, 'version' => null, 'status' => null, 'failure' => null,
            'duration_ms' => null, 'cost_usd' => null, 'called_model' => null, 'wait' => null, 'answer' => null,
        ], $this->read("runs/{$caller->getKey()}")['run']['wait']['run']);
    }

    // Fails without: the called runs of a page read together
    public function test_a_list_asks_no_more_for_many_runs_that_wait_for_a_run(): void
    {
        $this->waitingForTheCalled();
        // Asked of the schema once and remembered: not a query of the list.
        Run::countsFailedSteps();
        $asked = fn (string $address): int => count($this->statementsOf(fn () => $this->read($address)));
        $addresses = ['runs', 'waits'];
        $one = array_map($asked, $addresses);
        foreach (range(1, 3) as $ignored) {
            $this->thank();
        }

        $this->assertSame($one, array_map($asked, $addresses));
    }

    // Fails without: the called runs asked for only where a wait is one for a run
    public function test_a_page_with_no_wait_for_a_run_reads_no_called_run(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();
        $joined = fn (string $address): int => count(preg_grep('/from .plexus_runs. left join/', $this->statementsOf(fn () => $this->read($address))));

        $this->assertSame([1, 1, 1], array_map($joined, ['runs', "runs/{$caller->getKey()}", 'waits']));
        $this->assertSame([0, 0, 0], array_map($joined, ['runs?flow=customer-note', "runs/{$called->getKey()}", 'waits?flow=customer-note']));
    }

    // Fails without: `answer`, by which a called run that was answered is told from one that is played, until a job takes it on
    public function test_a_called_run_that_was_answered_says_so_until_a_job_takes_it_on(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();
        $shown = fn (): array => $this->read("runs/{$caller->getKey()}")['run']['wait']['run'];

        $called->waits()->update(['answer' => 'yes', 'answered_at' => now()]);
        $this->assertEquals($this->called($called, answer: 'yes'), $shown());

        $called->waits()->update(['resumed_at' => now()]);
        Run::query()->whereKey($called->getKey())->update(['status' => 'running']);
        $this->assertEquals($this->called($called), $shown());
    }

    // Fails without: the waits of the called runs asked for only where one of those runs waits
    public function test_a_called_run_that_does_not_wait_is_asked_for_no_wait(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();
        $asked = fn (): int => count(preg_grep('/from .plexus_waits. where .*.resumed_at. is null/', $this->statementsOf(fn () => $this->read("runs/{$caller->getKey()}"))));
        $this->assertSame(1, $asked());

        Run::query()->whereKey($called->getKey())->update(['status' => 'done']);

        $this->assertSame(0, $asked());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: ?Closure, 2: array<string, mixed>, 3: string, 4: ?string}> the called flow, then how its run ended */
    public static function endings(): array
    {
        $budget = ['budget' => ['day' => 0.1, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0], 'refused' => ['budget' => 'Come back tomorrow.']];

        return [
            'done' => [[], null, [], 'done', null],
            'failed' => [[], fn () => throw new \RuntimeException('No paper.'), [], 'failed', 'node'],
            'refused by a fence' => [[], fn () => new Outcome('out', ['text' => 'Dear Ann.'], new Usage('anthropic', 'm1', 100_000)), $budget, 'refused', 'budget'],
            'refused by its input' => [['input' => [['name' => 'order', 'type' => 'integer', 'required' => true]]], null, [], 'refused', 'input'],
        ];
    }

    // Fails without: `called` of a step that called a flow, whichever way the called run ended
    #[DataProvider('endings')]
    public function test_a_step_shows_the_run_it_called(array $config, ?Closure $does, array $settings, string $status, ?string $failure): void
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->customerNote($config, $does, $settings);
        $this->thanks($config === [] ? [] : ['order' => ['path' => 'input.order']]);
        // The first run spends what the called flow's budget lets it, where there is one.
        $settings === [] || $this->thank();
        $run = $this->thank(['order' => 'seven']);
        $called = $this->calledBy($run);

        $steps = $this->stepsOf($run);

        $this->assertSame([$status, $failure], [$called->status, $called->failure]);
        $this->assertEquals([$this->called($called), false], $steps['note']);
        $this->assertSame([null, false], $steps['start']);
    }

    // Fails without: `called_model`, by which a called run whose model has no price is told from one that called no model
    public function test_a_called_run_says_that_it_called_a_model(): void
    {
        $this->customerNote(does: fn () => new Outcome('out', ['text' => 'Dear Ann.'], new Usage('anthropic', 'unpriced', 10)));
        $this->thanks();
        $run = $this->thank();
        $called = $this->calledBy($run);

        $this->assertNull($called->cost_usd);
        $this->assertEquals([$this->called($called, model: true), false], $this->stepsOf($run)['note']);
    }

    // Fails without: the called run of a step that waits found by its wait, open or closed
    public function test_a_step_that_waits_shows_the_run_it_waits_for(): void
    {
        $this->freezeSecond();
        // The job that goes on is not played here, and there is no table for it.
        Bus::fake();
        [$caller, $called] = $this->waitingForTheCalled();

        $this->assertEquals([$this->called($called, ['kind' => 'person', 'due_at' => now()->addDays(3)->utc()->toIso8601String()]), false], $this->stepsOf($caller)['note']);

        $plexus = $this->app->make(Plexus::class);
        $plexus->stop($called, 'ada');
        $this->assertSame('ended', $caller->waits()->sole()->answer);
        $this->assertEquals([$this->called($called), false], $this->stepsOf($caller)['note']);

        $stopped = $this->thank();
        $plexus->stop($stopped, 'ada');
        $this->assertSame('stopped', $stopped->waits()->sole()->answer);
        $this->assertEquals([$this->called($this->calledBy($stopped)), false], $this->stepsOf($stopped)['note']);
    }

    // Fails without: `said`, true where the case answered in the place of the called flow
    public function test_a_step_says_that_the_case_answered(): void
    {
        $this->customerNote();
        $run = $this->app->make(Interpreter::class)->run($this->thanks(), [], trigger: 'evaluation', answers: new CaseAnswers([], ['note' => ['failed']]));

        $this->assertSame([null, true], $this->stepsOf($run)['note']);
    }

    // Fails without: the runs that the steps of a page called read together, and not asked for where no step called one
    public function test_a_runs_page_asks_once_for_all_the_runs_its_steps_called(): void
    {
        $this->customerNote();
        $asked = fn (Run $run): int => count($this->statementsOf(fn () => $this->read("runs/{$run->getKey()}")));
        $calling = function (int $times): Run {
            $calls = array_map(fn (int $call) => "call-{$call}", range(1, $times));
            $this->activated('caller', [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ...array_map(fn (string $call) => ['id' => $call, 'type' => 'subflow', 'config' => ['flow' => 'customer-note']], $calls),
            ], array_map(fn (string $from, string $to) => ['from' => $from, 'port' => 'out', 'to' => $to], ['start', ...array_slice($calls, 0, -1)], $calls));

            return $this->app->make(Plexus::class)->run('caller', []);
        };

        $one = $calling(1);
        // The first read of all asks the schema for the waits' table, and it is remembered.
        $asked($one);

        $this->assertSame($asked($one), $asked($calling(3)));
        $this->assertSame([], array_values(preg_grep('/from .plexus_runs. left join/', $this->statementsOf(fn () => $this->read("runs/{$this->calledBy($one)->getKey()}")))));
    }

    /** `called` and `said` of each step of the run's page, by its node. */
    private function stepsOf(Run $run): array
    {
        return array_map(fn (array $step) => [$step['called'], $step['said']], array_column($this->read("runs/{$run->getKey()}")['run']['steps'], null, 'node_id'));
    }

    // Fails without: `awaited_by`, asked of a run that a call started alone, and null once its caller goes on
    public function test_a_called_run_names_the_run_that_waits_for_it(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();
        $awaited = fn (Run $run): ?int => $this->read("runs/{$run->getKey()}")['run']['awaited_by'];

        $this->assertSame([null, $caller->getKey()], [$awaited($caller), $awaited($called)]);
        $asked = fn (Run $run): array => preg_grep('/plexus_waits.*.answer. is null.*limit 1/', $this->statementsOf(fn () => $awaited($run)));
        $this->assertSame([0, 1], [count($asked($caller)), count($asked($called))]);

        $caller->waits()->update(['answer' => 'ended']);
        $this->assertNull($awaited($called));
    }

    // Fails without: `calls` of what an evaluation or a replay would play, the version pinned and not the one active now
    public function test_an_estimate_names_the_versions_an_evaluation_would_call(): void
    {
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        $this->customerNote();
        $caller = $this->thanks();
        $evaluation = Evaluation::create([
            'flow_id' => $caller->flow_id, 'version_id' => $caller->getKey(), 'version_hash' => $caller->hash, 'cases_hash' => str_repeat('c', 64),
            'status' => 'error', 'runs' => 1, 'started_at' => now(), 'finished_at' => now(),
        ]);
        $pinned = $this->customerNote(['input' => [['name' => 'name', 'type' => 'string']]]);
        $estimates = fn (): array => [
            $this->read("versions/{$caller->getKey()}/evaluation-estimate")['calls'],
            $this->read("evaluations/{$evaluation->getKey()}/replay-estimate")['calls'],
        ];

        $call = ['node' => 'note', 'flow' => ['slug' => 'customer-note', 'name' => 'Customer-note'], 'version' => 1];
        $this->assertSame([[$call], [$call]], $estimates());

        Version::query()->where('flow_id', $pinned->flow_id)->where('number', 1)->delete();
        $this->assertSame([[], []], $estimates());
    }

    // Fails without: a version that calls no flow passed over before anything is read of flows or of versions
    public function test_a_version_that_calls_no_flow_costs_no_statement(): void
    {
        $plain = $this->customerNote();
        $calls = $this->app->make(CallsResource::class);

        $this->assertSame([], $this->statementsOf(function () use ($plain, $calls) {
            $this->assertSame([[], [], [], []], [$calls->of($plain, true), $calls->played($plain), $calls->approvals($plain), $calls->drafted($plain->graph, [])]);
        }));
    }
}
