<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Jobs\PlayEvaluation;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\Support\HoldsAToolGone;
use NeuroMomentum\Plexus\Tests\Support\RecordedLock;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A start or a replay of an evaluation under a month's ceiling reads what is left once it holds the ceiling's lock. */
class EvaluatingUnderTheCeilingTest extends TestCase
{
    use HoldsAToolGone;
    use RefreshDatabase;

    private const CASES = ['declining-1', 'declining-2', 'answering-1', 'answering-2'];

    private RecordedLock $lock;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('queue.connections.later', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
        $app['config']->set('queue.default', 'later');
        $app['config']->set('plexus.prices', ['m1' => ['input' => 1, 'output' => 1]]);
        $app['config']->set('plexus.evaluations.monthly_limit_usd', 10);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(Registry::class)->version('engine', '0.1.0');
        $this->travelTo('2026-11-28 12:00:00');
        Queue::fake();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        $this->lock = new RecordedLock;
        $this->app->instance(Lock::class, $this->lock);
    }

    private function version(string $slug = 'decide'): Version
    {
        $plexus = $this->app->make(Plexus::class);
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow']['slug'] = $slug;
        $file['version']['graph']['nodes'][1]['config'] += ['provider' => 'anthropic', 'model' => 'm1'];
        $version = $plexus->import($file);
        $plexus->cases($slug, ['runs' => 5] + json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true));

        return $version->fresh();
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function evaluation(Version $version, string $cost, int $results, array $change = []): Evaluation
    {
        $evaluation = Evaluation::create($change + [
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'version_hash' => $version->hash,
            'cases_hash' => Flow::find($version->flow_id)->cases_hash,
            'status' => 'passed',
            'turn' => 0,
            'runs' => 5,
            'cost_usd' => $cost,
            'started_at' => '2026-11-28 09:00:00',
            'finished_at' => '2026-11-28 10:00:00',
        ]);
        for ($play = 0; $play < $results; $play++) {
            $evaluation->results()->create([
                'case_id' => self::CASES[$play % 4], 'group' => 'g', 'run_index' => intdiv($play, 4) + 1, 'result' => 'pass',
            ]);
        }

        return $evaluation;
    }

    /** What another asking stores while this one waits: an evaluation of the version, being played, with a limit of 6. */
    private function runningWithALimitOfSix(Version $version): void
    {
        $this->lock->meanwhile = fn () => $this->evaluation($version, '0', 0, [
            'status' => 'running', 'finished_at' => null, 'started_at' => '2026-11-28 11:55:00', 'limit_usd' => '6',
        ]);
    }

    private function start(Version $version, array $body)
    {
        return $this->call('POST', "/plexus/api/versions/{$version->getKey()}/evaluations", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode((object) $body));
    }

    private function replay(Evaluation $evaluation, array $body)
    {
        return $this->call('POST', "/plexus/api/evaluations/{$evaluation->getKey()}/replay", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode((object) $body));
    }

    // Fails without: the call of passesTheCeiling() in alone() (201, and two evaluations hold 13.00 of 10.00).
    public function test_a_start_another_one_held_the_ceiling_against_while_it_waited_is_refused_with_the_figures_read_under_the_lock(): void
    {
        $version = $this->version();
        $other = $this->version('decide-two');
        $this->runningWithALimitOfSix($other);

        $this->start($version, ['limit' => '7.00'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 7.00 USD would pass the month's ceiling: 4.00 USD is left of 10.00 USD."]);

        $this->assertSame(0, Evaluation::where('version_id', $version->getKey())->count());
        Queue::assertNothingPushed();
    }

    // Fails without: the call of passesTheCeiling() in alone().
    public function test_a_replay_another_one_held_the_ceiling_against_is_refused_by_what_it_may_still_spend(): void
    {
        $version = $this->version();
        $other = $this->version('decide-two');
        $failed = $this->evaluation($version, '1.10', 8, ['status' => 'error', 'ended_because' => 'It stopped on an error: down.']);
        $failed->results()->create(['case_id' => 'declining-1', 'group' => 'g', 'run_index' => 3, 'result' => 'error']);
        $turn = $failed->fresh()->turn;
        $this->runningWithALimitOfSix($other);

        // 1.10 is spent and 7.00 asked, so 5.90 more is asked of the 2.90 left of 10.00 after this month's 1.10 and the other's 6.00.
        $this->replay($failed, ['limit' => '7.00'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 7.00 USD would pass the month's ceiling: 2.90 USD is left of 10.00 USD."]);

        $this->assertSame('error', $failed->fresh()->status);
        $this->assertSame($turn, $failed->fresh()->turn);
        Queue::assertNothingPushed();
    }

    // Fails without: the hold in start() (no take).
    public function test_a_start_within_the_ceiling_is_opened_under_its_lock_and_queued_after_it(): void
    {
        $version = $this->version();
        $level = DB::connection()->transactionLevel();
        $this->lock->whenLetGo = function () {
            $this->lock->events[] = 'pushed: '.count(Queue::pushed(PlayEvaluation::class));
            $this->lock->events[] = 'transaction level: '.DB::connection()->transactionLevel();
        };

        $this->start($version, ['limit' => '2.00'])->assertCreated();

        $this->assertSame(['take evaluations', 'pushed: 0', 'transaction level: '.$level, 'let go evaluations'], $this->lock->events);
        Queue::assertPushed(PlayEvaluation::class, 1);
    }

    // Fails without: the condition on Spending::ceiling() in underTheCeiling().
    public function test_with_no_ceiling_no_lock_is_asked(): void
    {
        config(['plexus.evaluations.monthly_limit_usd' => null]);
        $version = $this->version();

        $this->start($version, ['limit' => '2.00'])->assertCreated();

        $this->assertSame([], $this->lock->events);
    }
}
