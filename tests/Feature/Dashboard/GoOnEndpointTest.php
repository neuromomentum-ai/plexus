<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\WithoutHaltsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A run sent on over the dashboard's API: who may, and what each answer says. */
class GoOnEndpointTest extends TestCase
{
    use EndedRuns;
    use RefreshDatabase;
    use WithoutHaltsMigration;

    private const FORBIDDEN = ['message' => 'You are not allowed to let this run go on.', 'reason' => 'ability'];

    private const NO_QUEUE = "Nothing can be run from here: this host's queue would play the run inside the request.";

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database']);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->may('runPlexus', 'approvePlexus');
    }

    /** Gives the reader these of the two abilities a press asks, and not the other. */
    private function may(string ...$abilities): void
    {
        foreach (['runPlexus', 'approvePlexus'] as $ability) {
            Gate::define($ability, fn (?Authenticatable $user) => in_array($ability, $abilities, true));
        }
    }

    private function press(Run|int|string $run)
    {
        return $this->postJson('/plexus/api/runs/'.($run instanceof Run ? $run->getKey() : $run).'/go-on', []);
    }

    /** Every row a going on could write. */
    private function rows(): array
    {
        return array_map(
            fn (string $model) => $model::query()->orderBy('id')->get()->map->getRawOriginal()->all(),
            [Run::class, Step::class, Wait::class, Halt::class],
        );
    }

    /** @return array<string, array{0: string}> */
    public static function bothKinds(): array
    {
        return ['a failed run' => ['aStepFails'], 'a stopped run' => ['stopped']];
    }

    // Fails without: the route, runPlexus asked of a failed run, and the run answered as its page reads it.
    public function test_the_route_sends_a_failed_run_on_for_one_who_may_run(): void
    {
        $run = $this->aStepFails();
        Queue::fake();
        $this->may('approvePlexus');
        $before = $this->rows();

        $this->press($run)->assertForbidden()->assertExactJson(self::FORBIDDEN);
        $this->assertSame($before, $this->rows());

        $this->may('runPlexus');
        $response = $this->press($run)->assertOk();

        $this->assertSame([$run->getKey(), 'queued'], [$response->json('run.id'), $response->json('run.status')]);
        $this->assertSame(['approve' => false, 'goOn' => true, 'case' => false], $response->json('can'));
        $this->assertSame('dashboard:ada@example.com', Halt::sole()->by);
        Queue::assertPushed(GoOnRun::class, 1);
    }

    // Fails without: approvePlexus asked of a stopped run, which goes back to wait.
    public function test_the_route_sends_a_stopped_run_back_for_one_who_may_approve(): void
    {
        $run = $this->stopped();
        Queue::fake();
        $this->may('runPlexus');
        $before = $this->rows();

        $this->press($run)->assertForbidden()->assertExactJson(self::FORBIDDEN);
        $this->assertSame($before, $this->rows());

        $this->may('approvePlexus');
        $response = $this->press($run)->assertOk();

        $this->assertSame(['waiting', true], [$response->json('run.status'), $response->json('can.approve')]);
    }

    // Fails without: the 409 with the refusal's sentence and code, and the 404 for no run.
    public function test_the_route_says_why_a_run_cannot_go_on(): void
    {
        Queue::fake();
        $run = $this->atTheLimitOfSteps();
        $before = $this->rows();

        $this->press($run)->assertStatus(409)->assertExactJson([
            'message' => 'This run reached the limit of 2 steps. Raise the limit in Settings and it can go on.',
            'reason' => 'limit',
        ]);
        $this->assertSame($before, $this->rows());

        $run->update(['status' => 'done', 'failure' => null]);
        $this->press($run)->assertStatus(409)->assertExactJson(['message' => 'Only a run that failed or was stopped can go on.', 'reason' => 'not_failed']);

        foreach ([999999, 'abc', str_repeat('9', 19)] as $id) {
            $this->press($id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
        Queue::assertNothingPushed();
    }

    // Fails without: the 404 of a host whose database keeps no state to go on from.
    public function test_a_host_that_has_not_migrated_has_no_such_route(): void
    {
        $this->withoutHaltsMigration(function () {
            $run = $this->aStepFails();

            $this->press($run)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        });
    }

    // Fails without: a fence's refusal answered in Refusal::answer()'s words, status and code.
    public function test_the_route_says_a_fences_refusal_with_its_code(): void
    {
        Queue::fake();
        $run = $this->aStepFails();
        $run->flow->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]]);
        $run->steps()->where('node_id', 'start')->update(['cost_usd' => 2.0]);
        $before = $this->rows();

        $this->press($run)->assertStatus(503)->assertExactJson(['message' => "The flow's budget is spent.", 'reason' => 'budget']);
        $this->assertSame($before, $this->rows());

        $run->update(['caller' => 'a']);
        $run->replicate()->fill(['status' => 'done', 'failure' => null])->save();
        $run->flow->update(['settings' => ['limits' => [['name' => 'one', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]], 'refused' => ['rate' => 'Slow down.']]]);

        $this->press($run)->assertStatus(429)->assertExactJson(['message' => 'Slow down.', 'reason' => 'rate']);
        Queue::assertNothingPushed();
    }

    // Fails without: the page's own sentence for a run sent on whose minutes have passed
    public function test_the_page_of_a_run_sent_on_says_it_did_not_go_on_once_its_minutes_pass(): void
    {
        Queue::fake();
        $run = $this->aStepFails();
        $this->press($run)->assertOk();
        $this->travel(20)->minutes();

        $read = $this->getJson("/plexus/api/runs/{$run->getKey()}")->assertOk();

        $this->assertSame('The run waited on the queue for more than 15 minutes and did not go on.', $read->json('run.expired_error'));
    }

    // Fails without: the host's reason and the queue answered 503 ahead of the fences.
    #[DataProvider('bothKinds')]
    public function test_the_host_that_cannot_queue_is_asked_first(string $ending): void
    {
        Queue::fake();
        $run = $this->$ending();
        // A spent budget, which a fence would refuse a failed run for.
        $run->flow->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]]);
        $run->steps()->where('node_id', 'start')->update(['cost_usd' => 2.0]);
        $before = $this->rows();

        config(['plexus.queue.connection' => 'sync']);
        $this->press($run)->assertStatus(503)->assertExactJson(['message' => self::NO_QUEUE, 'reason' => 'queue']);

        $this->app->make(Plexus::class)->unableToQueue(fn () => 'No worker runs here.');
        $this->press($run)->assertStatus(503)->assertExactJson(['message' => 'No worker runs here.', 'reason' => 'host']);

        $this->assertSame($before, $this->rows());
        Queue::assertNothingPushed();
    }

    // Fails without: the host's closure asked outside what answers a fault of the asking.
    public function test_a_host_closure_that_throws_is_let_out(): void
    {
        Exceptions::fake();
        $run = $this->aStepFails();
        $this->app->make(Plexus::class)->unableToQueue(fn () => throw new \RuntimeException('down'));

        $response = $this->press($run)->assertStatus(500);

        $this->assertNull($response->json('reason'));
        $this->assertSame('failed', $run->fresh()->status);
    }

    // Fails without: the second press told that the run has gone on, with no second job or wait.
    #[DataProvider('bothKinds')]
    public function test_a_second_press_is_told_so(string $ending): void
    {
        $run = $this->$ending();
        Queue::fake();
        $this->press($run)->assertOk();
        $before = $this->rows();

        $this->press($run)->assertStatus(409)->assertExactJson(['message' => 'This run has already gone on.', 'reason' => 'already']);

        $this->assertSame($before, $this->rows());
        Queue::assertPushed(GoOnRun::class, $ending === 'aStepFails' ? 1 : 0);
        Queue::assertNotPushed(ResumeRun::class);
    }

    // Fails without: a queue that does not take the job answered in the package's words, its own reported.
    public function test_a_job_the_queue_does_not_take_is_answered_as_not_asked_for(): void
    {
        $run = $this->aStepFails();
        Exceptions::fake();
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new \RuntimeException('redis at 10.0.0.1 is down'));

        $this->press($run)->assertStatus(500)->assertExactJson(['message' => 'The run could not be asked for.', 'reason' => 'fault']);

        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'redis at 10.0.0.1 is down');
    }
}
