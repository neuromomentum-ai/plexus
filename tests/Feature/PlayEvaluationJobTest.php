<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\Spending;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Jobs\PlayEvaluation;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

class PlayEvaluationJobTest extends TestCase
{
    use RefreshDatabase;

    private const JUDGE = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag a reply that says what the documents do not.', 'max_tokens' => 900];

    private Version $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function cases(array $change = []): array
    {
        return $change + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
    }

    private function store(array $set): void
    {
        $this->app->make(Plexus::class)->cases('decide', $set);
    }

    /** A set whose longest case has $turns turns, with the judge when one is given. */
    private function turned(int $turns, ?array $judge = null): void
    {
        $short = $this->cases()['cases'][0];
        $long = ['id' => 'long', 'turns' => array_fill(0, $turns, 'What do you build?')] + $short;
        $set = $this->cases(['runs' => 1, 'cases' => [$short, $long]]);
        if ($judge !== null) {
            $set['judge'] = $judge;
        }
        $this->store($set);
    }

    private function timeout(): int
    {
        $flow = Flow::whereKey($this->version->flow_id)->firstOrFail();

        return Worker::timeout($flow, $flow->caseSet($this->app->make(Registry::class)));
    }

    public function test_the_timeout_is_the_longest_case_at_the_time_limit_plus_the_judge_plus_slack()
    {
        $this->version->flow->update(['settings' => ['time_limit' => 35]]);
        $this->turned(3, self::JUDGE + ['timeout' => 120]);

        $this->assertSame(3 * 35 + 120 + 30, $this->timeout());
    }

    public function test_the_timeout_of_a_flow_with_no_time_limit_and_no_judge()
    {
        $this->turned(2);

        $this->assertSame(2 * 60 + 0 + 30, $this->timeout());
    }

    public function test_a_judge_that_names_no_timeout_adds_a_minute()
    {
        $this->turned(1, self::JUDGE);

        $this->assertSame(1 * 60 + 60 + 30, $this->timeout());
    }

    // Fails without: storedTimeout() and timeout() are two copies of one formula, and a change to one leaves the abandoned line off
    public function test_the_timeout_read_from_the_stored_cases_is_the_one_the_worker_is_given()
    {
        Flow::whereKey($this->version->flow_id)->update(['settings' => json_encode(['time_limit' => 12.5])]);

        foreach ([self::JUDGE + ['timeout' => 90], self::JUDGE, null] as $judge) {
            $this->turned(4, $judge);
            $flow = Flow::whereKey($this->version->flow_id)->firstOrFail();

            $this->assertSame($this->timeout(), Worker::storedTimeout($flow), json_encode($judge));
        }
        $this->assertSame(4 * 13 + 0 + 30, Worker::storedTimeout($flow));
    }

    public function test_a_fraction_of_a_second_of_time_limit_counts_as_the_next_whole_second()
    {
        // Written past the model's own check, as a row from before it may be.
        Flow::whereKey($this->version->flow_id)->update(['settings' => json_encode(['time_limit' => 2.5])]);
        $this->turned(2);

        $this->assertSame(2 * 3 + 30, $this->timeout());
    }

    public function test_the_queue_works_unless_it_is_sync_or_null_or_not_configured()
    {
        config(['queue.connections.nothing' => ['driver' => 'null'], 'queue.connections.stored' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']]);

        config(['queue.default' => 'sync']);
        $this->assertFalse(Worker::works(PlayEvaluation::class));
        config(['queue.default' => 'nothing']);
        $this->assertFalse(Worker::works(PlayEvaluation::class));
        config(['queue.default' => 'stored']);
        $this->assertTrue(Worker::works(PlayEvaluation::class));
        config(['queue.default' => 'missing']);
        $this->assertFalse(Worker::works(PlayEvaluation::class));
    }

    public function test_the_drivers_that_run_a_job_in_the_web_process_are_no_worker()
    {
        // deferred runs a job in the web process after the response, background in a process the web process spawns.
        config(['queue.connections.after' => ['driver' => 'deferred'], 'queue.connections.spawned' => ['driver' => 'background']]);

        config(['queue.default' => 'after']);
        $this->assertFalse(Worker::works(PlayEvaluation::class));
        config(['queue.default' => 'spawned']);
        $this->assertFalse(Worker::works(PlayEvaluation::class));
    }

    public function test_the_connection_plexus_names_decides_over_the_default()
    {
        config(['queue.default' => 'sync', 'queue.connections.stored' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']]);
        config(['plexus.queue.connection' => 'stored']);

        $this->assertTrue(Worker::works(PlayEvaluation::class));
    }

    // Fails without: an empty PLEXUS_QUEUE_CONNECTION read as the default connection, as a queued run's hand-over and Laravel read it.
    public function test_an_empty_queue_connection_is_the_default_connection()
    {
        config(['plexus.queue.connection' => '', 'queue.default' => 'database']);
        $this->assertTrue(Worker::works(PlayEvaluation::class));
        config(['queue.default' => 'sync']);
        $this->assertFalse(Worker::works(PlayEvaluation::class));
    }

    // Fails without: works() asking the connection a host's queue route sends the job's class to, where the setting is null.
    public function test_a_queue_route_of_a_job_to_a_connection_no_worker_plays_is_refused_for_that_job()
    {
        $this->routes();
        config(['plexus.queue.connection' => null, 'queue.default' => 'stored']);
        Queue::route(ResumeRun::class, connection: 'sync');

        $this->assertSame([false, true, true], [Worker::works(ResumeRun::class), Worker::works(RunQueued::class), Worker::works(PlayEvaluation::class)]);
    }

    // Fails without: works() asking the routed connection, where it read only the default.
    public function test_a_queue_route_of_a_job_to_a_connection_a_worker_plays_is_accepted_for_that_job()
    {
        $this->routes();
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        Queue::route(RunQueued::class, connection: 'stored');

        $this->assertSame([true, false], [Worker::works(RunQueued::class), Worker::works(ResumeRun::class)]);
    }

    // Fails without: the forward of the queue the job goes to read with the job's queue, as Laravel's dispatcher reads it.
    public function test_a_forward_of_the_queue_a_job_goes_to_is_the_connection_asked()
    {
        $this->routes();
        if (! method_exists(QueueManager::class, 'forward')) {
            $this->markTestSkipped('Queue forwards came later in Laravel 13 than routes.');
        }
        config(['plexus.queue.connection' => null, 'queue.default' => 'stored', 'plexus.queue.name' => 'plexus']);
        Queue::forward('plexus', connection: 'sync');

        $this->assertFalse(Worker::works(PlayEvaluation::class));
        $this->assertFalse(Worker::works(RunQueued::class));
    }

    // Fails without: the route asked only when the setting is null, as Laravel's dispatcher asks it only for a null connection.
    public function test_a_queue_connection_that_is_set_or_empty_is_not_routed()
    {
        $this->routes();
        config(['queue.default' => 'stored']);
        Queue::route(RunQueued::class, connection: 'sync');

        foreach (['stored', '', false, '0'] as $setting) {
            config(['plexus.queue.connection' => $setting]);
            $this->assertTrue(Worker::works(RunQueued::class), var_export($setting, true));
        }
    }

    /** Skips on Laravel 12, which has no queue routes; otherwise a connection a worker plays, `stored`. */
    private function routes(): void
    {
        if (! method_exists(QueueManager::class, 'route')) {
            $this->markTestSkipped('Queue routes are Laravel 13\'s.');
        }
        config(['queue.connections.stored' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']]);
    }

    private function evaluator(): Evaluator
    {
        return $this->app->make(Evaluator::class);
    }

    private function fake(AgentResult ...$results): FakeCaller
    {
        $fake = new FakeCaller(...$results);
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    private function decline(): AgentResult
    {
        return new AgentResult('', ['kind' => 'decline', 'lang' => 'en', 'text' => ''], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    /** The first case alone, played $runs times: a play per run, every one of them a decline. */
    private function plays(int $runs): FakeCaller
    {
        $this->store($this->cases(['runs' => $runs, 'cases' => [$this->cases()['cases'][0]]]));

        return $this->fake(...array_fill(0, $runs, $this->decline()));
    }

    private function job(Evaluation $evaluation, ?int $turn = null): PlayEvaluation
    {
        return new PlayEvaluation($evaluation->getKey(), $turn ?? $evaluation->fresh()->turn, 60);
    }

    private function handle(PlayEvaluation $job): void
    {
        $this->app->call([$job, 'handle']);
    }

    /** What an evaluation ended as, ids and times aside. */
    private function outcome(Evaluation $evaluation): array
    {
        $evaluation = $evaluation->fresh();

        return [
            'row' => collect($evaluation->getAttributes())->except(['id', 'started_at', 'resumed_at', 'finished_at', 'created_at', 'updated_at'])->all(),
            'finished' => $evaluation->finished_at !== null,
            'results' => $evaluation->results()->orderBy('id')->get()
                ->map(fn (EvaluationResult $result) => collect($result->getAttributes())->except(['id', 'evaluation_id', 'plexus_run_id', 'created_at', 'updated_at'])->all())
                ->all(),
        ];
    }

    public function test_a_job_plays_one_play_and_pushes_the_next_of_its_turn()
    {
        Queue::fake();
        $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);

        $this->handle($this->job($evaluation));

        $this->assertSame(1, $evaluation->results()->count());
        Queue::assertPushed(PlayEvaluation::class, 1);
        Queue::assertPushed(PlayEvaluation::class, fn (PlayEvaluation $next) => $next->evaluation === $evaluation->getKey() && $next->turn === 1);
        $this->assertSame(1, $evaluation->fresh()->turn, 'The job took its turn.');
    }

    public function test_the_job_that_stores_the_last_result_pushes_none_and_the_evaluation_has_ended()
    {
        Queue::fake();
        $this->plays(2);
        $evaluation = $this->evaluator()->open($this->version);

        $this->handle($this->job($evaluation));
        $this->handle($this->job($evaluation));

        Queue::assertPushed(PlayEvaluation::class, 1);
        $this->assertSame('passed', $evaluation->fresh()->status);
        $this->assertSame(2, $evaluation->results()->count());
    }

    public function test_a_job_plays_nothing_and_pushes_nothing_for_an_evaluation_that_is_not_running_its_turn()
    {
        Queue::fake();
        $this->plays(3);
        $stopped = $this->evaluator()->open($this->version);
        $this->evaluator()->stop($stopped, 'ada@example.com');
        $closed = $this->evaluator()->open($this->version);
        $this->evaluator()->stop($closed, null);
        $gone = $this->evaluator()->open($this->version);
        $gone->delete();
        $reopened = $this->evaluator()->open($this->version);
        $this->evaluator()->stop($reopened, null);
        $this->evaluator()->reopen($reopened);
        $fake = app(Caller::class);

        $this->handle($this->job($stopped));
        $this->handle($this->job($closed));
        $this->handle($this->job($gone, 0));
        $this->handle($this->job($reopened, 0));

        $this->assertSame([], $fake->specs);
        Queue::assertNothingPushed();
        $this->assertSame(0, EvaluationResult::count());
    }

    public function test_an_evaluation_at_its_limit_is_closed_by_the_job_that_finds_it_so_and_nothing_is_pushed()
    {
        Queue::fake();
        config(['plexus.prices' => ['m1' => ['input' => 1000, 'output' => 2000]]]);
        $this->plays(5);
        $evaluation = $this->evaluator()->open($this->version, null, '0.01');

        $this->handle($this->job($evaluation));
        Queue::assertPushed(PlayEvaluation::class, 1);
        $this->handle($this->job($evaluation));

        Queue::assertPushed(PlayEvaluation::class, 1);
        $closed = $evaluation->fresh();
        $this->assertSame('error', $closed->status);
        $this->assertSame('It reached its spending limit of 0.01 USD after 1 of 5 plays.', $closed->ended_because);
    }

    public function test_the_next_job_is_on_the_configured_connection_and_queue_and_has_the_timeout()
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'redis', 'plexus.queue.name' => 'plexus']);
        $this->version->flow->update(['settings' => ['time_limit' => 35]]);
        $this->store($this->cases(['runs' => 2, 'cases' => [['id' => 'long', 'turns' => ['a', 'b', 'c']] + $this->cases()['cases'][0]], 'judge' => self::JUDGE + ['timeout' => 120]]));
        $evaluation = $this->evaluator()->open($this->version);

        Worker::dispatch($evaluation);

        Queue::assertPushed(PlayEvaluation::class, fn (PlayEvaluation $job) => $job->connection === 'redis' && $job->queue === 'plexus' && $job->timeout === 255 && $job->tries === 1);
    }

    public function test_a_job_with_no_connection_or_queue_named_goes_to_the_default()
    {
        Queue::fake();
        $this->plays(1);
        $evaluation = $this->evaluator()->open($this->version);

        Worker::dispatch($evaluation);

        Queue::assertPushed(PlayEvaluation::class, fn (PlayEvaluation $job) => $job->connection === null && $job->queue === null);
    }

    public function test_a_chain_run_through_leaves_what_playing_it_whole_leaves()
    {
        config(['queue.default' => 'sync', 'plexus.prices' => ['m1' => ['input' => 1, 'output' => 2]]]);
        $this->store($this->cases(['runs' => 1]));
        $answers = [$this->decline(), $this->decline(), $this->decline(), new AgentResult('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.'], [], 'stop', new Usage('anthropic', 'm1', 10, 5)), new AgentResult('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'A flow of 3 steps is quick.'], [], 'stop', new Usage('anthropic', 'm1', 10, 5))];
        $this->fake(...$answers);
        $whole = $this->evaluator()->play($this->version);
        $wholeMark = $this->version->fresh()->evaluation;

        $this->fake(...$answers);
        $chained = $this->evaluator()->open($this->version);
        Worker::dispatch($chained);

        $this->assertSame('passed', $chained->fresh()->status);
        $this->assertSame(4, $chained->fresh()->turn, 'Each of the four jobs that played took a turn.');
        $this->assertGreaterThan(0, (float) $chained->fresh()->cost_usd);
        $this->assertEquals(collect($this->outcome($whole))->except('row')->all(), collect($this->outcome($chained))->except('row')->all());
        $this->assertEquals(collect($this->outcome($whole)['row'])->except('turn')->all(), collect($this->outcome($chained)['row'])->except('turn')->all());
        $version = $this->version->fresh();
        $this->assertSame('passed', $version->state);
        $this->assertSame($chained->getKey(), $version->evaluation['evaluation']);
        $this->assertEquals(collect($wholeMark)->except('evaluation')->all(), collect($version->evaluation)->except('evaluation')->all());
    }

    public function test_a_next_dispatch_that_throws_closes_the_evaluation_keeps_the_result_and_is_let_out()
    {
        $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        // A connection that is not configured: the next job cannot be queued.
        config(['plexus.queue.connection' => 'missing']);

        try {
            $this->handle($this->job($evaluation));
            $this->fail('The dispatch that failed was not let out.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('missing', $error->getMessage());
        }

        $closed = $evaluation->fresh();
        $this->assertSame('error', $closed->status);
        // The exception is let out, so the queue keeps it among the failed jobs and reports it; the row keeps the sentence.
        $this->assertSame('It stopped because a play could not be handed to the queue.', $closed->ended_because);
        $this->assertStringNotContainsString($error->getMessage(), $closed->ended_because);
        $this->assertSame(1, $closed->results()->count());
    }

    public function test_a_second_copy_of_a_job_plays_nothing_and_pushes_nothing()
    {
        Queue::fake();
        $fake = $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        $first = $this->job($evaluation);
        $second = $this->job($evaluation);

        $this->handle($first);
        $played = count($fake->specs);
        $left = $this->outcome($evaluation);
        $this->handle($second);

        $this->assertSame($played, count($fake->specs));
        Queue::assertPushed(PlayEvaluation::class, 1);
        $this->assertSame($left, $this->outcome($evaluation));
    }

    public function test_a_job_of_a_turn_passed_or_not_reached_or_from_before_a_stop_takes_nothing()
    {
        Queue::fake();
        $fake = $this->plays(5);
        $evaluation = $this->evaluator()->open($this->version);
        Evaluation::whereKey($evaluation->getKey())->update(['turn' => 3]);
        $this->handle($this->job($evaluation, 0));
        $this->handle($this->job($evaluation, 5));

        $this->assertSame([], $fake->specs);
        Queue::assertNothingPushed();
        $this->assertSame(3, $evaluation->fresh()->turn);

        Evaluation::whereKey($evaluation->getKey())->update(['turn' => 0]);
        $this->handle($this->job($evaluation->fresh()));
        $queued = Queue::pushed(PlayEvaluation::class)->first();
        $this->assertSame(1, $queued->turn);
        $this->evaluator()->stop($evaluation, null);
        $this->evaluator()->reopen($evaluation);
        $this->assertSame(3, $evaluation->turn, 'A reopening adds two.');
        $played = count($fake->specs);

        $this->handle($queued);

        $this->assertSame($played, count($fake->specs));
        $this->assertSame(3, $evaluation->fresh()->turn);
        Queue::assertPushed(PlayEvaluation::class, 1);
    }

    public function test_a_job_whose_evaluation_is_stopped_and_reopened_after_it_took_its_turn_plays_nothing_of_the_new_turn()
    {
        Queue::fake();
        $fake = $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        $job = $this->job($evaluation);

        // Between the job's taking of its turn and its play: the moment the conditional update that takes the turn
        // has run, someone stops the evaluation and replays it, as a person in the browser would. Listened for on the
        // connection, since the update is a query, not a model's save, and fires no model event.
        $reopened = false;
        DB::listen(function (QueryExecuted $query) use ($evaluation, &$reopened) {
            if ($reopened || ! str_starts_with(strtolower($query->sql), 'update') || ! str_contains($query->sql, 'turn')) {
                return;
            }
            $reopened = true;
            $this->evaluator()->stop($evaluation, null);
            $this->evaluator()->reopen($evaluation);
        });

        $this->handle($job);

        $this->assertTrue($reopened);
        $this->assertSame([], $fake->specs);
        Queue::assertNothingPushed();
        $row = $evaluation->fresh();
        $this->assertSame(['running', 3], [$row->status, $row->turn], 'The job took turn 1 and the reopening made turn 3.');
        $this->assertSame(0, $row->results()->count());
    }

    public function test_a_job_arriving_for_an_abandoned_evaluation_closes_it_and_plays_nothing()
    {
        Queue::fake();
        $fake = $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        // No worker took the first job for longer than the minutes: its start is past the line, and it has no result.
        $this->travel(16)->minutes();

        $this->handle($this->job($evaluation));

        $this->assertSame([], $fake->specs);
        Queue::assertNothingPushed();
        $closed = $evaluation->fresh();
        $this->assertSame('error', $closed->status);
        $this->assertSame('It was abandoned: no result was stored for 15 minutes.', $closed->ended_because);
        $this->assertNotNull($closed->finished_at);
        $this->assertSame(0, $closed->turn, 'The turn was never taken.');
    }

    public function test_a_job_arriving_after_the_last_result_is_older_than_the_minutes_closes_the_evaluation()
    {
        Queue::fake();
        $fake = $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        $this->handle($this->job($evaluation));
        $this->assertCount(1, $fake->specs);
        $next = Queue::pushed(PlayEvaluation::class)->first();
        $this->travel(16)->minutes();

        $this->handle($next);

        $this->assertCount(1, $fake->specs, 'Nothing more is asked.');
        Queue::assertPushed(PlayEvaluation::class, 1);
        $this->assertSame('It was abandoned: no result was stored for 15 minutes.', $evaluation->fresh()->ended_because);
        $this->assertSame(1, $evaluation->results()->count());
    }

    public function test_a_job_for_an_evaluation_started_a_minute_ago_plays_as_before()
    {
        Queue::fake();
        $fake = $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        $this->travel(1)->minutes();

        $this->handle($this->job($evaluation));

        $this->assertCount(1, $fake->specs);
        Queue::assertPushed(PlayEvaluation::class, 1);
        $this->assertSame(['running', 1], [$evaluation->fresh()->status, $evaluation->fresh()->turn]);
    }

    public function test_an_abandoned_evaluation_closed_by_its_job_holds_nothing_of_the_ceiling_and_takes_no_turn_again()
    {
        Queue::fake();
        config(['plexus.evaluations.monthly_limit_usd' => '10']);
        $fake = $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version, null, '2.00');
        $this->assertSame('2.00', Spending::reserved());
        $this->travel(16)->minutes();
        $first = $this->job($evaluation);
        $second = $this->job($evaluation);

        $this->handle($first);

        $this->assertSame('error', $evaluation->fresh()->status);
        $this->assertSame('0.00', Spending::reserved());
        $this->assertSame('10.00', Spending::left());

        $this->handle($second);

        $this->assertSame([], $fake->specs);
        Queue::assertNothingPushed();
        $this->assertFalse($evaluation->fresh()->takeTurn(0));
        $this->assertSame('It was abandoned: no result was stored for 15 minutes.', $evaluation->fresh()->ended_because);
    }

    /** The queue's own call when it gives a job up: after its attempts are spent, without handle(). */
    private function failed(PlayEvaluation $job, ?\Throwable $why = null): void
    {
        $job->failed($why ?? new MaxAttemptsExceededException(PlayEvaluation::class.' has been attempted too many times.'));
    }

    public function test_a_job_given_up_after_it_took_its_turn_and_its_worker_died_closes_the_evaluation_keeping_its_results()
    {
        Queue::fake();
        $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        $this->handle($this->job($evaluation));
        $next = Queue::pushed(PlayEvaluation::class)->first();
        // Its worker took the turn and was killed in the middle of the play: nothing was stored of it.
        $this->assertTrue($evaluation->fresh()->takeTurn($next->turn));

        $this->failed($next);

        $closed = $evaluation->fresh();
        $this->assertSame('error', $closed->status);
        $this->assertSame('It stopped because its worker did not finish a play.', $closed->ended_because);
        $this->assertNotNull($closed->finished_at);
        $this->assertSame(1, $closed->results()->count());
        Queue::assertPushed(PlayEvaluation::class, 1);
    }

    public function test_a_job_given_up_before_it_took_its_turn_closes_the_evaluation_likewise()
    {
        Queue::fake();
        $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);

        $this->failed($this->job($evaluation), new \RuntimeException('A worker was lost.'));

        $closed = $evaluation->fresh();
        $this->assertSame('error', $closed->status);
        $this->assertSame('It stopped because its worker did not finish a play.', $closed->ended_because);
        $this->assertSame(0, $closed->turn);
        Queue::assertNothingPushed();
    }

    public function test_a_job_given_up_after_play_one_closed_the_evaluation_on_its_error_changes_nothing()
    {
        Queue::fake();
        $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        $job = $this->job($evaluation);
        // The job took its turn and its play threw: playOne() closed the evaluation at that turn, as it stores it, and
        // let the error out, which fails the job. (A caller's own error is a play's result, not a throw, so the row is
        // written here as playOne() writes it.)
        $this->assertTrue($evaluation->fresh()->takeTurn($job->turn));
        Evaluation::whereKey($evaluation->getKey())->update(['status' => 'error', 'finished_at' => now(), 'ended_because' => 'It stopped on an error: Connection lost.']);
        $left = $this->outcome($evaluation);

        $this->failed($job, new \RuntimeException('Connection lost.'));

        $this->assertSame($left, $this->outcome($evaluation));
    }

    public function test_a_real_database_queue_that_gives_up_a_job_whose_worker_died_closes_the_evaluation()
    {
        // The queue's tables are made here, and on MariaDB and MySQL a table made commits the test's transaction, which
        // would leave this test's rows to the next one. SQLite and PostgreSQL make tables inside a transaction, so they run it.
        // What is proven is the framework's, not the database's.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Making a table here would commit the test\'s transaction on this database.');
        }

        // Laravel's own tables for a database queue and its failed jobs, as `make:queue-table` and the skeleton make them.
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
        config([
            'queue.connections.stored' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
            'plexus.queue.connection' => 'stored',
        ]);
        $fake = $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        Worker::dispatch($evaluation);
        // A worker reserved the job, took the turn and was killed in the middle of the play.
        DB::table('jobs')->update(['attempts' => 1, 'reserved_at' => now()->getTimestamp()]);
        $this->assertTrue($evaluation->fresh()->takeTurn(0));
        $this->travel(91)->seconds();

        $this->artisan('queue:work', ['connection' => 'stored', '--once' => true])->assertExitCode(0);

        $this->assertSame([], $fake->specs, 'Nothing was played again.');
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $closed = $evaluation->fresh();
        $this->assertSame('error', $closed->status);
        $this->assertSame('It stopped because its worker did not finish a play.', $closed->ended_because);
    }

    public function test_a_job_given_up_for_an_evaluation_reopened_since_leaves_it_running()
    {
        Queue::fake();
        $this->plays(3);
        $reopened = $this->evaluator()->open($this->version);
        $job = $this->job($reopened);
        $this->assertTrue($reopened->fresh()->takeTurn(0));
        $this->evaluator()->stop($reopened, null);
        $this->evaluator()->reopen($reopened);
        $this->assertSame(3, $reopened->fresh()->turn);

        $this->failed($job);

        $row = $reopened->fresh();
        $this->assertSame(['running', 3, null], [$row->status, $row->turn, $row->ended_because]);
    }

    public function test_a_job_never_run_and_given_up_after_its_evaluation_was_stopped_and_reopened_leaves_the_replay_running()
    {
        Queue::fake();
        $fake = $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);
        // Its worker reserved the job of turn 0 and died before it took the turn: the row stays at turn 0.
        $stale = $this->job($evaluation);
        $this->evaluator()->stop($evaluation, null);
        $this->evaluator()->reopen($evaluation);
        Worker::dispatch($evaluation->fresh());
        $next = Queue::pushed(PlayEvaluation::class)->first();

        $this->failed($stale);

        $row = $evaluation->fresh();
        $this->assertSame(['running', null], [$row->status, $row->ended_because], 'The replay is not the turn after the stale job\'s.');

        $this->handle($next);

        $this->assertCount(1, $fake->specs, 'The replay\'s own job plays.');
        $this->assertSame(1, $evaluation->results()->count());
    }

    public function test_a_job_given_up_for_an_evaluation_that_passed_changes_nothing()
    {
        Queue::fake();
        $this->plays(1);
        $passed = $this->evaluator()->open($this->version);
        $last = $this->job($passed);
        $this->handle($last);
        $this->assertSame('passed', $passed->fresh()->status);
        $left = $this->outcome($passed);

        $this->failed($last);

        $this->assertSame($left, $this->outcome($passed));
        Queue::assertNothingPushed();
    }

    public function test_a_turn_is_taken_once_and_only_by_a_running_evaluation()
    {
        $this->plays(3);
        $evaluation = $this->evaluator()->open($this->version);

        $this->assertTrue($evaluation->takeTurn(0));
        $this->assertSame(1, $evaluation->turn);
        $this->assertSame(1, $evaluation->fresh()->turn);
        $this->assertFalse($evaluation->takeTurn(0));
        $this->assertSame(1, $evaluation->fresh()->turn);

        $this->evaluator()->stop($evaluation, null);
        $this->assertFalse($evaluation->takeTurn(1));
        $this->assertSame(1, $evaluation->fresh()->turn);
    }
}
