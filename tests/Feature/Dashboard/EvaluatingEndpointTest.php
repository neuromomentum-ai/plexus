<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Checks;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Jobs\PlayEvaluation;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Tests\Support\HoldsAToolGone;
use NeuroMomentum\Plexus\Tests\Support\RecordsChecks;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\Support\ThrowsOnALaterRead;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Evaluating a version from the browser: what it would cost, and why it may not be started. */
class EvaluatingEndpointTest extends TestCase
{
    use HoldsAToolGone;
    use RecordsChecks;
    use RefreshDatabase;
    use TakesInput;

    private const CASES = ['declining-1', 'declining-2', 'answering-1', 'answering-2'];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        // A queue that runs a job later, elsewhere: a worker is there to play an evaluation.
        $app['config']->set('queue.connections.later', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
        $app['config']->set('queue.default', 'later');
        $app['config']->set('plexus.prices', ['m1' => ['input' => 1, 'output' => 1]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(Registry::class)->version('engine', '0.1.0');
        $this->travelTo('2026-11-28 12:00:00');
        // Nothing is played in these tests: a job pushed is only counted.
        Queue::fake();
    }

    private function open(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
    }

    /** The decide flow, its agent priced, with its four cases at five runs: twenty plays. */
    private function version(): Version
    {
        $plexus = $this->app->make(Plexus::class);
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config'] += ['provider' => 'anthropic', 'model' => 'm1'];
        $version = $plexus->import($file);
        $plexus->cases('decide', ['runs' => 5] + json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true));

        return $version->fresh();
    }

    /** The same flow under another slug: another flow, whose evaluations spend from the same month. */
    private function otherVersion(): Version
    {
        $plexus = $this->app->make(Plexus::class);
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow']['slug'] = 'decide-two';
        $file['version']['graph']['nodes'][1]['config'] += ['provider' => 'anthropic', 'model' => 'm1'];
        $version = $plexus->import($file);
        $plexus->cases('decide-two', ['runs' => 5] + json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true));

        return $version->fresh();
    }

    /**
     * An evaluation of the version, of the flow's set now, with its first $results plays stored as passes.
     *
     * @param  array<string, mixed>  $change
     */
    private function evaluation(Version $version, string $cost, int $results = 20, array $change = []): Evaluation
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

    /** A running evaluation of the version; quiet since an hour, so abandoned, unless $fresh. */
    private function running(Version $version, bool $fresh = false): Evaluation
    {
        return $this->evaluation($version, '0', 0, [
            'status' => 'running', 'finished_at' => null,
            'started_at' => $fresh ? '2026-11-28 11:55:00' : '2026-11-28 11:00:00',
        ]);
    }

    /** An evaluation that ended in an error after eight plays that stand and one that errored, at 1.10 USD. */
    private function errored(Version $version): Evaluation
    {
        $evaluation = $this->evaluation($version, '1.10', 8, ['status' => 'error', 'ended_because' => 'It stopped on an error: down.']);
        $evaluation->results()->create(['case_id' => 'declining-1', 'group' => 'g', 'run_index' => 3, 'result' => 'error']);

        return $evaluation;
    }

    private function estimate(Version|string $version)
    {
        return $this->getJson('/plexus/api/versions/'.($version instanceof Version ? $version->getKey() : $version).'/evaluation-estimate');
    }

    private function replayEstimate(Evaluation|string $evaluation)
    {
        return $this->getJson('/plexus/api/evaluations/'.($evaluation instanceof Evaluation ? $evaluation->getKey() : $evaluation).'/replay-estimate');
    }

    private function setCases(Version $version, string $json): void
    {
        $version->getConnection()->table('plexus_flows')->where('id', $version->flow_id)->update(['cases' => $json]);
    }

    public function test_the_estimate_of_a_first_evaluation_knows_no_cost_and_suggests_no_limit(): void
    {
        $this->open();
        $version = $this->version();

        $this->estimate($version)->assertOk()->assertExactJson([
            'plays' => 20, 'cases' => 4, 'runs' => 5,
            'estimate' => null,
            'elsewhere' => null,
            'limit' => ['suggested' => null, 'spent' => '0.00'],
            'month' => ['usd' => '0.00', 'evaluations' => 0, 'partial' => false, 'reserved' => '0.00', 'ceiling' => null, 'left' => null],
            'worker' => true,
            'command' => 'php artisan plexus:eval decide 1',
            'refusal' => null,
            'unpriced' => [],
            'calls' => [],
        ]);
        $this->assertSame(
            ['plays', 'cases', 'runs', 'estimate', 'elsewhere', 'limit', 'month', 'worker', 'command', 'refusal', 'unpriced', 'calls'],
            array_keys($this->estimate($version)->json()),
        );
    }

    public function test_the_estimate_of_a_second_follows_the_first_played_here_and_suggests_half_as_much_again(): void
    {
        $this->open();
        $version = $this->version();
        $first = $this->evaluation($version, '1.95');

        $this->estimate($version)->assertOk()
            ->assertJsonPath('estimate', ['usd' => '1.95', 'evaluation' => $first->getKey(), 'on' => '2026-11-28T10:00:00+00:00'])
            ->assertJsonPath('elsewhere', null)
            ->assertJsonPath('limit', ['suggested' => '2.93', 'spent' => '0.00'])
            ->assertJsonPath('month', ['usd' => '1.95', 'evaluations' => 1, 'partial' => false, 'reserved' => '0.00', 'ceiling' => null, 'left' => null]);
    }

    public function test_the_month_says_its_ceiling_and_what_is_left_of_it(): void
    {
        $this->open();
        config(['plexus.evaluations.monthly_limit_usd' => 10]);
        $version = $this->version();
        $this->evaluation($version, '3.90');
        // Of last month: not this month's spending.
        $this->evaluation($version, '5.00', 20, ['started_at' => '2026-10-30 09:00:00', 'finished_at' => '2026-10-30 10:00:00']);

        $this->estimate($version)->assertOk()
            ->assertJsonPath('month', ['usd' => '3.90', 'evaluations' => 1, 'partial' => false, 'reserved' => '0.00', 'ceiling' => '10.00', 'left' => '6.10']);
    }

    // Fails without: `'partial' => $month['partial'],` in Evaluating::shape
    public function test_the_month_says_it_is_partial_when_an_evaluation_in_it_had_a_call_with_no_price(): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '3.90', 20, ['cost_partial' => true]);

        $this->estimate($version)->assertOk()
            ->assertJsonPath('month', ['usd' => '3.90', 'evaluations' => 1, 'partial' => true, 'reserved' => '0.00', 'ceiling' => null, 'left' => null]);
    }

    public function test_elsewhere_is_said_only_while_no_evaluation_of_the_flow_was_played_here(): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '1.82', 20, ['imported' => true]);

        $this->estimate($version)->assertOk()->assertJsonPath('estimate', null)->assertJsonPath('elsewhere', '1.82');

        $this->evaluation($version, '1.95');
        $this->estimate($version)->assertOk()->assertJsonPath('estimate.usd', '1.95')->assertJsonPath('elsewhere', null);
    }

    public function test_the_estimate_says_when_no_worker_would_play_it(): void
    {
        $this->open();
        $version = $this->version();
        config(['queue.default' => 'sync']);

        $this->estimate($version)->assertOk()->assertJsonPath('worker', false)->assertJsonPath('refusal', null);
    }

    public function test_the_refusals_come_in_their_order_and_the_first_that_holds_is_said(): void
    {
        $this->open();
        $version = $this->version();
        $playing = $this->running($version, fresh: true);
        config(['plexus.prices' => []]);
        $this->app->make(Registry::class)->version('engine', '0.2.0');
        $this->app->make(Plexus::class)->unableToEvaluate(fn () => 'No queue worker runs here on Sundays.');

        $this->estimate($version)->assertOk()->assertJsonPath('refusal', 'No queue worker runs here on Sundays.');

        $this->app->make(Plexus::class)->unableToEvaluate(fn () => null);
        $this->estimate($version)->assertOk()->assertJsonPath('refusal', 'A component this version uses has changed since it was made: draft it again and evaluate it.');

        $this->app->make(Registry::class)->version('engine', '0.1.0');
        $this->estimate($version)->assertOk()
            ->assertJsonPath('refusal', 'Give these models a price on the Settings page or in config/plexus.php first.')
            ->assertJsonPath('unpriced', ['m1']);

        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $response = $this->estimate($version)->assertOk()
            ->assertJsonPath('refusal', "Evaluation {$playing->getKey()} of this version is being played.")
            ->assertJsonPath('running', $playing->getKey())
            ->assertJsonPath('unpriced', []);
        $this->assertArrayNotHasKey('problems', $response->json());

        $playing->update(['status' => 'error', 'finished_at' => now()]);
        $this->assertArrayNotHasKey('running', $this->estimate($version)->assertOk()->assertJsonPath('refusal', null)->json());
    }

    public function test_a_running_evaluation_that_is_abandoned_is_no_refusal_and_is_left_as_it_is(): void
    {
        $this->open();
        $version = $this->version();
        $quiet = $this->running($version);

        $this->estimate($version)->assertOk()->assertJsonPath('refusal', null);

        $this->assertSame('running', $quiet->fresh()->status);
    }

    public function test_a_version_this_application_cannot_run_is_refused_with_its_problems(): void
    {
        $this->open();
        $version = $this->version();
        $graph = $version->graph;
        $graph['nodes'][2]['type'] = 'ghost.type';
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);

        $response = $this->estimate($version)->assertOk()
            ->assertJsonPath('refusal', 'This application cannot run version 1, so it cannot be evaluated here.')
            ->assertJsonPath('unpriced', []);

        $this->assertStringContainsString('ghost.type', implode("\n", $response->json('problems')));
    }

    public function test_a_version_whose_skill_brings_a_tool_no_longer_registered_cannot_be_evaluated(): void
    {
        $this->open();
        $version = $this->holdingAToolGone($this->version());

        $this->estimate($version)->assertOk()
            ->assertJsonPath('refusal', 'This application cannot run version 1, so it cannot be evaluated here.')
            ->assertJsonPath('problems', [self::TOOL_GONE]);
        $this->start($version, ['limit' => 3])->assertStatus(409)
            ->assertJsonPath('message', 'This application cannot run version 1, so it cannot be evaluated here.')
            ->assertJsonPath('problems', [self::TOOL_GONE]);
        $this->assertSame(0, Evaluation::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_flow_with_no_cases_is_refused_and_has_no_plays_to_count(): void
    {
        $this->open();
        $version = $this->version();
        $version->getConnection()->table('plexus_flows')->where('id', $version->flow_id)->update(['cases' => null, 'cases_hash' => null]);

        $this->estimate($version)->assertOk()
            ->assertJsonPath('refusal', 'The flow decide has no cases to play.')
            ->assertJsonPath('plays', null)->assertJsonPath('cases', null)->assertJsonPath('runs', null)
            ->assertJsonPath('estimate', null)->assertJsonPath('limit.suggested', null);
    }

    public function test_cases_that_no_longer_validate_here_are_refused_with_the_sentence_the_console_says(): void
    {
        $this->open();
        $version = $this->version();
        $this->setCases($version, json_encode(['runs' => 1, 'cases' => [
            ['id' => 'x-1', 'group' => 'g', 'turns' => ['Hello'], 'checks' => [['use' => 'not_registered']]],
        ]]));

        $response = $this->estimate($version)->assertOk()
            ->assertJsonPath('refusal', "The flow decide's stored cases no longer validate here:")
            ->assertJsonPath('plays', null);

        $this->assertStringContainsString('not_registered', implode("\n", $response->json('problems')));
    }

    public function test_a_check_that_now_throws_is_refused_as_cases_that_no_longer_validate_and_nothing_is_started(): void
    {
        $this->open();
        $version = $this->version();

        $answers = $problems = [];
        foreach (['no longer validates' => fn () => 'never', 'throws' => fn () => throw new \RuntimeException('The host broke.')] as $name => $check) {
            $this->app->make(Registry::class)->check('ends_at', $check, ['node']);
            Exceptions::fake();
            $estimate = $this->estimate($version);
            $start = $this->start($version, ['limit' => 3]);
            // Their problems differ, as the cause does; the rest of each answer is the same.
            $answers[$name] = [$estimate->status(), array_diff_key($estimate->json() ?? [], ['problems' => 1]), $start->status(), array_diff_key($start->json() ?? [], ['problems' => 1])];
            $problems[$name] = [$estimate->json('problems'), $start->json('problems')];
        }

        $this->assertSame($answers['no longer validates'], $answers['throws']);
        $this->assertSame(200, $answers['throws'][0]);
        $this->assertSame("The flow decide's stored cases no longer validate here:", $answers['throws'][1]['refusal']);
        $this->assertSame(409, $answers['throws'][2]);
        $this->assertStringNotContainsString('The host broke.', json_encode($answers['throws']));
        $this->assertSame(["The check ends_at could not be asked: it failed on the application's side."], $problems['throws'][0]);
        $this->assertSame($problems['throws'][0], $problems['throws'][1]);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $this->assertSame(0, Evaluation::query()->count());
        Queue::assertNothingPushed();
    }

    /**
     * Version 2 of the decide flow, whose input names an order that is a text, with the cases stored before it: one
     * turn gives the order as a number, and with $both a second turn does too.
     */
    private function listedVersion(bool $both = false): Version
    {
        $version = $this->version();
        $set = ['runs' => 5] + json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
        $set['cases'][2]['turns'] = [['text' => 'What do you build?', 'order' => 5]];
        if ($both) {
            $set['cases'][1]['turns'][1] = ['text' => 'Now say hello.', 'order' => 7];
        }
        $this->app->make(Plexus::class)->cases('decide', $set);

        $version->flow->update(['active_version_id' => $version->getKey()]);

        return $this->withInput($version->flow, [['name' => 'order', 'type' => 'string']]);
    }

    // Fails without: the arm of Evaluating::read() that asks InputFields::turnsMisfit()
    public function test_turns_that_do_not_fit_the_versions_input_are_the_refusal_of_the_estimate_and_the_start(): void
    {
        $this->open();
        $listed = $this->listedVersion();
        $sentence = '1 turn does not fit the input version 2 names, so nothing is played:';

        $this->estimate($listed)->assertOk()
            ->assertJsonPath('refusal', $sentence)
            ->assertJsonPath('problems', ['answering-1, turn 1: order must be a text']);
        $this->start($listed, ['limit' => '2.50'])->assertStatus(409)
            ->assertJsonPath('message', $sentence)
            ->assertJsonPath('refusal', $sentence)
            ->assertJsonPath('problems', ['answering-1, turn 1: order must be a text']);

        $this->assertSame(0, Evaluation::count());
        Queue::assertNothingPushed();
    }

    // Fails without: TurnsDoNotFit::sentence() counting the turns in its plural
    public function test_two_turns_that_do_not_fit_are_counted_in_the_refusal(): void
    {
        $this->open();
        $listed = $this->listedVersion(true);

        $this->estimate($listed)->assertOk()
            ->assertJsonPath('refusal', '2 turns do not fit the input version 2 names, so nothing is played:')
            ->assertJsonPath('problems', ['declining-2, turn 2: order must be a text', 'answering-1, turn 1: order must be a text']);
    }

    // Fails without: the read of a replay leaving the turns unchecked
    public function test_the_replay_estimate_does_not_check_the_turns_again(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        $this->storeTriggerConfig($version, ['input' => [['name' => 'order', 'type' => 'string', 'required' => true]]]);
        $this->estimate($version)->assertOk()->assertJsonPath('refusal', '5 turns do not fit the input version 1 names, so nothing is played:');

        $this->replayEstimate($failed)->assertOk()->assertJsonPath('refusal', null);
    }

    public function test_the_replay_estimate_counts_what_the_evaluation_lacks_and_what_it_has_spent(): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);

        $this->replayEstimate($failed)->assertOk()->assertExactJson([
            // Twenty due, eight stand: the errored one is played again.
            'plays' => 12, 'cases' => 4, 'runs' => 5,
            'estimate' => ['usd' => '1.20', 'evaluation' => $failed->getKey() - 1, 'on' => '2026-11-28T10:00:00+00:00'],
            'elsewhere' => null,
            'limit' => ['suggested' => '2.90', 'spent' => '1.10'],
            'month' => ['usd' => '3.10', 'evaluations' => 2, 'partial' => false, 'reserved' => '0.00', 'ceiling' => null, 'left' => null],
            'worker' => true,
            'command' => 'php artisan plexus:eval decide --replay='.$failed->getKey(),
            'refusal' => null,
            'unpriced' => [],
            'calls' => [],
        ]);
    }

    public function test_an_evaluation_that_did_not_end_in_an_error_is_refused_a_replay_unless_it_was_abandoned(): void
    {
        $this->open();
        $version = $this->version();

        $this->replayEstimate($this->evaluation($version, '1.00'))->assertOk()
            ->assertJsonPath('refusal', 'Only an evaluation that ended in an error is replayed; this one is passed.');
        $playing = $this->running($version, fresh: true);
        $this->replayEstimate($playing)->assertOk()
            ->assertJsonPath('refusal', 'Only an evaluation that ended in an error is replayed; this one is running.');
        // Ended, so that it is not the other evaluation of the version being played.
        $playing->update(['status' => 'error', 'finished_at' => now()]);

        $quiet = $this->running($version);
        $this->replayEstimate($quiet)->assertOk()->assertJsonPath('refusal', null);
        $this->assertSame('running', $quiet->fresh()->status);
    }

    public function test_a_replay_of_an_evaluation_whose_cases_have_changed_is_refused(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        $quiet = $this->running($version);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 2] + json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true));

        $this->replayEstimate($failed)->assertOk()->assertJsonPath('refusal', "The flow's cases have changed since this evaluation: play a new one.");
        $this->replayEstimate($quiet)->assertOk()->assertJsonPath('refusal', "The flow's cases have changed since this evaluation: play a new one.");
    }

    public function test_the_estimates_need_the_ability_to_evaluate_asked_before_anything_is_looked_for(): void
    {
        $version = $this->version();
        $failed = $this->errored($version);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);

        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => false);
        $this->estimate($version)->assertForbidden();
        $this->estimate('999')->assertForbidden();
        $this->replayEstimate($failed)->assertForbidden();
        $this->replayEstimate('999')->assertForbidden();

        // A gate that needs a user refuses a guest.
        Gate::define('evaluatePlexus', fn (Authenticatable $user) => true);
        $this->estimate($version)->assertForbidden();
        $this->replayEstimate($failed)->assertForbidden();

        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        $this->estimate($version)->assertForbidden();
    }

    /**
     * @param  array<string, mixed>|string  $body
     */
    private function start(Version|string $version, array|string $body = [], string $type = 'application/json')
    {
        $id = $version instanceof Version ? $version->getKey() : $version;

        return $this->call('POST', "/plexus/api/versions/{$id}/evaluations", [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], is_array($body) ? json_encode((object) $body) : $body);
    }

    /** The queue's own manager again, not the fake, on a connection that throws on every push. */
    private function brokenQueue(): void
    {
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstance('queue');
        Queue::extend('broken', fn () => new class implements ConnectorInterface
        {
            public function connect(array $config)
            {
                return new class extends NullQueue
                {
                    public function push($job, $data = '', $queue = null)
                    {
                        throw new \RuntimeException('The queue is down.');
                    }
                };
            }
        });
        config(['queue.connections.broken' => ['driver' => 'broken'], 'queue.default' => 'broken']);
    }

    public function test_a_start_stores_a_running_evaluation_with_its_limit_and_pushes_one_job_for_its_first_turn(): void
    {
        $this->open();
        $version = $this->version();

        $response = $this->start($version, ['limit' => '2.50', 'estimate' => null])->assertCreated();

        $evaluation = Evaluation::sole();
        $response->assertExactJson(['evaluation' => ['id' => $evaluation->getKey(), 'status' => 'running']]);
        $this->assertSame('2.500000', $evaluation->limit_usd);
        $this->assertSame(5, $evaluation->runs);
        $this->assertSame(0, $evaluation->turn);
        $this->assertSame(0, $evaluation->results()->count());
        Queue::assertPushed(PlayEvaluation::class, 1);
        Queue::assertPushed(PlayEvaluation::class, fn (PlayEvaluation $job) => $job->evaluation === $evaluation->getKey() && $job->turn === 0);
    }

    public function test_a_start_with_the_estimate_it_was_shown_goes_on_and_a_body_without_one_is_one_without_an_estimate(): void
    {
        $this->open();
        $version = $this->version();
        $this->start($version, ['limit' => 3])->assertCreated();
        $this->assertSame('3.000000', Evaluation::where('status', 'running')->sole()->limit_usd);

        Evaluation::query()->update(['status' => 'error', 'finished_at' => now()]);
        $this->evaluation($version, '1.95');
        $this->start($version, ['limit' => '2.93', 'estimate' => '1.95'])->assertCreated();
        $this->assertSame('2.930000', Evaluation::where('status', 'running')->sole()->limit_usd);
        Queue::assertPushed(PlayEvaluation::class, 2);
    }

    public function test_a_second_start_of_a_version_that_is_being_played_names_the_first_and_opens_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $this->start($version, ['limit' => '2.50'])->assertCreated();
        $first = Evaluation::sole();

        $response = $this->start($version, ['limit' => '2.50'])->assertStatus(409);

        $response->assertJsonPath('message', "Evaluation {$first->getKey()} of this version is being played.")
            ->assertJsonPath('refusal', "Evaluation {$first->getKey()} of this version is being played.")
            ->assertJsonPath('running', $first->getKey())
            ->assertJsonPath('plays', 20);
        $this->assertSame(1, Evaluation::count());
        Queue::assertPushed(PlayEvaluation::class, 1);
    }

    public function test_a_start_with_an_estimate_that_has_changed_answers_the_new_one_and_opens_nothing(): void
    {
        $this->open();
        $version = $this->version();

        $this->start($version, ['limit' => '2.50', 'estimate' => '1.95'])->assertStatus(409)
            ->assertJsonPath('message', 'The estimate has changed since it was shown: read it again.')
            ->assertJsonPath('estimate', null)
            ->assertJsonPath('refusal', null);

        $earlier = $this->evaluation($version, '1.95');
        foreach ([['limit' => '2.50', 'estimate' => null], ['limit' => '2.50'], ['limit' => '2.50', 'estimate' => '1.94'], ['limit' => '2.50', 'estimate' => 1.95]] as $body) {
            $this->start($version, $body)->assertStatus(409)
                ->assertJsonPath('message', 'The estimate has changed since it was shown: read it again.')
                ->assertJsonPath('estimate', ['usd' => '1.95', 'evaluation' => $earlier->getKey(), 'on' => '2026-11-28T10:00:00+00:00'])
                ->assertJsonPath('limit.suggested', '2.93');
        }

        $this->assertSame(1, Evaluation::count());
        Queue::assertNothingPushed();
    }

    public function test_a_limit_that_is_not_a_number_of_usd_with_a_point_is_refused_before_anything_else(): void
    {
        $this->open();
        $version = $this->version();
        // A refusal holds too: the limit is read first.
        config(['plexus.prices' => []]);

        foreach (['1,50', '0', '-1', '2.999', '', null, true, [], '1e3'] as $limit) {
            $this->start($version, ['limit' => $limit])->assertStatus(422)
                ->assertExactJson(['message' => 'Write the limit as a number of USD with a point, such as 2.50.']);
        }
        $this->start($version, [])->assertStatus(422);
        $this->start($version, '[2.50]')->assertStatus(422);
        $this->start($version, 'not json at all')->assertStatus(422);
        // A body has no bound: the limit after the blanks is read, and the refusal is the version's.
        $this->start($version, str_repeat(' ', 262145).'{"limit":"2.50"}')->assertStatus(409);

        $this->assertSame(0, Evaluation::count());
        Queue::assertNothingPushed();
    }

    public function test_a_start_that_a_refusal_holds_against_answers_it_with_the_estimate_and_opens_nothing(): void
    {
        $this->open();
        $version = $this->version();
        config(['plexus.prices' => []]);

        $this->start($version, ['limit' => '2.50'])->assertStatus(409)
            ->assertJsonPath('message', 'Give these models a price on the Settings page or in config/plexus.php first.')
            ->assertJsonPath('refusal', 'Give these models a price on the Settings page or in config/plexus.php first.')
            ->assertJsonPath('unpriced', ['m1'])
            ->assertJsonPath('plays', 20)
            ->assertJsonPath('command', 'php artisan plexus:eval decide 1');

        $this->app->make(Plexus::class)->unableToEvaluate(fn () => 'Not on this server.');
        $this->start($version, ['limit' => '2.50'])->assertStatus(409)->assertJsonPath('message', 'Not on this server.');

        $this->assertSame(0, Evaluation::count());
        Queue::assertNothingPushed();
    }

    public function test_with_no_queue_worker_the_start_answers_the_command_and_opens_nothing(): void
    {
        $this->open();
        $version = $this->version();
        config(['queue.default' => 'sync']);

        // Asked before the estimate is compared.
        $this->start($version, ['limit' => '2.50', 'estimate' => '9.99'])->assertStatus(409)
            ->assertJsonPath('message', 'This application has no queue worker to play an evaluation. Run it from the console:')
            ->assertJsonPath('command', 'php artisan plexus:eval decide 1')
            ->assertJsonPath('worker', false);

        $this->assertSame(0, Evaluation::count());
        Queue::assertNothingPushed();
    }

    // Fails without: an empty PLEXUS_QUEUE_CONNECTION read as the default connection, where the start answered that no worker plays.
    public function test_an_empty_queue_connection_takes_the_start_on_the_default_connection(): void
    {
        $this->open();
        $version = $this->version();
        config(['plexus.queue.connection' => '']);

        $this->start($version, ['limit' => '2.50'])->assertCreated();

        $this->assertSame('running', Evaluation::sole()->status);
        Queue::assertPushed(PlayEvaluation::class, 1);
    }

    public function test_what_a_running_evaluation_may_still_spend_under_its_limit_is_held_back_from_the_month(): void
    {
        $this->open();
        config(['plexus.evaluations.monthly_limit_usd' => 10]);
        $version = $this->version();
        $other = $this->otherVersion();
        $this->evaluation($other, '2.40', 20, ['status' => 'error']);
        // Has cost 1.50 of its 4.00: 2.50 is held back.
        $this->evaluation($other, '1.50', 0, ['status' => 'running', 'finished_at' => null, 'limit_usd' => '4.00', 'started_at' => '2026-11-28 11:55:00']);

        $this->estimate($version)->assertOk()
            ->assertJsonPath('month', ['usd' => '3.90', 'evaluations' => 2, 'partial' => false, 'reserved' => '2.50', 'ceiling' => '10.00', 'left' => '3.60']);

        $this->start($version, ['limit' => '3.61'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 3.61 USD would pass the month's ceiling: 3.60 USD is left of 10.00 USD."]);
        $this->start($version, ['limit' => '3.60'])->assertCreated();
    }

    /** Running under a limit of 8.00 after 1.10, and quiet since an hour: abandoned. */
    private function abandonedUnderALimit(Version $version): Evaluation
    {
        return $this->evaluation($version, '1.10', 0, [
            'status' => 'running', 'finished_at' => null, 'started_at' => '2026-11-28 11:00:00', 'limit_usd' => '8.00',
        ]);
    }

    public function test_the_replay_of_an_abandoned_evaluation_is_not_refused_for_its_own_old_limit(): void
    {
        $this->open();
        config(['plexus.evaluations.monthly_limit_usd' => 10]);
        $version = $this->version();
        $quiet = $this->abandonedUnderALimit($version);

        // Its 6.90 not yet spent is held back by nothing: 10.00 less the 1.10 spent.
        $this->replayEstimate($quiet)->assertOk()->assertJsonPath('month.reserved', '0.00')->assertJsonPath('month.left', '8.90');

        $this->replay($quiet, ['limit' => '5.00'])->assertOk();

        $this->assertSame('running', $quiet->fresh()->status);
        $this->assertSame(2, $quiet->fresh()->turn);
        $this->assertSame('5.000000', $quiet->fresh()->limit_usd);
    }

    public function test_a_start_beside_an_abandoned_evaluation_is_judged_without_its_old_limit(): void
    {
        $this->open();
        config(['plexus.evaluations.monthly_limit_usd' => 10]);
        $version = $this->version();
        $quiet = $this->abandonedUnderALimit($version);

        $this->start($version, ['limit' => '8.91'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 8.91 USD would pass the month's ceiling: 8.90 USD is left of 10.00 USD."]);
        $this->start($version, ['limit' => '8.90'])->assertCreated();

        $this->assertSame('error', $quiet->fresh()->status);
    }

    public function test_two_starts_each_of_the_whole_of_what_is_left_cannot_both_go_on(): void
    {
        $this->open();
        config(['plexus.evaluations.monthly_limit_usd' => 10]);
        $version = $this->version();
        $other = $this->otherVersion();

        $this->start($version, ['limit' => '10.00'])->assertCreated();
        $this->start($other, ['limit' => '10.00'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 10.00 USD would pass the month's ceiling: 0.00 USD is left of 10.00 USD."]);

        $this->assertSame(1, Evaluation::count());
        Queue::assertPushed(PlayEvaluation::class, 1);
        $this->estimate($other)->assertOk()->assertJsonPath('month.reserved', '10.00')->assertJsonPath('month.left', '0.00');
    }

    public function test_a_limit_that_would_pass_the_months_ceiling_is_refused_and_one_within_it_starts(): void
    {
        $this->open();
        config(['plexus.evaluations.monthly_limit_usd' => 10]);
        $version = $this->version();
        $this->evaluation($version, '3.90');

        $this->start($version, ['limit' => '7', 'estimate' => '3.90'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 7.00 USD would pass the month's ceiling: 6.10 USD is left of 10.00 USD."]);
        $this->start($version, ['limit' => '6.11', 'estimate' => '3.90'])->assertStatus(422);
        // The estimate is compared before the ceiling.
        $this->start($version, ['limit' => '7', 'estimate' => null])->assertStatus(409);
        $this->assertSame(0, Evaluation::where('status', 'running')->count());

        $this->start($version, ['limit' => '6.10', 'estimate' => '3.90'])->assertCreated();
        $this->assertSame('6.100000', Evaluation::where('status', 'running')->sole()->limit_usd);
    }

    private const UNREADABLE_CEILING = "The month's ceiling for evaluations (plexus.evaluations.monthly_limit_usd) is not a number of USD, so none can be started from the dashboard.";

    public function test_an_unreadable_ceiling_is_the_estimates_refusal_and_the_reading_writes_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        config(['plexus.evaluations.monthly_limit_usd' => '10,00']);
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
                $writes++;
            }
        });

        $this->estimate($version)->assertOk()
            ->assertJsonPath('refusal', self::UNREADABLE_CEILING)
            ->assertJsonPath('month.ceiling', null)
            ->assertJsonPath('month.left', null);
        $this->replayEstimate($failed)->assertOk()->assertJsonPath('refusal', self::UNREADABLE_CEILING);

        $this->assertSame(0, $writes);
    }

    public function test_an_unreadable_ceiling_comes_right_after_the_hosts_own_reason(): void
    {
        $this->open();
        $version = $this->version();
        config(['plexus.evaluations.monthly_limit_usd' => 'abc']);
        // Before every reason of the version's own: here, a flow with no cases.
        Flow::whereKey($version->flow_id)->update(['cases' => null]);
        $this->estimate($version)->assertOk()->assertJsonPath('refusal', self::UNREADABLE_CEILING);
        config(['plexus.evaluations.monthly_limit_usd' => null]);
        $this->estimate($version)->assertOk()->assertJsonPath('refusal', 'The flow decide has no cases to play.');
        config(['plexus.evaluations.monthly_limit_usd' => 'abc']);

        $this->app->make(Plexus::class)->unableToEvaluate(fn () => 'Not on this server.');
        $this->estimate($version)->assertOk()->assertJsonPath('refusal', 'Not on this server.');
    }

    public function test_an_unreadable_ceiling_refuses_a_start_and_a_replay_and_opens_or_queues_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        config(['plexus.evaluations.monthly_limit_usd' => '-5']);

        $this->start($version, ['limit' => '2.50'])->assertStatus(409)
            ->assertJsonPath('message', self::UNREADABLE_CEILING)
            ->assertJsonPath('refusal', self::UNREADABLE_CEILING);
        $this->replay($failed, ['limit' => '3.00'])->assertStatus(409)
            ->assertJsonPath('message', self::UNREADABLE_CEILING)
            ->assertJsonPath('refusal', self::UNREADABLE_CEILING);

        $this->assertSame(1, Evaluation::count());
        $failed = $failed->fresh();
        $this->assertSame(['error', 0], [$failed->status, $failed->turn]);
        Queue::assertNothingPushed();
    }

    public function test_a_ceiling_of_nothing_refuses_every_start_with_the_ceilings_sentence(): void
    {
        $this->open();
        config(['plexus.evaluations.monthly_limit_usd' => 0]);
        $version = $this->version();

        $this->estimate($version)->assertOk()->assertJsonPath('refusal', null)
            ->assertJsonPath('month.ceiling', '0.00')->assertJsonPath('month.left', '0.00');
        $this->start($version, ['limit' => '2.50'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 2.50 USD would pass the month's ceiling: 0.00 USD is left of 0.00 USD."]);
        $this->start($version, ['limit' => '0.01'])->assertStatus(422);

        $this->assertSame(0, Evaluation::count());
        Queue::assertNothingPushed();
    }

    public function test_with_no_ceiling_no_limit_is_refused_for_the_month(): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '3.90');

        $this->start($version, ['limit' => '100000', 'estimate' => '3.90'])->assertCreated();
    }

    public function test_a_start_closes_an_abandoned_evaluation_of_the_version_and_then_opens_one(): void
    {
        $this->open();
        $version = $this->version();
        $quiet = $this->running($version);

        $this->start($version, ['limit' => '2.50'])->assertCreated();

        $quiet = $quiet->fresh();
        $this->assertSame('error', $quiet->status);
        $this->assertSame(Evaluation::abandonedSentence(), $quiet->ended_because);
        $this->assertNotNull($quiet->finished_at);
        $this->assertSame(1, Evaluation::where('status', 'running')->count());
        $this->assertNotSame($quiet->getKey(), Evaluation::where('status', 'running')->sole()->getKey());
        Queue::assertPushed(PlayEvaluation::class, 1);
    }

    public function test_a_start_the_queue_cannot_take_closes_the_evaluation_as_an_error_and_plays_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $this->brokenQueue();
        Exceptions::fake();

        $response = $this->start($version, ['limit' => '2.50'])->assertStatus(503);

        $evaluation = Evaluation::sole();
        $response->assertExactJson([
            'message' => 'The evaluation could not be handed to the queue, so nothing was played: The queue is down.',
            'evaluation' => ['id' => $evaluation->getKey(), 'status' => 'error'],
        ]);
        $this->assertSame('error', $evaluation->status);
        // The queue's message is said to the one who pressed, and to the log; everyone who may view reads the sentence.
        $this->assertSame('It stopped because a play could not be handed to the queue.', $evaluation->ended_because);
        $this->assertStringNotContainsString('The queue is down', $evaluation->ended_because);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The queue is down.');
        $this->assertSame(0, $evaluation->results()->count());
    }

    public function test_a_start_needs_the_ability_to_evaluate_and_no_other_stands_in_for_it(): void
    {
        $version = $this->version();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        foreach (['changePlexus', 'editPlexus', 'activatePlexus', 'exportPlexus', 'overrulePlexusJudge'] as $ability) {
            Gate::define($ability, fn (?Authenticatable $user) => true);
        }

        $this->start($version, ['limit' => '2.50'])->assertForbidden();
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => false);
        $this->start($version, ['limit' => '2.50'])->assertForbidden();
        $this->start('999', 'x=1', 'text/plain')->assertForbidden();
        // A gate that needs a user refuses a guest.
        Gate::define('evaluatePlexus', fn (Authenticatable $user) => true);
        $this->start($version, ['limit' => '2.50'])->assertForbidden();

        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => $user !== null && $user->getAuthIdentifier() === 1);
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->start($version, ['limit' => '2.50'])->assertForbidden();
        $this->assertSame(0, Evaluation::count());

        $this->actingAs(new GenericUser(['id' => 1]));
        $this->start($version, ['limit' => '2.50'])->assertCreated();
    }

    public function test_a_start_without_the_csrf_token_is_refused_and_opens_nothing(): void
    {
        $this->open();
        $version = $this->version();
        // Laravel skips the CSRF check only in the testing environment.
        $this->app['env'] = 'production';

        $this->start($version, ['limit' => '2.50'])->assertStatus(419);

        $this->assertSame(0, Evaluation::count());
    }

    public function test_a_start_of_nothing_is_not_found_and_a_body_that_is_not_json_is_refused(): void
    {
        $this->open();
        $version = $this->version();

        foreach (['999', 'abc', '99999999999999999999'] as $id) {
            $this->start($id, ['limit' => '2.50'])->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
        $this->start($version, 'limit=2.50', 'text/plain')->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
        // The version is looked for first.
        $this->start('999', 'limit=2.50', 'text/plain')->assertNotFound();

        $this->assertSame(0, Evaluation::count());
    }

    /**
     * @param  array<string, mixed>|string  $body
     */
    private function replay(Evaluation|string $evaluation, array|string $body = [], string $type = 'application/json')
    {
        $id = $evaluation instanceof Evaluation ? $evaluation->getKey() : $evaluation;

        return $this->call('POST', "/plexus/api/evaluations/{$id}/replay", [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], is_array($body) ? json_encode((object) $body) : $body);
    }

    public function test_a_replay_of_an_error_reopens_it_two_turns_on_under_the_new_limit_and_pushes_one_job_for_that_turn(): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);

        $this->replay($failed, ['limit' => '3.00', 'estimate' => '1.20'])->assertOk()
            ->assertExactJson(['evaluation' => ['id' => $failed->getKey(), 'status' => 'running']]);

        $failed = $failed->fresh();
        $this->assertSame('running', $failed->status);
        $this->assertSame(2, $failed->turn);
        $this->assertSame('3.000000', $failed->limit_usd);
        $this->assertNull($failed->ended_because);
        $this->assertNull($failed->finished_at);
        // The errored play is owed again; the eight that stand are kept.
        $this->assertSame(8, $failed->results()->count());
        Queue::assertPushed(PlayEvaluation::class, 1);
        Queue::assertPushed(PlayEvaluation::class, fn (PlayEvaluation $job) => $job->evaluation === $failed->getKey() && $job->turn === 2);
    }

    public function test_a_replay_of_a_running_evaluation_that_is_abandoned_closes_it_and_reopens_it_in_one_request(): void
    {
        $this->open();
        $version = $this->version();
        $quiet = $this->running($version);

        $this->replay($quiet, ['limit' => '2.50'])->assertOk()
            ->assertExactJson(['evaluation' => ['id' => $quiet->getKey(), 'status' => 'running']]);

        $quiet = $quiet->fresh();
        $this->assertSame('running', $quiet->status);
        $this->assertSame(2, $quiet->turn);
        $this->assertSame('2.500000', $quiet->limit_usd);
        $this->assertNotNull($quiet->resumed_at);
        Queue::assertPushed(PlayEvaluation::class, fn (PlayEvaluation $job) => $job->evaluation === $quiet->getKey() && $job->turn === 2);
    }

    public function test_a_replay_of_an_evaluation_that_is_being_played_or_has_ended_well_is_refused_and_changes_nothing(): void
    {
        $this->open();
        $version = $this->version();
        // Asked before another evaluation of the version is being played, which would be the refusal first.
        $passed = $this->evaluation($version, '1.00');
        $this->replay($passed, ['limit' => '2.50', 'estimate' => '1.00'])->assertStatus(409)
            ->assertJsonPath('message', 'Only an evaluation that ended in an error is replayed; this one is passed.');
        $this->assertSame('passed', $passed->fresh()->status);

        $playing = $this->running($version, fresh: true);
        $this->replay($playing, ['limit' => '2.50', 'estimate' => '1.00'])->assertStatus(409)
            ->assertJsonPath('message', 'Only an evaluation that ended in an error is replayed; this one is running.')
            ->assertJsonPath('refusal', 'Only an evaluation that ended in an error is replayed; this one is running.')
            ->assertJsonPath('command', 'php artisan plexus:eval decide --replay='.$playing->getKey());
        $this->assertSame(0, $playing->fresh()->turn);

        Queue::assertNothingPushed();
    }

    public function test_a_replay_while_another_evaluation_of_the_version_is_being_played_names_it_and_changes_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        $playing = $this->running($version, fresh: true);
        $sentence = "Evaluation {$playing->getKey()} of this version is being played.";

        $this->replayEstimate($failed)->assertOk()->assertJsonPath('refusal', $sentence)->assertJsonPath('running', $playing->getKey());

        $this->replay($failed, ['limit' => '3.00'])->assertStatus(409)
            ->assertJsonPath('message', $sentence)
            ->assertJsonPath('refusal', $sentence)
            ->assertJsonPath('running', $playing->getKey())
            ->assertJsonPath('plays', 12);

        $failed = $failed->fresh();
        $this->assertSame('error', $failed->status);
        $this->assertSame(0, $failed->turn);
        $this->assertSame(9, $failed->results()->count());
        $this->assertSame('running', $playing->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_a_replay_of_an_evaluation_with_a_stored_gate_clears_its_gate_and_comparison(): void
    {
        $this->open();
        $version = $this->version();
        // Ended as an error because a result errored: judged, so it has a gate, and a comparison.
        $failed = $this->errored($version);
        $failed->update([
            'ended_because' => null,
            'gate' => ['passed' => false, 'errors' => 1, 'failed' => 0, 'groups' => []],
            'compared' => ['with' => 1, 'cases_hash' => $failed->cases_hash, 'better' => [], 'worse' => []],
        ]);

        $this->replay($failed, ['limit' => '3.00'])->assertOk();

        $failed = $failed->fresh();
        $this->assertSame(['running', 2], [$failed->status, $failed->turn]);
        $this->assertNull($failed->gate);
        $this->assertNull($failed->compared);
    }

    public function test_a_replay_closes_an_abandoned_evaluation_of_the_version_and_goes_on(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        $quiet = $this->running($version);

        $this->replayEstimate($failed)->assertOk()->assertJsonPath('refusal', null);
        $this->assertSame('running', $quiet->fresh()->status);

        $this->replay($failed, ['limit' => '3.00'])->assertOk();

        $this->assertSame('error', $quiet->fresh()->status);
        $this->assertSame(Evaluation::abandonedSentence(), $quiet->fresh()->ended_because);
        $this->assertSame('running', $failed->fresh()->status);
        $this->assertSame(2, $failed->fresh()->turn);
        Queue::assertPushed(PlayEvaluation::class, fn (PlayEvaluation $job) => $job->evaluation === $failed->getKey() && $job->turn === 2);
    }

    public function test_a_replay_that_loses_its_claim_to_another_is_rolled_back_whole_and_queues_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        $quiet = $this->running($version);
        // Another replay claims the evaluation once this one holds the version's row: within the transaction, which
        // the test's own wraps, so the hook sees the deeper level.
        $claimed = false;
        Version::retrieved(function () use ($failed, &$claimed) {
            if (! $claimed && DB::connection(config('plexus.connection'))->transactionLevel() > 1) {
                $claimed = true;
                Evaluation::whereKey($failed->getKey())->update(['status' => 'running', 'finished_at' => null, 'resumed_at' => now()]);
            }
        });

        $this->replay($failed, ['limit' => '3.00'])->assertStatus(409)
            ->assertJsonPath('message', 'Only an evaluation that ended in an error is replayed; this one is running.');

        $this->assertTrue($claimed, 'The other claim was made inside the transaction.');
        // All of the transaction is undone: the abandoned evaluation it closed, and the claim made inside it.
        $this->assertSame('running', $quiet->fresh()->status);
        $this->assertSame('error', $failed->fresh()->status);
        $this->assertSame(0, $failed->fresh()->turn);
        $this->assertSame(9, $failed->results()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_replays_money_is_compared_in_the_cents_the_person_was_shown(): void
    {
        $this->open();
        config(['plexus.evaluations.monthly_limit_usd' => '10']);
        $version = $this->version();
        $failed = $this->errored($version);
        $failed->update(['cost_usd' => '1.106000']);
        // 1.106 spent this month and 2.794 more by another that ended: 6.10 left.
        $this->evaluation($version, '2.794000', 20, ['status' => 'error']);

        $this->replayEstimate($failed)->assertOk()
            ->assertJsonPath('limit.spent', '1.11')
            ->assertJsonPath('month.left', '6.10');

        $this->replay($failed, ['limit' => '1.11'])->assertStatus(422)
            ->assertExactJson(['message' => 'The limit must be more than what the evaluation has spent, 1.11 USD.']);
        // 7.22 less the 1.11 shown is 6.11: more than the 6.10 left.
        $this->replay($failed, ['limit' => '7.22'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 7.22 USD would pass the month's ceiling: 6.10 USD is left of 10.00 USD."]);
        $this->assertSame('error', $failed->fresh()->status);

        $this->replay($failed, ['limit' => '7.21'])->assertOk();
    }

    public function test_a_replay_just_above_what_is_shown_as_spent_goes_on(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        $failed->update(['cost_usd' => '1.106000']);

        $this->replay($failed, ['limit' => '1.12'])->assertOk();
    }

    public function test_a_replays_limit_must_be_more_than_the_evaluation_has_spent(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);

        foreach (['1.00', '1.10', '0.50'] as $limit) {
            $this->replay($failed, ['limit' => $limit])->assertStatus(422)
                ->assertExactJson(['message' => 'The limit must be more than what the evaluation has spent, 1.10 USD.']);
        }
        $this->assertSame('error', $failed->fresh()->status);

        $this->replay($failed, ['limit' => '1.11'])->assertOk();
    }

    public function test_a_replay_that_would_pass_the_months_ceiling_is_refused_by_what_it_may_still_spend(): void
    {
        $this->open();
        config(['plexus.evaluations.monthly_limit_usd' => 10]);
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);

        // 3.10 spent this month leaves 6.90; the replay may spend its limit less the 1.10 it has spent.
        $this->replay($failed, ['limit' => '8.01', 'estimate' => '1.20'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 8.01 USD would pass the month's ceiling: 6.90 USD is left of 10.00 USD."]);
        $this->assertSame('error', $failed->fresh()->status);

        $this->replay($failed, ['limit' => '8.00', 'estimate' => '1.20'])->assertOk();
    }

    public function test_a_replay_with_a_stale_estimate_or_no_worker_is_refused_and_changes_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);

        $this->replay($failed, ['limit' => '3.00'])->assertStatus(409)
            ->assertJsonPath('message', 'The estimate has changed since it was shown: read it again.')
            ->assertJsonPath('estimate.usd', '1.20')
            ->assertJsonPath('plays', 12);

        config(['queue.default' => 'sync']);
        $this->replay($failed, ['limit' => '3.00', 'estimate' => '1.20'])->assertStatus(409)
            ->assertJsonPath('message', 'This application has no queue worker to play an evaluation. Run it from the console:')
            ->assertJsonPath('command', 'php artisan plexus:eval decide --replay='.$failed->getKey());

        $this->replay($failed, ['limit' => '1,50', 'estimate' => '1.20'])->assertStatus(422)
            ->assertExactJson(['message' => 'Write the limit as a number of USD with a point, such as 2.50.']);

        $this->assertSame('error', $failed->fresh()->status);
        $this->assertSame(0, $failed->fresh()->turn);
        Queue::assertNothingPushed();
    }

    public function test_a_replay_the_queue_cannot_take_closes_the_evaluation_as_an_error_again_and_plays_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        $this->brokenQueue();

        $this->replay($failed, ['limit' => '3.00'])->assertStatus(503)->assertExactJson([
            'message' => 'The evaluation could not be handed to the queue, so nothing was played: The queue is down.',
            'evaluation' => ['id' => $failed->getKey(), 'status' => 'error'],
        ]);

        $failed = $failed->fresh();
        $this->assertSame('error', $failed->status);
        $this->assertSame('It stopped because a play could not be handed to the queue.', $failed->ended_because);
        $this->assertStringNotContainsString('The queue is down', $failed->ended_because);
        $this->assertSame(8, $failed->results()->count());
    }

    public function test_a_replay_needs_the_ability_to_evaluate_the_token_and_an_evaluation_and_a_json_body(): void
    {
        $version = $this->version();
        $failed = $this->errored($version);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);

        $this->replay($failed, ['limit' => '3.00'])->assertForbidden();
        Gate::define('evaluatePlexus', fn (Authenticatable $user) => true);
        $this->replay($failed, ['limit' => '3.00'])->assertForbidden();
        $this->replay('999', 'x=1', 'text/plain')->assertForbidden();

        $this->open();
        foreach (['999', 'abc', '99999999999999999999'] as $id) {
            $this->replay($id, ['limit' => '3.00'])->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
        $this->replay('999', 'x=1', 'text/plain')->assertNotFound();
        $this->replay($failed, 'limit=3.00', 'text/plain')->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);

        $this->app['env'] = 'production';
        $this->replay($failed, ['limit' => '3.00'])->assertStatus(419);

        $this->assertSame('error', $failed->fresh()->status);
        Queue::assertNothingPushed();
    }

    private function stop(Evaluation|string $evaluation, string $body = '{}', string $type = 'application/json')
    {
        $id = $evaluation instanceof Evaluation ? $evaluation->getKey() : $evaluation;

        return $this->call('POST', "/plexus/api/evaluations/{$id}/stop", [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    /** A running evaluation of the first case alone at five runs: five plays due, none made. */
    private function runningOfFive(): Evaluation
    {
        $version = $this->version();
        $set = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 5, 'cases' => [$set['cases'][0]]] + $set);

        return $this->running($version->fresh(), fresh: true);
    }

    public function test_a_stop_closes_a_running_evaluation_and_says_who_stopped_it(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('evaluatePlexus', fn (Authenticatable $user) => true);
        $running = $this->runningOfFive();
        $this->actingAs(new GenericUser(['id' => 7, 'email' => 'ada@example.com']));

        $this->stop($running)->assertOk()->assertExactJson(['evaluation' => [
            'id' => $running->getKey(), 'status' => 'error', 'ended_because' => 'It was stopped by ada@example.com.',
        ]]);

        $running = $running->fresh();
        $this->assertSame('error', $running->status);
        $this->assertNotNull($running->finished_at);
    }

    public function test_a_guest_the_gate_lets_in_stops_it_without_a_name(): void
    {
        $this->open();
        $running = $this->runningOfFive();

        $this->stop($running)->assertOk()->assertJsonPath('evaluation.ended_because', 'It was stopped.');
    }

    public function test_an_evaluation_that_is_not_being_played_cannot_be_stopped_and_is_left_as_it_is(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        $passed = $this->evaluation($version, '1.00');

        $this->stop($failed)->assertStatus(409)
            ->assertExactJson(['message' => 'Only an evaluation that is being played can be stopped; this one is error.']);
        $this->stop($passed)->assertStatus(409)
            ->assertExactJson(['message' => 'Only an evaluation that is being played can be stopped; this one is passed.']);

        $this->assertSame('It stopped on an error: down.', $failed->fresh()->ended_because);
        $this->assertSame('passed', $passed->fresh()->status);
    }

    public function test_a_stop_needs_the_ability_to_evaluate_the_token_and_an_evaluation_and_a_json_body(): void
    {
        $running = $this->runningOfFive();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);

        $this->stop($running)->assertForbidden();
        Gate::define('evaluatePlexus', fn (Authenticatable $user) => true);
        $this->stop($running)->assertForbidden();
        $this->stop('999', 'x=1', 'text/plain')->assertForbidden();

        $this->open();
        foreach (['999', 'abc', '99999999999999999999'] as $id) {
            $this->stop($id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
        $this->stop($running, 'x=1', 'text/plain')->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);

        $this->app['env'] = 'production';
        $this->stop($running)->assertStatus(419);

        $this->assertSame('running', $running->fresh()->status);
    }

    // Fails without: the row looked for before the body is read, on a stop (EvaluatingController)
    public function test_a_stop_of_an_evaluation_that_is_not_there_with_a_body_that_is_not_json_is_a_404(): void
    {
        $this->open();

        $this->stop('999', 'x=1', 'text/plain')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    /** How many times one whole read of the decide flow's stored set asks the ends_at check, the check left working. */
    private function asksOfOneRead(): int
    {
        $asked = 0;
        $this->app->make(Registry::class)->check('ends_at', function (...$given) use (&$asked) {
            $asked++;

            return Checks::endsAt(...$given);
        }, ['node'], Checks::endsAtProblems(...));
        Flow::where('slug', 'decide')->sole()->caseSet($this->app->make(Registry::class));

        return $asked;
    }

    /** Moves the stored hash, as a write of the cases would: a set read before it is read again under the rows. */
    private function moveTheStoredHash(): void
    {
        DB::table('plexus_flows')->where('slug', 'decide')->update(['cases_hash' => str_repeat('b', 64)]);
    }

    /**
     * The ends_at check as it was, throwing $kind on every ask after the first $reads, or only on those up to $until
     * when that is given. With $moved, the first ask moves the stored hash.
     */
    private function outageAfter(int $reads, string $kind, ?int $until = null, bool $moved = false): void
    {
        $asked = 0;
        $this->app->make(Registry::class)->check('ends_at', function (...$given) use (&$asked, $reads, $kind, $until, $moved) {
            $asked++;
            if ($moved && $asked === 1) {
                $this->moveTheStoredHash();
            }
            if ($asked > $reads && ($until === null || $asked <= $until)) {
                throw new $kind('The host broke.');
            }

            return Checks::endsAt(...$given);
        }, ['node'], Checks::endsAtProblems(...));
    }

    /** @return array<string, array{0: class-string<\Throwable>}> */
    public static function kindsOfException(): array
    {
        return ['a runtime exception' => [\RuntimeException::class], 'a logic exception' => [\LogicException::class], 'an error' => [\Error::class]];
    }

    private const CHECK_SENTENCE = "The check ends_at could not be asked: it failed on the application's side.";

    // Fails without: `$this->evaluator->open($version, null, $limit, true, $cases)` and the `catch (CheckThrew)` in Evaluating::start: the stored hash has moved, so open() reads again, and the check throws only on that second read and works again at the third, so that without the catch the CheckThrew falls to the generic catch, whose read works again, and is thrown on: a 500; without `true`, the host's exception comes out of open() and, the read working again, is thrown on by the generic catch: a 500, for every kind
    #[DataProvider('kindsOfException')]
    public function test_a_start_whose_opening_meets_a_check_that_throws_after_the_first_read_is_refused_with_the_checks_sentence(string $kind): void
    {
        $this->open();
        $version = $this->version();
        $read = $this->asksOfOneRead();
        // open() makes a whole read of its own, as the stored hash has moved: the check throws on its first ask alone.
        $this->outageAfter($read, $kind, $read + 1, moved: true);
        Exceptions::fake();

        $start = $this->start($version, ['limit' => 3]);

        $start->assertStatus(409);
        $this->assertSame("The flow decide's stored cases no longer validate here:", $start->json('message'));
        $this->assertSame("The flow decide's stored cases no longer validate here:", $start->json('refusal'));
        $this->assertSame([self::CHECK_SENTENCE], $start->json('problems'));
        $this->assertSame(['message', 'plays', 'cases', 'runs', 'estimate', 'elsewhere', 'limit', 'month', 'worker', 'command', 'refusal', 'unpriced', 'calls', 'problems'], array_keys($start->json()));
        $this->assertStringNotContainsString('The host broke.', $start->getContent());
        $this->assertSame(0, Evaluation::query()->count());
        Queue::assertNothingPushed();
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported($kind);
    }

    // Fails without: wouldReplay() naming in Evaluator::replayableAsStored, which Evaluating::unreplayable asks for the replay's own second read: a \RuntimeException is answered with the host's own message, any other kind is a 500; answered before anything is reopened
    #[DataProvider('kindsOfException')]
    public function test_a_replay_whose_own_second_read_meets_a_check_that_throws_after_the_first_read_is_refused_with_the_checks_sentence(string $kind): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);
        $turn = $failed->turn;
        $this->outageAfter($this->asksOfOneRead(), $kind);
        Exceptions::fake();

        $replay = $this->replay($failed, ['limit' => '3.00', 'estimate' => '1.20']);

        $replay->assertStatus(409);
        $this->assertSame("The flow decide's stored cases no longer validate here:", $replay->json('message'));
        $this->assertSame("The flow decide's stored cases no longer validate here:", $replay->json('refusal'));
        $this->assertSame([self::CHECK_SENTENCE], $replay->json('problems'));
        $this->assertSame(['message', 'plays', 'cases', 'runs', 'estimate', 'elsewhere', 'limit', 'month', 'worker', 'command', 'refusal', 'unpriced', 'calls', 'problems'], array_keys($replay->json()));
        $this->assertStringNotContainsString('The host broke.', $replay->getContent());
        $this->assertSame('error', $failed->fresh()->status);
        $this->assertSame($turn, $failed->fresh()->turn);
        Queue::assertNothingPushed();
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported($kind);
    }

    // Fails without: `$this->evaluator->reopen($evaluation, $limit, true, $cases)` and the `catch (CheckThrew)` in Evaluating::replay: the stored hash has moved, so the reopening reads again, and the check throws only on the first ask of the third read, the reopening's, and works again after it. Without the catch, every kind is answered with the CheckThrew's own message as the refusal and no problems; without `true`, a \RuntimeException is answered with the host's own message and any other kind is a 500
    #[DataProvider('kindsOfException')]
    public function test_a_replay_whose_reopening_meets_a_check_that_throws_after_two_reads_and_works_again_is_refused_with_the_checks_sentence(string $kind): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);
        $turn = $failed->turn;
        $read = $this->asksOfOneRead();
        $this->outageAfter(2 * $read, $kind, 2 * $read + 1, moved: true);
        Exceptions::fake();

        $replay = $this->replay($failed, ['limit' => '3.00', 'estimate' => '1.20']);

        $replay->assertStatus(409);
        $this->assertSame("The flow decide's stored cases no longer validate here:", $replay->json('message'));
        $this->assertSame("The flow decide's stored cases no longer validate here:", $replay->json('refusal'));
        $this->assertSame([self::CHECK_SENTENCE], $replay->json('problems'));
        $this->assertSame(['message', 'plays', 'cases', 'runs', 'estimate', 'elsewhere', 'limit', 'month', 'worker', 'command', 'refusal', 'unpriced', 'calls', 'problems'], array_keys($replay->json()));
        $this->assertStringNotContainsString('The host broke.', $replay->getContent());
        $this->assertSame('error', $failed->fresh()->status);
        $this->assertSame($turn, $failed->fresh()->turn);
        Queue::assertNothingPushed();
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported($kind);
    }

    // Fails without: `Worker::dispatch($evaluation, true)` in Evaluating::handOn: the 503 says the host's own message as the queue's, for any kind of exception
    #[DataProvider('kindsOfException')]
    public function test_a_start_whose_hand_off_meets_a_check_that_throws_is_answered_with_the_checks_sentence_and_nothing_of_the_hosts(string $kind): void
    {
        $this->open();
        $version = $this->version();
        // open() takes the cases of the reading before it, so the hand-off is the second: the check throws from it on.
        $this->outageAfter($this->asksOfOneRead(), $kind);
        Exceptions::fake();

        $start = $this->start($version, ['limit' => 3]);

        $evaluation = Evaluation::sole();
        $start->assertStatus(503);
        $start->assertExactJson([
            'message' => 'The evaluation could not be handed to the queue, so nothing was played: '.self::CHECK_SENTENCE,
            'evaluation' => ['id' => $evaluation->getKey(), 'status' => 'error'],
        ]);
        $this->assertStringNotContainsString('The host broke.', $start->getContent());
        $this->assertSame('error', $evaluation->status);
        $this->assertSame('It stopped because a play could not be handed to the queue.', $evaluation->ended_because);
        Queue::assertNothingPushed();
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported($kind);
    }

    // Fails without: `Worker::dispatch($evaluation, true)` in Evaluating::handOn: the 503 says the host's own message as the queue's, for any kind of exception
    #[DataProvider('kindsOfException')]
    public function test_a_replay_whose_hand_off_meets_a_check_that_throws_is_answered_with_the_checks_sentence_and_nothing_of_the_hosts(string $kind): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);
        // ofEvaluation() reads twice, reopen() takes its cases, the hand-off is the third: the check throws from it on.
        $this->outageAfter(2 * $this->asksOfOneRead(), $kind);
        Exceptions::fake();

        $replay = $this->replay($failed, ['limit' => '3.00', 'estimate' => '1.20']);

        $replay->assertStatus(503);
        $replay->assertExactJson([
            'message' => 'The evaluation could not be handed to the queue, so nothing was played: '.self::CHECK_SENTENCE,
            'evaluation' => ['id' => $failed->getKey(), 'status' => 'error'],
        ]);
        $this->assertStringNotContainsString('The host broke.', $replay->getContent());
        $this->assertSame('error', $failed->fresh()->status);
        $this->assertSame('It stopped because a play could not be handed to the queue.', $failed->fresh()->ended_because);
        Queue::assertNothingPushed();
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported($kind);
    }

    // Fails without: `$this->evaluator->wouldReplay($evaluation)` naming in Evaluator::replayableAsStored: the estimate's `refusal` is `The host broke.` (a \RuntimeException) or a 500
    #[DataProvider('kindsOfException')]
    public function test_a_replays_estimate_meets_a_check_that_throws_after_the_first_read_and_says_the_checks_sentence(string $kind): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);
        $this->outageAfter($this->asksOfOneRead(), $kind);
        Exceptions::fake();

        $estimate = $this->replayEstimate($failed);

        $estimate->assertOk();
        $this->assertSame("The flow decide's stored cases no longer validate here:", $estimate->json('refusal'));
        $this->assertSame([self::CHECK_SENTENCE], $estimate->json('problems'));
        $this->assertStringNotContainsString('The host broke.', $estimate->getContent());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported($kind);
    }

    /** version(), its cases with the check that records. */
    private function recordedVersion(): Version
    {
        $version = $this->version();
        $this->app->make(Plexus::class)->cases('decide', $this->recording(Flow::sole()->cases));

        return $version;
    }

    /** @return array{0: CaseSet, 1: \Closure(): int} another set of the flow, sound, and the write of it by a query */
    private function anotherSet(): array
    {
        $others = CaseSet::fromArray(['runs' => 2] + Flow::sole()->cases, $this->app->make(Registry::class));

        return [$others, fn () => DB::table('plexus_flows')->update(['cases' => json_encode($others->toArray(), JSON_PRESERVE_ZERO_FRACTION), 'cases_hash' => $others->hash()])];
    }

    // Fails without: Evaluating::start() handing the cases it read to open(), which uses them under the rows
    public function test_a_start_calls_no_check_under_its_rows(): void
    {
        $this->open();
        $version = $this->recordedVersion();

        $levels = $this->checkLevelsOf(fn () => $this->start($version, ['limit' => 3])->assertCreated());

        $this->assertSame([PlexusConfig::db()->transactionLevel()], array_values(array_unique($levels)));
        $this->assertSame(Flow::sole()->cases_hash, Evaluation::sole()->cases_hash);
    }

    // Fails without: Evaluating::replay() handing the cases it read to reopen(), which uses them under the rows
    public function test_a_replay_calls_no_check_under_its_rows(): void
    {
        $this->open();
        $failed = $this->errored($this->recordedVersion());

        $levels = $this->checkLevelsOf(fn () => $this->replay($failed, ['limit' => 3])->assertOk());

        $this->assertSame([PlexusConfig::db()->transactionLevel()], array_values(array_unique($levels)));
        $this->assertSame('running', $failed->fresh()->status);
    }

    // Fails without: the column read beside the set compared with the row's, and not the set's own hash
    public function test_a_start_and_a_replay_of_cases_whose_stored_hash_is_not_their_own_call_no_check_under_their_rows(): void
    {
        $this->open();
        $version = $this->recordedVersion();
        $own = Flow::sole()->cases_hash;
        $failed = $this->errored($version);
        // As MySQL leaves a set with a number it gives back otherwise, such as 1e25.
        DB::table('plexus_flows')->update(['cases_hash' => str_repeat('a', 64)]);

        $levels = $this->checkLevelsOf(function () use ($version, $failed) {
            $this->replay($failed, ['limit' => 3])->assertOk();
            $failed->fresh()->update(['status' => 'error', 'finished_at' => now()]);
            $this->start($version, ['limit' => 3])->assertCreated();
        });

        $this->assertSame([PlexusConfig::db()->transactionLevel()], array_values(array_unique($levels)));
        $this->assertSame([$own, $own], Evaluation::query()->orderBy('id')->pluck('cases_hash')->all(), 'Each holds the hash of the set it plays.');
    }

    // Fails without: open() reading the cases again where the flow's cases_hash is not the one read beside the set
    public function test_a_start_whose_cases_changed_since_its_read_plays_the_set_stored_now(): void
    {
        $this->open();
        $version = $this->recordedVersion();
        [$others, $store] = $this->anotherSet();
        $this->atNextCheck = $store;

        $this->start($version, ['limit' => 3])->assertCreated();

        $evaluation = Evaluation::sole();
        $this->assertSame([$others->hash(), 2], [$evaluation->cases_hash, $evaluation->runs]);
    }

    // Fails without: reopen() reading the cases again where the flow's cases_hash is not the one read beside the set
    public function test_a_replay_whose_cases_changed_since_its_last_read_is_refused_and_changes_nothing(): void
    {
        $this->open();
        $failed = $this->errored($this->recordedVersion());
        [, $store] = $this->anotherSet();
        $once = count($this->checkLevelsOf(fn () => Flow::sole()->caseSet($this->app->make(Registry::class))));
        // At the first call of the second reading, the last before the rows: its flow is read by then.
        $wait = function () use (&$wait, $store, $once) {
            count($this->checkLevels) > $once ? $store() : $this->atNextCheck = $wait;
        };
        $this->atNextCheck = $wait;
        $this->checkLevels = [];

        $this->replay($failed, ['limit' => 3])->assertStatus(409)
            ->assertJsonPath('message', "The flow's cases have changed since this evaluation: play a new one.");

        $this->assertSame(['error', 0], [$failed->fresh()->status, $failed->fresh()->turn]);
        Queue::assertNothingPushed();
    }

    // Fails without: caseSetOrProblems() in Evaluating::read(), which tells a check that throws as the refusal it is
    public function test_a_check_that_throws_at_the_read_of_a_start_is_answered_as_today(): void
    {
        $this->open();
        $version = $this->recordedVersion();
        Exceptions::fake();
        $begun = 0;
        Event::listen(TransactionBeginning::class, function () use (&$begun) {
            $begun++;
        });
        $this->atNextCheck = fn () => throw new \RuntimeException('The host broke.');

        $levels = $this->checkLevelsOf(fn () => $this->start($version, ['limit' => 3])->assertStatus(409)
            ->assertJsonPath('message', "The flow decide's stored cases no longer validate here:")
            ->assertJsonPath('refusal', "The flow decide's stored cases no longer validate here:")
            ->assertJsonPath('problems', ["The check records could not be asked: it failed on the application's side."])
            ->assertJsonPath('plays', null));

        $this->assertSame([[PlexusConfig::db()->transactionLevel()], 0, 0], [$levels, $begun, Evaluation::count()]);
        Exceptions::assertReportedCount(1);
    }

    // Fails without: the limit judged before the cases are read
    public function test_a_limit_that_is_no_number_is_refused_before_any_check_is_called(): void
    {
        $this->open();
        $version = $this->recordedVersion();
        $failed = $this->errored($version);

        $levels = $this->checkLevelsOf(function () use ($version, $failed) {
            $this->start($version, ['limit' => '1,50'])->assertStatus(422);
            $this->replay($failed, ['limit' => '1,50'])->assertStatus(422);
        });

        $this->assertSame([], $levels);
    }

    public function test_an_estimate_of_nothing_is_not_found(): void
    {
        $this->open();

        foreach (['999', 'abc', '99999999999999999999'] as $id) {
            $this->estimate($id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
            $this->replayEstimate($id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    /** The condition node type, as it was, throwing from the asks of uses() after the first $after, or only on those up to $until when that is given. */
    private function aNodeTypeThatThrowsAfter(int $after, ?int $until = null): ThrowsOnALaterRead
    {
        $registry = $this->app->make(Registry::class);
        $type = new ThrowsOnALaterRead($registry->nodeType('condition'), $after, $until);
        $registry->node($type);

        return $type;
    }

    /** How many times the node type is asked by one whole read of the decide flow's version: the dialog's reading asks it that often. */
    private function asksOfOneNodeRead(Version $version): int
    {
        $registry = $this->app->make(Registry::class);
        $counted = new ThrowsOnALaterRead($registry->nodeType('condition'));
        $registry->node($counted);
        $version->componentsChanged();

        return $counted->asked;
    }

    // Fails without: `NotReplayable|ComponentsChanged` as the only exceptions Evaluating::unreplayable() makes a refusal of: the node type throws on the ask of wouldReplay(), the estimate's second reading, and its \RuntimeException is answered as the refusal with the host's own message, status 200
    public function test_a_replays_estimate_lets_a_host_node_types_exception_out_where_it_said_its_message(): void
    {
        $this->open();
        $version = $this->version();
        $failed = $this->errored($version);
        $this->assertSame(1, $this->asksOfOneNodeRead($version));
        // ofEvaluation() reads the type twice in read() (componentsChanged() and the estimate's unpriced()) and once in unreplayable().
        $this->aNodeTypeThatThrowsAfter(2);
        $this->withoutExceptionHandling();

        try {
            $this->replayEstimate($failed);
            $this->fail('The host\'s exception was answered as a refusal.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The host broke.', $error->getMessage());
        }
    }

    // Fails without: the same catch in Evaluating::replay(): the node type throws on the reopening's ask, the fourth, and the reading made again works, so the \RuntimeException is answered 409 with the host's own message as `message`
    public function test_a_replay_lets_a_host_node_types_exception_out_where_it_said_its_message(): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);
        $turn = $failed->turn;
        $this->aNodeTypeThatThrowsAfter(3, 4);
        $this->withoutExceptionHandling();

        try {
            $this->replay($failed, ['limit' => '3.00', 'estimate' => '1.20']);
            $this->fail('The host\'s exception was answered as a refusal.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The host broke.', $error->getMessage());
        }

        $this->assertSame('error', $failed->fresh()->status);
        $this->assertSame($turn, $failed->fresh()->turn);
        $this->assertSame(9, $failed->results()->count());
        Queue::assertNothingPushed();
    }

    // Fails without: `InvalidCases` among what Evaluating::replay()'s last catch answers when the reading made again holds no refusal: the check misses a good example only on the reopening's reads and works again at the reading made again, so the reopening's InvalidCases is thrown on, a 500, where it was a 409 with its own sentence
    public function test_a_replay_whose_reopening_alone_finds_the_cases_no_longer_validating_still_answers_409_with_that_sentence(): void
    {
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $failed = $this->errored($version);
        $turn = $failed->turn;
        $read = $this->asksOfOneRead();
        // ofEvaluation() reads the set twice. The reopening reads it again, as the stored hash has moved, and misses
        // every good example; the reading made again works.
        $asked = 0;
        $this->app->make(Registry::class)->check('ends_at', function (...$given) use (&$asked, $read) {
            $asked++;
            if ($asked === 1) {
                $this->moveTheStoredHash();
            }
            if ($asked > 2 * $read && $asked <= 3 * $read) {
                return 'It ended elsewhere.';
            }

            return Checks::endsAt(...$given);
        }, ['node'], Checks::endsAtProblems(...));

        $replay = $this->replay($failed, ['limit' => '3.00', 'estimate' => '1.20']);

        // The InvalidCases' own message: the reading made again held no refusal to put in its place.
        $replay->assertStatus(409);
        $this->assertStringStartsWith('Invalid cases: declining-1: good example 1 fails: ends_at: It ended elsewhere.', (string) $replay->json('message'));
        $this->assertSame('error', $failed->fresh()->status);
        $this->assertSame($turn, $failed->fresh()->turn);
        Queue::assertNothingPushed();
    }

    public function test_a_replay_of_an_error_with_every_result_stored_plays_nothing_and_settles_the_evaluation(): void
    {
        // A guard: it passes at once, as the server already takes this replay (the dashboard offers none of it).
        $this->open();
        $version = $this->version();
        $this->evaluation($version, '2.00');
        $stopped = $this->evaluation($version, '1.10', 20, ['status' => 'error', 'ended_because' => 'It was stopped by ada@example.com.', 'gate' => null]);
        // The helper's results sit in a group of its own; these are in the groups of the set, so that a gate can be drawn.
        $stopped->results()->where('case_id', 'like', 'declining-%')->update(['group' => 'declining']);
        $stopped->results()->where('case_id', 'like', 'answering-%')->update(['group' => 'answering']);

        $estimate = $this->replayEstimate($stopped)->assertOk();
        $this->assertSame(0, $estimate->json('plays'));
        $this->assertNull($estimate->json('refusal'));

        $this->replay($stopped, ['limit' => '3.00', 'estimate' => (string) $estimate->json('estimate.usd')])->assertOk()
            ->assertExactJson(['evaluation' => ['id' => $stopped->getKey(), 'status' => 'running']]);
        Queue::assertPushed(PlayEvaluation::class, 1);
        Queue::assertPushed(PlayEvaluation::class, fn (PlayEvaluation $job) => $job->evaluation === $stopped->getKey() && $job->turn === 2);

        $job = new PlayEvaluation($stopped->getKey(), 2);
        $job->handle($this->app->make(Evaluator::class));

        $settled = $stopped->fresh();
        $this->assertSame('passed', $settled->status);
        $this->assertNotNull($settled->gate);
        $this->assertSame(20, $settled->results()->count());
        $this->assertSame('1.100000', $settled->cost_usd);
    }
}
