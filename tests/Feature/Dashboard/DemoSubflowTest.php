<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/**
 * The demo's flow `paid-order-thanks` calling `customer-note`, with the callers beside it and a run for each way a call
 * ends: what the browser tests of the node `subflow` (resources/dashboard/e2e/subflow.spec.ts) stand on.
 */
class DemoSubflowTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(DemoServiceProvider::class);
        config(['demo.subflow' => true]);
        $this->seed(DemoSeeder::class);
        // The served demo plays its runs on a worker's queue; Testbench's own plays them where they are asked for.
        config(['plexus.queue.connection' => 'database']);
        foreach (['viewPlexus', 'editPlexus', 'activatePlexus', 'evaluatePlexus', 'approvePlexus'] as $ability) {
            Gate::define($ability, fn (?Authenticatable $user) => true);
        }
    }

    /** What the address answers, read as the next request reads it. */
    private function read(string $address): array
    {
        $this->app->forgetScopedInstances();

        return $this->getJson("/plexus/api/{$address}")->assertOk()->json();
    }

    /** @return array<int, array<string, mixed>> the versions of the flow, by number, the first first */
    private function versions(string $slug): array
    {
        $versions = array_column($this->read("flows/{$slug}/versions")['versions'], null, 'number');
        ksort($versions);

        return $versions;
    }

    /** @return array<int, array{0: string, 1: ?int}> the state of each version and the version of `customer-note` it calls */
    private function pins(string $slug): array
    {
        return array_map(fn (array $version) => [$version['state'], $version['calls'][0]['version']['number'] ?? null], $this->versions($slug));
    }

    /**
     * The one run of `paid-order-thanks` whose node `note` left by $port for the order $order, as its page reads it; $port
     * null for the one that waits there.
     *
     * @return array<string, mixed>
     */
    private function thanked(int|string $order, ?string $port): array
    {
        $found = [];
        foreach ($this->read('runs?flow=paid-order-thanks&triggered_by=record')['runs'] as $row) {
            $run = $this->read("runs/{$row['id']}")['run'];
            if (($run['steps'][1]['node_id'] ?? null) === 'note' && $run['input']['fields']['id'] === $order && $run['steps'][1]['port'] === $port) {
                $found[] = $run;
            }
        }
        $this->assertCount(1, $found);

        return $found[0];
    }

    /** @return array<string, mixed> the run its step `note` called, as its page reads it */
    private function calledBy(array $caller): array
    {
        return $this->read("runs/{$caller['steps'][1]['called']['id']}")['run'];
    }

    /** @return list<array{0: string, 1: ?string}> each step's node and the port it left by */
    private function route(array $run): array
    {
        return array_map(fn (array $step) => [$step['node_id'], $step['port']], $run['steps']);
    }

    // Fails without: the later versions of the two flows, each caller drafted while the version it calls was the active one.
    public function test_each_version_calls_the_one_that_was_active_when_it_was_drafted(): void
    {
        $this->assertSame([1 => ['retired', null], 2 => ['retired', 3], 3 => ['active', 4], 4 => ['draft', 5]], $this->pins('paid-order-thanks'));

        $notes = $this->versions('customer-note');
        $this->assertSame(['retired', 'retired', 'retired', 'retired', 'active'], array_column($notes, 'state'));
        $this->assertSame([4], array_keys(array_filter($notes, fn (array $version) => $version['passed_at'] !== null)));
    }

    // Fails without: the two other flows whose versions call `customer-note`, one of them passed and overtaken by its version 5.
    public function test_four_versions_of_three_other_flows_call_the_note(): void
    {
        $callers = $this->read('flows/customer-note/versions')['callers'];

        $this->assertSame([4, 3], [$callers['versions'], $callers['flows']]);
        $this->assertSame([
            ['Order follow-up', 6, 'active', 4], ['Order follow-up', 7, 'passed', 4], ['Paid order, thanks', 3, 'active', 4], ['Restock', 2, 'active', 3],
        ], collect($callers['shown'])->map(fn (array $caller) => [$caller['flow']['name'], $caller['number'], $caller['state'], $caller['calls']])
            ->sortBy(fn (array $caller) => $caller[0].$caller[1])->values()->all());
    }

    // Fails without: the fields that `customer-note` names in the version called, and what the calling node gives each of them.
    public function test_the_called_version_names_three_fields_and_is_given_them(): void
    {
        $version = $this->read("versions/{$this->versions('paid-order-thanks')[3]['id']}")['version'];

        $this->assertSame(['order', 'tone', 'tags'], array_column($version['calls'][0]['takes']['fields'], 'name'));
        $note = collect($version['graph']['nodes'])->firstWhere('id', 'note');
        $this->assertEquals(['order' => ['path' => 'input.fields.id'], 'tone' => ['value' => 'warm']], array_intersect_key($note['config']['input'], ['order' => 1, 'tone' => 1]));
        $this->assertEqualsCanonicalizing([['out', 'thanks'], ['failed', 'sorry']], collect($version['graph']['edges'])->where('from', 'note')->map(fn (array $edge) => [$edge['port'], $edge['to']])->values()->all());
    }

    // Fails without: the pair that ended done, played by the engine and given times and costs written by hand.
    public function test_a_called_run_ended_done_and_its_caller_went_on(): void
    {
        $caller = $this->thanked(1042, 'out');
        $called = $this->calledBy($caller);

        $this->assertSame([['trigger', 'out'], ['note', 'out'], ['thanks', 'out'], ['reply', '']], $this->route($caller));
        $this->assertSame(['done', 3, 3920, '2026-12-13T11:02:00+00:00'], [$caller['status'], $caller['version']['number'], $caller['duration_ms'], $caller['started_at']]);
        $this->assertSame(['done', 4, 'subflow', 'flow:paid-order-thanks', 2310], [$called['status'], $called['version']['number'], $called['triggered_by'], $called['caller'], $called['duration_ms']]);
        $this->assertEquals(['order' => 1042, 'tone' => 'warm'], $caller['steps'][1]['input']['input']);
        $this->assertSame('Thank you, Rasa. Your order 1042 is on its way.', $caller['steps'][1]['output']['output']['note']);
        $this->assertSame([], $called['waits']);

        $chain = $this->read("runs/{$called['id']}")['chain'];
        $this->assertSame([$caller['id'], 2, 1, '0.0058', null], [$chain['first'], $chain['runs'], $chain['deepest'], $chain['spent_usd'], $chain['budget']]);
    }

    // Fails without: the called run that a provider failed, and the caller that went on by `failed` to its other ending.
    public function test_a_called_run_failed_and_its_caller_left_by_failed(): void
    {
        $caller = $this->thanked(1043, 'failed');
        $called = $this->calledBy($caller);

        $this->assertSame(['done', ['sorry', '']], [$caller['status'], $this->route($caller)[2]]);
        $this->assertSame(['failed', 'provider', 840, true], [$called['status'], $called['failure'], $called['duration_ms'], $called['called_model']]);
        $this->assertEqualsWithDelta(0.0002, (float) $called['cost_usd'], 1e-9);
    }

    // Fails without: the budget of `customer-note`, spent on that day, and the refused run its caller was answered with.
    public function test_the_called_flow_refused_a_call_when_its_budget_was_spent(): void
    {
        $caller = $this->thanked(1044, 'refused');
        $called = $this->calledBy($caller);

        $this->assertSame(['done', 2], [$caller['status'], count($caller['steps'])]);
        $this->assertSame(['refused', 'budget', []], [$called['status'], $called['failure'], $called['steps']]);
    }

    // Fails without: the call whose order is no whole number, refused with the sentence that names the field.
    public function test_a_call_was_refused_for_an_input_that_did_not_fit(): void
    {
        $caller = $this->thanked('A-1042', 'refused');

        $output = $caller['steps'][1]['output'];
        $this->assertSame(['input', 'order must be a whole number'], [$output['failure'], $output['error']]);
        $this->assertSame('refused', $this->calledBy($caller)['status']);
    }

    // Fails without: the queue connection the seeder sets while it plays the pair that waits; with none a run fails where it would wait.
    public function test_a_caller_waits_for_a_run_that_waits_for_a_person_and_a_yes_ends_both(): void
    {
        $caller = $this->thanked(1050, null);
        $called = $this->calledBy($caller);
        $this->assertSame(['waiting', 'run', $called['id']], [$caller['status'], $caller['waits'][0]['kind'], $caller['waits'][0]['run']['id']]);
        $this->assertSame(['waiting', 'person', $caller['id'], 'Send this note?', null], [$called['status'], $called['waits'][0]['kind'], $called['awaited_by'], $called['waits'][0]['question'], $called['late']]);

        Bus::fake([ResumeRun::class]);
        $this->postJson("/plexus/api/waits/{$called['waits'][0]['id']}/answer", ['answer' => 'yes'], ['X-Plexus-Demo-Name' => 'ada@example.com'])->assertOk();
        // The job of the called run hands over that of its caller as it ends.
        foreach ([$called, $caller] as $run) {
            $job = Bus::dispatched(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $run['waits'][0]['id'])->sole();
            $this->app->forgetScopedInstances();
            $this->app->call([$job, 'handle']);
        }

        $this->assertSame('done', $this->read("runs/{$called['id']}")['run']['status']);
        $ended = $this->read("runs/{$caller['id']}")['run'];
        $this->assertSame(['done', ['note', 'out'], ['reply', '']], [$ended['status'], $this->route($ended)[1], $this->route($ended)[3]]);
        // What was spent before the wait is kept as the runs go on.
        $this->assertEqualsWithDelta(0.0009, (float) $this->read("runs/{$called['id']}")['run']['cost_usd'], 1e-9);
    }

    // Fails without: the case that says how the calls of `note` end, sound against the checks of its set.
    public function test_a_case_says_what_the_called_flow_answers(): void
    {
        $cases = $this->read('flows/paid-order-thanks/cases');

        $this->assertSame([], $cases['problems']);
        $this->assertSame(['note' => ['refused', 'failed']], collect($cases['set']['cases'])->firstWhere('id', 'refund-refused')['subflows']);
    }
}
