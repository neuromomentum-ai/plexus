<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;

/** "Run version N": a version that is not the active one run once on the queue, as a draft's run from the editor. */
class DraftRunEndpointTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;

    private const VERSION_REFUSED = 'version must be the number of a version of this flow.';

    /** The node of {@see draft()} that the active version has not. */
    private string $onlyInTheDraft = 'first_look';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('plexus.queue.connection', 'database');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('runPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->fake($this->answer('Yes.'));
        $this->scheduled([], [], 'trigger.manual');
    }

    /** A second version of `decide`, not active, that looks at the input before it decides. */
    private function draft(): Version
    {
        $graph = $this->version->graph;
        $graph['nodes'][] = ['id' => $this->onlyInTheDraft, 'type' => 'condition', 'config' => ['cases' => [
            ['port' => 'never', 'path' => 'input.text', 'equals' => 'never'],
        ]]];
        $graph['edges'] = array_values(array_filter($graph['edges'], fn (array $edge) => $edge['from'] !== 'start'));
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => $this->onlyInTheDraft];
        $graph['edges'][] = ['from' => $this->onlyInTheDraft, 'port' => 'never', 'to' => 'declined'];
        $graph['edges'][] = ['from' => $this->onlyInTheDraft, 'port' => 'else', 'to' => 'decide'];

        return Version::draft($this->flow, Graph::fromArray($graph, $this->app->make(Registry::class)), $this->version->knowledge);
    }

    private function send(string $body, array $headers = []): TestResponse
    {
        return $this->call('POST', '/plexus/api/flows/decide/runs', [], [], [], $headers + ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    /** A press of "Run version N". */
    private function press(Version $version, array $headers = []): TestResponse
    {
        return $this->send('{"input":{"text":"Hello"},"version":'.$version->number.'}', $headers);
    }

    /** @return array{0: int, 1: ?string} */
    private function said(TestResponse $response): array
    {
        return [$response->getStatusCode(), $response->json('message')];
    }

    private function read(Version $version): TestResponse
    {
        return $this->getJson("/plexus/api/versions/{$version->getKey()}/run");
    }

    private function assertNothingAsked(int $stored = 0): void
    {
        $this->assertSame($stored, Run::query()->count());
        Queue::assertNothingPushed();
    }

    // Fails without: the gate runPlexus asked before a version's run is read or asked for.
    public function test_one_without_the_gate_is_refused_and_nothing_is_stored_or_queued(): void
    {
        Gate::define('runPlexus', fn (?Authenticatable $user) => false);
        $draft = $this->draft();

        $this->press($draft)->assertStatus(403);
        $this->read($draft)->assertStatus(403);
        $this->assertFalse($this->getJson("/plexus/api/versions/{$draft->getKey()}")->assertOk()->json('version.can.run'));
        $this->assertNothingAsked();
    }

    // Fails without: the read of a version's run naming nobody where the actor's resolver throws, as the flow's page does.
    public function test_a_read_answers_where_the_actors_resolver_throws(): void
    {
        $draft = $this->draft();
        $this->app->make(Plexus::class)->actor(fn () => throw new \RuntimeException('nobody'));

        $this->read($draft)->assertOk()->assertJsonPath('refusal', null);
    }

    // Fails without: the version named in the request played as a draft, credited to the editor.
    public function test_a_drafts_run_is_asked_for_as_draft_credited_to_who_pressed(): void
    {
        $draft = $this->draft();

        $answer = $this->press($draft)->assertStatus(202);

        $run = Run::query()->sole();
        $this->assertSame(['run' => $run->getKey(), 'status' => 'queued'], $answer->json());
        $this->assertSame(['draft', 'editor:ada@example.com', $draft->getKey()], [$run->triggered_by, $run->caller, $run->version_id]);
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: the active version named by its number read as a run of "Run now".
    public function test_the_active_version_named_is_a_run_of_run_now(): void
    {
        $this->press($this->version)->assertStatus(202);

        $run = Run::query()->sole();
        $this->assertSame(['manual', 'dashboard:ada@example.com', $this->version->getKey()], [$run->triggered_by, $run->caller, $run->version_id]);
    }

    // Fails without: a draft offered on a flow with no active version, whose own refusal stays the active version's.
    public function test_a_flow_with_no_active_version_runs_a_draft(): void
    {
        $draft = $this->draft();
        $this->flow->forceFill(['active_version_id' => null])->save();

        $this->assertSame([409, RunNow::INACTIVE], $this->said($this->send('{"input":{"text":"Hello"}}')));
        $this->assertNothingAsked();
        $this->assertNull($this->read($draft)->assertOk()->json('refusal'));
        $this->press($draft)->assertStatus(202);
    }

    // Fails without: the job playing the version its row names, with no new column.
    public function test_the_job_plays_the_drafts_own_graph(): void
    {
        $draft = $this->draft();
        $id = $this->press($draft)->json('run');

        $this->app->make(QueuedRuns::class)->play($id, time(), 270);

        $run = Run::query()->findOrFail($id);
        $this->assertSame([$draft->getKey(), 'draft', 'done'], [$run->version_id, $run->triggered_by, $run->status]);
        $this->assertContains($this->onlyInTheDraft, $run->steps()->pluck('node_id')->all());
    }

    // Fails without: a version read from the body as a whole number of a version of this flow, and nothing else.
    public function test_what_is_no_number_of_a_version_of_this_flow_is_refused(): void
    {
        $this->draft();
        // A version of another flow, by a number that `decide` has not.
        $other = $this->scheduled([], [], 'trigger.manual', 'other');
        foreach (['topic', 'order'] as $name) {
            $this->withInput($other, [['name' => $name, 'type' => 'string', 'required' => false]]);
        }
        $this->assertSame(3, $other->versions()->max('number'));

        foreach (['9', '3', '2147483648', '"2"', '0', '-1', '1.5', 'null', 'true', '[2]'] as $given) {
            $answer = $this->send('{"input":{"text":"Hello"},"version":'.$given.'}')->assertStatus(422);

            $this->assertSame(
                ['message' => self::VERSION_REFUSED, 'problems' => ['version' => [self::VERSION_REFUSED]]],
                $answer->json(),
                $given,
            );
        }
        $this->assertNothingAsked();
    }

    // Fails without: a version this application cannot run refused at the read and at the press.
    public function test_a_version_this_application_cannot_run_is_refused(): void
    {
        $draft = $this->draft();
        $graph = $draft->graph;
        $graph['nodes'][1]['type'] = 'gone';

        foreach ([$graph, 'no object'] as $stored) {
            Version::query()->whereKey($draft->getKey())->update(['graph' => json_encode($stored)]);

            $read = $this->read($draft)->assertOk();
            $this->assertSame([RunNow::UNREADABLE, 'unreadable', null], [$read->json('refusal'), $read->json('reason'), $read->json('calls_model')]);
            $pressed = $this->press($draft);
            $this->assertSame([409, RunNow::UNREADABLE, 'unreadable'], [...$this->said($pressed), $pressed->json('reason')]);
        }
        $this->assertNothingAsked();
    }

    // Fails without: the active version read as "Run now" reads it, though this application cannot run it.
    public function test_the_active_version_is_not_refused_as_a_draft_is(): void
    {
        $graph = $this->version->graph;
        $graph['nodes'][1]['type'] = 'gone';
        Version::query()->whereKey($this->version->getKey())->update(['graph' => json_encode($graph)]);

        $read = $this->read($this->version)->assertOk();
        $this->assertSame([null, null], [$read->json('reason'), $read->json('calls_model')]);
    }

    // Fails without: the input checked against the version that is run.
    public function test_the_input_is_checked_against_the_drafts_fields(): void
    {
        $active = $this->version;
        $draft = $this->withInput($this->flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);
        $this->flow->update(['active_version_id' => $active->getKey()]);

        $this->assertSame([422, 'The input does not fit what the flow takes.'], $this->said($this->press($draft)));
        $this->assertNothingAsked();
        $this->assertSame(['order'], array_column($this->read($draft)->assertOk()->json('takes.fields'), 'name'));

        // And not against the active version's, which asks for what this one does not take.
        $this->flow->update(['active_version_id' => $draft->getKey()]);
        $this->press($active)->assertStatus(202);
    }

    // Fails without: a draft's cost counted by the budget's fence, as any run's.
    public function test_a_budget_a_drafts_run_has_spent_refuses_the_next_draft_and_run_now(): void
    {
        $draft = $this->draft();
        $this->flow->update(['settings' => ['budget' => ['day' => 1, 'month' => 10, 'usd_rate' => 1, 'currency' => 'USD']]]);
        $run = $this->queued(['status' => 'done', 'triggered_by' => 'draft', 'caller' => 'editor:ada@example.com', 'started_at' => now('UTC')]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => '1.50', 'started_at' => now('UTC')]);

        $this->assertSame([503, "The flow's budget is spent."], $this->said($this->press($draft)));
        $this->assertSame([503, "The flow's budget is spent."], $this->said($this->send('{"input":{"text":"Hello"}}')));
        $this->assertNothingAsked(1);
    }

    // Fails without: the fences asked with the draft's version and the editor's caller.
    public function test_the_fences_are_asked_about_the_draft_for_the_editor(): void
    {
        $draft = $this->draft();
        $fences = new class($this->app->make(Registry::class), $this->app->make(Breaker::class)) extends Fences
        {
            /** @var list<array{int, ?string}> */
            public array $asked = [];

            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                $this->asked[] = [$version->getKey(), $caller];

                return new Refusal('resting', 'Resting for a while.');
            }
        };
        $this->app->instance(Fences::class, $fences);

        $this->assertSame('resting', $this->read($draft)->assertOk()->json('reason'));
        $this->assertSame([503, 'Resting for a while.'], $this->said($this->press($draft)));

        $asked = [$draft->getKey(), 'editor:ada@example.com'];
        $this->assertSame([$asked, $asked], $fences->asked);
        $this->assertNothingAsked();
    }

    // Fails without: the key of a press sent again finding the draft's run.
    public function test_two_presses_with_one_key_ask_for_one_drafts_run(): void
    {
        $draft = $this->draft();

        $first = $this->press($draft, ['HTTP_IDEMPOTENCY_KEY' => 'one'])->assertStatus(202)->json('run');
        $this->assertSame($first, $this->press($draft, ['HTTP_IDEMPOTENCY_KEY' => 'one'])->assertStatus(200)->json('run'));

        $this->assertSame(['draft'], Run::query()->pluck('triggered_by')->all());
    }
}
