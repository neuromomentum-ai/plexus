<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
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
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;

class QueuedRunsTest extends TestCase
{
    use ClosureFlow;
    use ListeningFlow;
    use QueuedFlow;
    use RefreshDatabase;
    use TakesInput;

    private const ORDER = [['name' => 'order', 'type' => 'integer', 'required' => true]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->decide();
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    private function otherFlowsRun(string $key): Flow
    {
        $other = Flow::create(['slug' => 'other', 'name' => 'Other']);
        Run::create([
            'flow_id' => $other->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'manual', 'status' => 'queued',
            'input' => [], 'queued_at' => now(), 'started_at' => now(), 'request_key' => $key,
        ]);

        return $other;
    }

    // Fails without: a version to play checked against the flow before anything is stored.
    public function test_a_version_of_another_flow_is_not_asked_for(): void
    {
        Queue::fake();
        $other = $this->flowThat('other');

        try {
            $this->app->make(QueuedRuns::class)->ask($this->flow, ['text' => 'Hi'], version: $other->activeVersion);
            $this->fail('A version of another flow was asked for.');
        } catch (\InvalidArgumentException $error) {
            $this->assertSame('The version belongs to the flow other, not to decide.', $error->getMessage());
        }

        $this->assertSame(0, Run::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_the_job_carries_the_time_the_run_was_asked_for_as_unix_seconds()
    {
        Queue::fake();
        $before = time();

        $this->plexus()->queue('decide', ['text' => 'Hi']);

        Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->asked >= $before && $job->asked <= time());
    }

    public function test_queue_stores_a_waiting_run_of_the_active_version_and_hands_one_job_over()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->travelTo('2026-12-04 08:00:00');

        $run = $this->plexus()->queue('decide', ['text' => 'Hi'], 'ada', 'draft', 'order-7');

        $this->assertTrue($run->exists);
        $this->assertTrue($run->wasRecentlyCreated);
        $stored = Run::sole();
        $this->assertSame(
            ['queued', 'manual', 'ada', 'draft', 'order-7', ['text' => 'Hi'], null, null],
            [$stored->status, $stored->triggered_by, $stored->caller, $stored->tag, $stored->request_key, $stored->input, $stored->thread_id, $stored->finished_at],
        );
        $this->assertSame($this->version->getKey(), (int) $stored->version_id);
        $this->assertSame('2026-12-04 08:00:00', $stored->queued_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-04 08:00:00', $stored->started_at->format('Y-m-d H:i:s'));
        Queue::assertPushed(RunQueued::class, 1);
        Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->run === $stored->getKey() && $job->timeout === 270 && $job->tries === 1 && $job->connection === null && $job->queue === null);
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_the_job_goes_to_the_evaluations_connection_and_to_the_runs_own_queue_when_one_is_named()
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'redis', 'plexus.queue.name' => 'plexus']);
        $this->flow->update(['settings' => ['time_limit' => 300]]);

        $this->plexus()->queue('decide', ['text' => 'a']);
        config(['plexus.queued' => ['queue' => 'plexus-runs']]);
        $this->plexus()->queue('decide', ['text' => 'b']);

        $this->assertSame(
            [['redis', 'plexus', 330], ['redis', 'plexus-runs', 330]],
            Queue::pushed(RunQueued::class)->map(fn (RunQueued $job) => [$job->connection, $job->queue, $job->timeout])->all(),
        );
    }

    public function test_the_same_key_asked_twice_is_one_run_and_one_job()
    {
        Queue::fake();

        $first = $this->plexus()->queue('decide', ['text' => 'Hi'], key: 'order-7');
        $again = $this->plexus()->queue('decide', ['text' => 'Hi again'], key: 'order-7');

        $this->assertTrue($again->is($first));
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(['text' => 'Hi'], $again->input);
        $this->assertSame(1, Run::count());
        Queue::assertPushed(RunQueued::class, 1);
    }

    public function test_two_askings_of_one_key_at_once_are_one_run_which_the_unique_index_holds()
    {
        Queue::fake();
        $other = null;
        // The moment this asking has looked for the key and found none, another asking stores it. Listened for on the
        // connection, as PlayEvaluationJobTest does for a turn.
        DB::listen(function (QueryExecuted $query) use (&$other) {
            if ($other !== null || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'plexus_runs') || ! str_contains($query->sql, 'request_key')) {
                return;
            }
            $other = $this->queued(['request_key' => 'order-7', 'input' => ['text' => 'The other asking']]);
        });

        $run = $this->plexus()->queue('decide', ['text' => 'Hi'], key: 'order-7');

        $this->assertNotNull($other);
        $this->assertTrue($run->is($other));
        $this->assertFalse($run->wasRecentlyCreated);
        $this->assertSame(1, Run::count());
        Queue::assertNothingPushed();
    }

    public function test_a_key_held_by_a_run_that_waited_too_long_answers_it_closed_as_expired()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $first = $this->plexus()->queue('decide', ['text' => 'a'], null, null, 'order-7');
        $this->travel(16)->minutes();

        $again = $this->plexus()->queue('decide', ['text' => 'a'], null, null, 'order-7');

        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame([$first->getKey(), 'failed', 'expired'], [$again->getKey(), $again->status, $again->failure]);
        $this->assertSame('The run waited on the queue for more than 15 minutes and was not played.', $again->error);
        $this->assertSame(1, Run::count());
        Queue::assertPushed(RunQueued::class, 1);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($first) && $event->run->failure === 'expired');
    }

    public function test_a_run_the_fences_refuse_when_it_is_asked_for_is_returned_unsaved_and_nothing_is_queued()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->flow->update(['settings' => [
            'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]],
            'refused' => ['rate' => 'Slow down.'],
        ]]);

        $first = $this->plexus()->queue('decide', ['text' => 'a'], 'ada');
        // The first still waits: it counts toward the limit as a running one does.
        $second = $this->plexus()->queue('decide', ['text' => 'b'], 'ada', null, 'order-7');

        $this->assertSame('queued', $first->status);
        $this->assertFalse($second->exists);
        $this->assertSame(['refused', 'rate', ['text' => 'Slow down.'], 'ada', 'manual'], [$second->status, $second->failure, $second->output, $second->caller, $second->triggered_by]);
        $this->assertSame(1, Run::count());
        Queue::assertPushed(RunQueued::class, 1);
        Event::assertNotDispatched(RunEnded::class);

        // It has expired and nothing has closed it: it holds the limit no more.
        $this->travel(16)->minutes();
        $this->assertSame('queued', $first->fresh()->status);
        $this->assertSame('queued', $this->plexus()->queue('decide', ['text' => 'c'], 'ada', null, 'order-7')->status);
    }

    public function test_a_run_that_cannot_be_handed_to_the_queue_is_closed_at_once_and_the_exception_is_let_out()
    {
        Event::fake([RunEnded::class]);
        // A connection that is not configured: the job cannot be handed over.
        config(['plexus.queue.connection' => 'missing']);

        try {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            $this->fail('The exception of the queue was not let out.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('missing', $error->getMessage());
        }

        $stored = Run::sole();
        $this->assertSame(['failed', 'queue', 'The run could not be handed to the queue.'], [$stored->status, $stored->failure, $stored->error]);
        $this->assertNotNull($stored->finished_at);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: `mail` among Trigger::words(), for which notHanded() reports a listener's failure without its values.
    public function test_a_mails_failed_hand_over_carries_no_value(): void
    {
        Exceptions::fake();
        config(['plexus.queue.connection' => 'missing']);
        Event::listen(RunEnded::class, function (RunEnded $event) {
            throw new QueryException('testing', 'insert into "seen" ("input") values (?)', [json_encode($event->run->input)], new \PDOException('No such table.'));
        });

        try {
            $this->app->make(QueuedRuns::class)->ask($this->flow, ['mailbox' => 'support', 'fields' => ['subject' => 'SECRET-4711'], 'text' => 'Hi'], 'mail');
            $this->fail('The exception of the queue was not let out.');
        } catch (\InvalidArgumentException) {
        }

        [$reported] = Exceptions::reported();
        $this->assertStringNotContainsString('SECRET-4711', (string) $reported);
    }

    public function test_the_exception_of_the_queue_is_the_one_let_out_when_a_listener_throws_as_the_run_is_closed()
    {
        Exceptions::fake();
        config(['plexus.queue.connection' => 'missing']);
        Event::listen(RunEnded::class, fn () => throw new \RuntimeException('listener'));

        try {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            $this->fail('No exception was let out.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('missing', $error->getMessage());
        } catch (\RuntimeException $error) {
            $this->fail('The listener\'s exception was let out in place of the queue\'s: '.$error->getMessage());
        }

        $stored = Run::sole();
        $this->assertSame(['failed', 'queue'], [$stored->status, $stored->failure]);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'listener');
    }

    public function test_on_a_driver_that_plays_at_once_a_listener_that_throws_is_let_out_and_the_run_stays_done()
    {
        config(['queue.default' => 'sync']);
        $this->fake($this->answer('Hello.'));
        Event::listen(RunEnded::class, fn () => throw new \RuntimeException('listener'));

        try {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            $this->fail('The exception of the listener was swallowed.');
        } catch (\RuntimeException $error) {
            $this->assertSame('listener', $error->getMessage());
        }

        $stored = Run::sole();
        $this->assertSame(['done', null, null], [$stored->status, $stored->failure, $stored->error]);
        $this->assertSame('Hello.', $stored->output['text']);
    }

    public function test_with_a_driver_that_plays_at_once_queue_returns_the_run_as_it_ended()
    {
        config(['queue.default' => 'sync']);
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));

        $run = $this->plexus()->queue('decide', ['text' => 'Hi']);

        $this->assertCount(1, $fake->specs);
        $this->assertSame(['done', 'Hello.'], [$run->status, $run->output['text']]);
        $this->assertNotNull($run->finished_at);
        $this->assertTrue($run->wasRecentlyCreated);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_a_trigger_may_have_its_refused_run_stored_and_the_event_is_raised_for_it_once()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->flow->update(['settings' => ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]], 'refused' => ['rate' => 'Slow down.']]]);
        $runs = $this->app->make(QueuedRuns::class);

        $runs->ask($this->flow, ['text' => 'a'], 'schedule', 'schedule:monday', null, 'schedule:monday:2026-12-07T08:00', true);
        $refused = $runs->ask($this->flow, ['text' => 'a'], 'schedule', 'schedule:monday', null, 'schedule:monday:2026-12-07T08:01', true);

        $this->assertTrue($refused->exists);
        $stored = $refused->fresh();
        $this->assertSame(
            ['refused', 'rate', ['text' => 'Slow down.'], 'schedule', 'schedule:monday', 'schedule:monday:2026-12-07T08:01'],
            [$stored->status, $stored->failure, $stored->output, $stored->triggered_by, $stored->caller, $stored->request_key],
        );
        $this->assertNotNull($stored->queued_at);
        $this->assertNotNull($stored->started_at);
        $this->assertNotNull($stored->finished_at);
        Queue::assertPushed(RunQueued::class, 1);
        Event::assertDispatchedTimes(RunEnded::class, 1);

        // The same minute ticked again finds the stored refusal and starts nothing.
        $this->assertTrue($runs->ask($this->flow, ['text' => 'a'], 'schedule', 'schedule:monday', null, 'schedule:monday:2026-12-07T08:01', true)->is($stored));
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_an_unknown_flow_is_unknown_and_a_flow_with_no_active_version_has_no_row_and_no_job()
    {
        Queue::fake();

        try {
            $this->plexus()->queue('nope', ['text' => 'Hi']);
            $this->fail('UnknownFlow was not thrown.');
        } catch (UnknownFlow) {
            $this->assertSame(0, Run::count());
        }

        $this->flow->update(['active_version_id' => null]);
        try {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            $this->fail('NoActiveVersion was not thrown.');
        } catch (NoActiveVersion) {
            $this->assertSame(0, Run::count());
        }
        Queue::assertNothingPushed();
    }

    public function test_a_key_that_is_held_is_answered_before_the_version_or_the_fences_are_asked()
    {
        Queue::fake();
        $held = $this->plexus()->queue('decide', ['text' => 'Hi'], 'ada', key: 'order-7');
        $this->flow->update(['active_version_id' => null, 'settings' => [
            'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]],
        ]]);

        $again = $this->plexus()->queue('decide', ['text' => 'Hi'], 'ada', key: 'order-7');

        $this->assertTrue($again->is($held));
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(1, Run::count());
        Queue::assertPushed(RunQueued::class, 1);
    }

    public function test_a_key_out_of_bounds_and_a_kind_of_start_that_is_not_one_are_refused_with_nothing_stored()
    {
        Queue::fake();
        $runs = $this->app->make(QueuedRuns::class);

        foreach (['', str_repeat('k', 192)] as $key) {
            try {
                $this->plexus()->queue('decide', ['text' => 'Hi'], key: $key);
                $this->fail('A key out of bounds was accepted.');
            } catch (\InvalidArgumentException $error) {
                $this->assertSame('A key is 1 to 191 characters.', $error->getMessage());
            }
        }
        foreach (['chat', 'evaluation', StartedBy::SUBFLOW] as $by) {
            try {
                $runs->ask($this->flow, ['text' => 'Hi'], $by);
                $this->fail('Another kind of start was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }

        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
    }

    // Fails without: StartedBy::MAIL in StartedBy::QUEUED
    public function test_a_queued_run_can_be_started_by_a_mail()
    {
        Queue::fake();

        $this->app->make(QueuedRuns::class)->ask($this->flow, ['text' => 'Hi'], StartedBy::MAIL);

        $this->assertSame(['mail', 'queued'], [Run::sole()->triggered_by, Run::sole()->status]);
    }

    // Fails without: StartedBy::MCP in StartedBy::QUEUED
    public function test_a_queued_run_can_be_started_by_an_outside_agent(): void
    {
        Queue::fake();

        $this->app->make(QueuedRuns::class)->ask($this->flow, ['text' => 'Hi'], StartedBy::MCP, 'agent:desk-agent');

        $this->assertSame(['mcp', 'agent:desk-agent'], [Run::sole()->triggered_by, Run::sole()->caller]);
    }

    // Fails without: the sentence of a queued run's kinds composed from StartedBy::QUEUED
    public function test_an_unknown_kind_is_refused_with_the_queued_kinds_named()
    {
        Queue::fake();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A queued run is manual, draft, schedule, webhook, record, event, flow, mail or mcp.');

        $this->app->make(QueuedRuns::class)->ask($this->flow, ['text' => 'Hi'], 'cron');
    }

    // Fails without: StartedBy::FLOW in StartedBy::QUEUED
    public function test_a_run_is_asked_by_a_flows_end()
    {
        Queue::fake();

        $this->app->make(QueuedRuns::class)->ask($this->flow, ['text' => 'Hi'], StartedBy::FLOW);

        $this->assertSame(['flow', 'queued'], [Run::sole()->triggered_by, Run::sole()->status]);
    }

    // Fails without: StartedBy::FLOW among the kinds whose reports QueuedRuns::reportable() strips of values
    public function test_what_is_reported_of_a_run_a_flows_end_asked_for_holds_no_value()
    {
        Exceptions::fake();
        // A connection that is not configured: the hand-over fails and the run is closed, which tells the listener.
        config(['plexus.queue.connection' => 'missing']);
        Event::listen(RunEnded::class, function (RunEnded $event) {
            throw new QueryException('testing', 'insert into "seen" ("input") values (?)', [json_encode($event->run->input)], new \PDOException('No such table.'));
        });

        try {
            $this->app->make(QueuedRuns::class)->ask($this->flow, ['fields' => ['note' => 'A secret.']], StartedBy::FLOW);
            $this->fail('The hand-over did not fail.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('missing', $error->getMessage());
        }

        [$reported] = Exceptions::reported();
        $this->assertStringContainsString('insert into "seen" ("input") values (?)', $reported->getMessage());
        $this->assertStringNotContainsString('A secret.', (string) $reported);
    }

    public function test_a_key_of_191_characters_is_stored_whole()
    {
        Queue::fake();
        $key = str_repeat('k', 191);

        $this->plexus()->queue('decide', ['text' => 'Hi'], key: $key);

        $this->assertSame($key, Run::sole()->request_key);
    }

    public function test_the_unique_index_holds_a_key_in_its_flow_alone()
    {
        $this->queued(['request_key' => 'order-7']);

        try {
            // A savepoint: on PostgreSQL a failed statement aborts the test's transaction, and the counts after need it.
            DB::connection(config('plexus.connection'))->transaction(fn () => $this->queued(['request_key' => 'order-7']));
            $this->fail('The index let a second row of the key in.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, Run::count());
        }

        $this->queued();
        $this->queued();
        $this->assertSame(3, Run::count());

        $this->otherFlowsRun('order-7');
        $this->assertSame(4, Run::count());
    }

    public function test_a_key_is_compared_as_the_database_compares_it()
    {
        Queue::fake();
        $this->plexus()->queue('decide', ['text' => 'Hi'], key: 'order-7');
        $one = Run::where('request_key', 'order-7')->where('request_key', 'ORDER-7')->exists();

        $this->plexus()->queue('decide', ['text' => 'Hi'], key: 'ORDER-7');

        $this->assertSame($one ? 1 : 2, Run::count());
        Queue::assertPushed(RunQueued::class, $one ? 1 : 2);
    }

    public function test_a_run_not_handed_over_keeps_its_key_and_stores_nothing_of_the_queues_message()
    {
        config(['plexus.queue.connection' => 'missing']);
        try {
            $this->plexus()->queue('decide', ['text' => 'Hi'], key: 'order-7');
            $this->fail('The exception of the queue was not let out.');
        } catch (\InvalidArgumentException) {
        }
        $failed = Run::sole();
        $this->assertStringNotContainsString('missing', (string) $failed->error);
        $this->assertSame('order-7', $failed->request_key);

        Queue::fake();
        $again = $this->plexus()->queue('decide', ['text' => 'Hi'], key: 'order-7');

        $this->assertTrue($again->is($failed));
        $this->assertSame('failed', $again->status);
        $this->assertSame(1, Run::count());
        Queue::assertNothingPushed();
    }

    public function test_refuse_stores_a_refused_row_and_raises_the_event_once_with_no_job()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);

        $run = $this->app->make(QueuedRuns::class)->refuse($this->flow, $this->version, ['text' => 'Hi'], 'schedule', null, null, null, new Refusal('overlap', ''));

        $stored = Run::sole();
        $this->assertTrue($run->is($stored));
        $this->assertSame(['refused', 'overlap', ['text' => '']], [$stored->status, $stored->failure, $stored->output]);
        $this->assertNotNull($stored->finished_at);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Queue::assertNothingPushed();
    }

    public function test_refuse_with_a_key_that_is_held_answers_the_holder_and_raises_nothing()
    {
        Event::fake([RunEnded::class]);
        $held = $this->queued(['request_key' => 'k1']);

        $run = $this->app->make(QueuedRuns::class)->refuse($this->flow, $this->version, ['text' => 'Hi'], 'schedule', null, null, 'k1', new Refusal('overlap', ''));

        $this->assertTrue($run->is($held));
        $this->assertSame(1, Run::count());
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_on_a_driver_that_plays_at_once_a_run_the_second_asking_refuses_comes_back_refused_and_one_whose_play_fails_comes_back_failed()
    {
        config(['queue.default' => 'sync']);
        // The fences say yes when the run is asked for and no when it is played: what a burst, or a day spent between
        // the two, does.
        $this->app->instance(Fences::class, new class($this->app->make(Registry::class), $this->app->make(Breaker::class)) extends Fences
        {
            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                return null;
            }

            public function again(Flow $flow, Version $version): ?Refusal
            {
                return new Refusal('budget', 'Closed.');
            }
        });

        $refused = $this->plexus()->queue('decide', ['text' => 'b']);

        $this->assertSame(['refused', 'budget', true, true], [$refused->status, $refused->failure, $refused->exists, $refused->wasRecentlyCreated]);
        $this->assertSame(['text' => 'Closed.'], $refused->output);

        $this->app->forgetInstance(Fences::class);
        $this->app->offsetUnset(Fences::class);
        $this->fake(new AgentResult('', null, [], 'error', new Usage('anthropic', 'm1', 1, 1)));
        $failed = $this->plexus()->queue('decide', ['text' => 'c']);
        $this->assertSame('failed', $failed->status);
    }

    public function test_a_real_database_queue_plays_a_queued_run_once_and_gives_up_one_whose_worker_died()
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
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));

        // Asked for, handed over, played by a worker.
        $run = $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->assertSame('queued', $run->status);
        $this->assertSame(1, DB::table('jobs')->count());

        $this->artisan('queue:work', ['connection' => 'stored', '--once' => true])->assertExitCode(0);

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertCount(1, $fake->specs);
        Event::assertDispatchedTimes(RunEnded::class, 1);

        // A worker reserved the second job, took the row and was killed in the middle of the play.
        $second = $this->plexus()->queue('decide', ['text' => 'Hi again']);
        DB::table('jobs')->update(['attempts' => 1, 'reserved_at' => now()->getTimestamp()]);
        $this->assertTrue($second->fresh()->take());
        $this->travel(91)->seconds();

        $this->artisan('queue:work', ['connection' => 'stored', '--once' => true])->assertExitCode(0);

        $this->assertCount(1, $fake->specs, 'Nothing was played again.');
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $closed = $second->fresh();
        $this->assertSame(['failed', 'limit', 'The run was abandoned.'], [$closed->status, $closed->failure, $closed->error]);
        Event::assertDispatchedTimes(RunEnded::class, 2);
    }

    public function test_an_asking_whose_key_another_asking_stores_first_is_answered_with_that_row_and_no_violation_comes_out()
    {
        Queue::fake();
        $other = null;
        DB::listen(function (QueryExecuted $query) use (&$other) {
            if ($other !== null || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'plexus_runs') || ! str_contains($query->sql, 'request_key')) {
                return;
            }
            $other = $this->queued(['request_key' => 'order-7']);
        });

        try {
            $run = $this->plexus()->queue('decide', ['text' => 'Hi'], key: 'order-7');
        } catch (UniqueConstraintViolationException) {
            $this->fail('The second asking of a key stored a second row instead of answering the first.');
        }

        $this->assertTrue($run->is($other), 'The second asking is answered with the row that holds the key.');
        $this->assertSame(1, Run::count());
    }

    public function test_a_refusal_whose_key_is_held_is_answered_with_the_holder_and_no_violation_comes_out()
    {
        $held = $this->queued(['request_key' => 'k1']);

        try {
            $run = $this->app->make(QueuedRuns::class)->refuse($this->flow, $this->version, ['text' => 'Hi'], 'schedule', null, null, 'k1', new Refusal('overlap', ''));
        } catch (UniqueConstraintViolationException) {
            $this->fail('A refusal of a held key stored a second row instead of answering the holder.');
        }

        $this->assertTrue($run->is($held), 'The refusal is answered with the row that holds the key.');
        $this->assertSame('queued', $run->status);
        $this->assertSame(1, Run::count());
    }

    public function test_a_run_queue_returns_is_the_row_as_the_database_holds_it()
    {
        Queue::fake();

        $run = $this->plexus()->queue('decide', ['text' => 'Hi'], key: 'order-7');

        $this->assertTrue($run->wasRecentlyCreated);
        $this->assertSame(Run::find($run->getKey())->getAttributes(), $run->getAttributes(), 'The run returned was read afresh.');
    }

    public function test_on_a_driver_that_plays_at_once_the_run_returned_is_read_afresh_and_says_it_is_done()
    {
        config(['queue.default' => 'sync']);
        $this->fake($this->answer('Hello.'));

        $run = $this->plexus()->queue('decide', ['text' => 'Hi']);

        $this->assertSame('done', $run->status, 'The run returned still says what it said when it was stored.');
        $this->assertSame('done', Run::find($run->getKey())->status);
    }

    public function test_the_asking_that_answers_an_expired_holder_leaves_it_closed_in_the_database_and_raises_the_event_once()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $held = $this->queued(['request_key' => 'order-7', 'queued_at' => now()->subMinutes(16), 'started_at' => now()->subMinutes(16)]);

        $answered = $this->plexus()->queue('decide', ['text' => 'Hi'], key: 'order-7');

        $this->assertTrue($answered->is($held));
        $stored = Run::sole();
        $this->assertSame(['failed', 'expired'], [$stored->status, $stored->failure], 'The holder that waited too long was not closed.');
        $this->assertNotNull($stored->finished_at);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Queue::assertNothingPushed();
    }

    public function test_a_run_played_and_failed_by_the_provider_is_counted_by_the_breaker_and_the_flow_rests()
    {
        $this->flow->update(['settings' => ['breaker' => ['failures' => 1, 'window_minutes' => 10, 'rest_minutes' => 10]]]);
        $flow = $this->flow->fresh();
        $this->fake(new AgentResult('', null, [], 'error', new Usage('anthropic', 'm1', 1, 1)));
        $run = $this->queued();
        $this->assertFalse($this->app->make(Breaker::class)->resting($flow));

        $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);

        $this->assertSame(['failed', 'provider'], [$run->fresh()->status, $run->fresh()->failure]);
        $this->assertTrue($this->app->make(Breaker::class)->resting($flow), 'The failure of the provider was not reported to the breaker.');
    }

    public function test_abandon_closes_a_row_that_still_waits_and_raises_the_event_once_and_leaves_an_ended_one_alone()
    {
        Event::fake([RunEnded::class]);
        $waiting = $this->queued();
        $done = $this->queued(['status' => 'done', 'finished_at' => now()]);
        $runs = $this->app->make(QueuedRuns::class);

        $runs->abandon($waiting->getKey());
        $runs->abandon($done->getKey());
        $runs->abandon($waiting->getKey());

        $closed = $waiting->fresh();
        $this->assertSame(['failed', 'limit', Run::ABANDONED], [$closed->status, $closed->failure, $closed->error], 'A row that still waited was not closed.');
        $this->assertNotNull($closed->finished_at);
        $this->assertSame('done', $done->fresh()->status);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($waiting));
    }

    public function test_held_of_a_key_no_run_holds_or_of_another_flows_is_null()
    {
        $runs = $this->app->make(QueuedRuns::class);
        $this->assertNull($runs->held($this->flow, 'order-7'));

        $other = $this->otherFlowsRun('order-7');

        $this->assertNull($runs->held($this->flow, 'order-7'));
        $this->assertNotNull($runs->held($other, 'order-7'));
    }

    // Fails without: QueuedRuns::ask() checking the input against the list of the version it takes, before it writes
    public function test_queue_throws_for_an_input_that_does_not_fit_and_stores_and_queues_nothing()
    {
        Queue::fake();
        $this->withInput($this->flowThat('orders'), self::ORDER);

        try {
            $this->plexus()->queue('orders', []);
            $this->fail('An input that does not fit should be thrown.');
        } catch (InputDoesNotFit $error) {
            $this->assertSame(['order' => ['order is required']], $error->problems());
        }
        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
    }

    // Fails without: ask() answering the key's holder before it reads a version and checks the input
    public function test_a_key_that_is_held_answers_its_run_for_an_input_that_does_not_fit()
    {
        Queue::fake();
        $flow = $this->flowThat('orders');
        $holder = $this->plexus()->queue('orders', ['order' => 1], key: 'order-1');
        $this->withInput($flow, self::ORDER);

        $again = $this->plexus()->queue('orders', [], key: 'order-1');

        $this->assertTrue($again->is($holder));
        $this->assertSame(['order' => 1], $again->input);
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: the check asked where a run is asked for, and never by the job that plays its row
    public function test_a_queued_row_whose_input_does_not_fit_is_played_by_its_job()
    {
        $flow = $this->flowThat('orders');
        $version = $this->withInput($flow, self::ORDER);
        $row = Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $version->getKey(), 'triggered_by' => 'manual',
            'status' => 'queued', 'input' => ['more' => 'x'], 'queued_at' => now(), 'started_at' => now(),
        ]);

        (new RunQueued($row->getKey(), 270, time()))->handle($this->app->make(QueuedRuns::class));

        $this->assertSame(['done', ['more' => 'x']], [$row->fresh()->status, $row->fresh()->input]);
    }

    // Fails without: InputFields reading the list of a manual, chat, webhook or schedule trigger alone
    public function test_a_record_trigger_given_a_list_by_hand_is_started_by_a_firing_whatever_its_input()
    {
        Queue::fake();
        $flow = $this->listening(mode: null);
        $this->storeTriggerConfig($flow->activeVersion, ['record' => 'orders', 'on' => ['created', 'updated'], 'input' => self::ORDER]);
        // The mode is given to the trigger's whole config, so it is given to the config as stored.
        $this->giveMode($flow->fresh()->activeVersion, 'on');

        Order::create(['status' => 'open', 'total' => 1]);

        $run = Run::query()->where('flow_id', $flow->getKey())->sole();
        $this->assertSame(['record', 'queued'], [$run->triggered_by, $run->status]);
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: RunEnded::$failedSteps
    public function test_the_event_of_an_ended_run_says_how_many_steps_failed()
    {
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('boom', fn () => throw new \RuntimeException('no')));
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'first', 'type' => 'boom', 'config' => ['on_failure' => 'error']],
            ['id' => 'second', 'type' => 'boom', 'config' => ['on_failure' => 'error']],
            ['id' => 'end', 'type' => 'output'],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'first'],
            ['from' => 'first', 'port' => 'error', 'to' => 'second'],
            ['from' => 'second', 'port' => 'error', 'to' => 'end'],
        ]], $registry);
        $version = Version::draft(Flow::create(['slug' => 'booms', 'name' => 'Booms']), $graph);
        $version->flow->update(['active_version_id' => $version->getKey()]);
        Queue::fake();
        Event::fake([RunEnded::class]);

        $this->plexus()->queue('booms', []);
        $this->app->call([Queue::pushed(RunQueued::class)->sole(), 'handle']);

        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->failedSteps === 2 && $event->run->status === 'done');
    }
}
