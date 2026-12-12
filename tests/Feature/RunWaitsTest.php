<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\WaitFor;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A run that reaches a node whose outcome says wait stops there: the open step, the wait with its snapshot, the status. */
class RunWaitsTest extends TestCase
{
    use RefreshDatabase;
    use WaitingFlow;

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    // Fails without: the stop at an outcome that carries a wait (the run goes on to publish and ends done)
    public function test_a_run_that_reaches_a_wait_stops_there_and_is_returned_waiting()
    {
        $this->freezeSecond();
        Event::fake([RunWaiting::class, RunEnded::class]);
        $this->waits();

        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);

        $this->assertSame('waiting', $run->status);
        $stored = $run->fresh();
        $this->assertSame('waiting', $stored->status);
        $this->assertNull($stored->finished_at);
        $this->assertNull($stored->cost_usd);
        $steps = $run->steps()->get();
        $this->assertSame(['start', 'draft', 'pause'], $steps->pluck('node_id')->all());
        $this->assertNotNull($steps[1]->finished_at);
        $this->assertSame([null, null], [$steps[2]->port, $steps[2]->finished_at]);

        $wait = Wait::sole();
        $this->assertSame(
            [$run->getKey(), $this->flow->getKey(), 'pause', 3, 'person', 1, 'Publish this?', null],
            [$wait->run_id, $wait->flow_id, $wait->node_id, $wait->step, $wait->kind, $wait->round, $wait->shown, $wait->answer],
        );
        $this->assertTrue($wait->due_at->equalTo(now()->addMinutes(60)));
        $this->assertEqualsCanonicalizing(['data', 'route', 'sequence', 'costs', 'played_ms', 'step_ms'], array_keys($wait->context));
        $this->assertSame(3, $wait->context['sequence']);
        $this->assertSame([['node' => 'start', 'port' => 'out'], ['node' => 'draft', 'port' => 'out']], $wait->context['route']);
        $this->assertSame(1, $wait->context['data']['waits']['pause']);

        Event::assertDispatchedTimes(RunWaiting::class, 1);
        Event::assertDispatched(RunWaiting::class, fn (RunWaiting $event) => $event->run->is($run) && $event->run->status === 'waiting' && $event->wait->is($wait));
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the run's duration_ms and cost_usd written with the waiting status
    public function test_a_waiting_run_holds_the_time_played_and_the_cost_so_far()
    {
        $this->freezeSecond();
        $this->waits();
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->app->make(Registry::class)->node(new ClosureNode('draft', fn () => new Outcome('out', ['text' => 'Draft.'], new Usage('anthropic', 'm1', 1000, 100))));

        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0])->fresh();

        $wait = $this->waitOf($run);
        $this->assertSame('waiting', $run->status);
        $this->assertSame([0.0011], $wait->context['costs']);
        $this->assertEqualsWithDelta(0.0011, (float) $run->cost_usd, 1e-9);
        $this->assertSame($wait->context['played_ms'], $run->duration_ms);
    }

    // Fails without: play() answering false at a wait (QueuedRuns would raise RunEnded for a run that has not ended)
    public function test_a_queued_run_that_reaches_a_wait_ends_its_play_without_the_event()
    {
        Event::fake([RunEnded::class]);
        $this->waits();
        $run = $this->queued(['input' => ['text' => 'Hi', 'n' => 1.0]]);

        $this->app->call([new RunQueued($run->getKey(), 270, time()), 'handle']);

        $this->assertSame('waiting', $run->fresh()->status);
        $this->assertSame(1, Wait::query()->where('run_id', $run->getKey())->count());
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the step, the wait and the status written in one transaction, and the event raised by afterCommit()
    public function test_the_wait_and_the_status_are_stored_together_and_the_event_comes_after_the_commit()
    {
        Event::fake([RunWaiting::class]);
        $this->waits();
        $connection = DB::connection(config('plexus.connection'));

        $connection->beginTransaction();
        $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        Event::assertNotDispatched(RunWaiting::class);
        $connection->commit();
        Event::assertDispatchedTimes(RunWaiting::class, 1);

        // A stored row's play, whose failed ending is written only over a row still running: one the rollback put back.
        Wait::creating(fn () => throw new \RuntimeException('no'));
        $run = $this->queued(['input' => ['text' => 'Hi', 'n' => 1.0]]);
        $run->take();

        $this->assertTrue($this->app->make(Interpreter::class)->play($run));

        $this->assertSame(['failed', 'node'], [$run->status, $run->failure]);
        $stored = $run->fresh();
        $this->assertSame(['failed', 'node', 'RuntimeException: no'], [$stored->status, $stored->failure, $stored->error]);
        $this->assertSame(0, Wait::query()->where('run_id', $run->getKey())->count());
        $pause = $run->steps()->where('node_id', 'pause')->sole();
        $this->assertSame('node', $pause->failure);
        $this->assertNotNull($pause->finished_at);
        Event::assertDispatchedTimes(RunWaiting::class, 1);
    }

    // Fails without: the rollback when the row is found closed (a wait would be kept for a run that has ended), and the
    // waiting step closed outside it (the step would stay open, with nothing of what it was given or spent)
    public function test_a_play_that_finds_its_row_closed_at_the_wait_stores_no_wait_and_answers_false()
    {
        Event::fake([RunWaiting::class]);
        $this->waits();
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('draft', function () {
            Run::query()->where('status', 'running')->update(['status' => 'failed', 'failure' => 'limit', 'error' => Run::ABANDONED]);

            return new Outcome('out', ['text' => 'Draft.']);
        }));
        // A pause that reads what it shows and spends a model call before it waits.
        $registry->node(new class extends WaitingNode
        {
            public function run(array $config, RunContext $context): Outcome
            {
                $context->given(['shown' => 'Publish this?']);

                return new Outcome('yes', [], new Usage('anthropic', 'm1', 10, 2), WaitFor::person('Publish this?', now()->addHour()));
            }
        });
        $run = $this->queued(['input' => ['text' => 'Hi', 'n' => 1.0]]);
        $run->take();

        $this->assertFalse($this->app->make(Interpreter::class)->play($run));

        $this->assertSame(['failed', 'limit', Run::ABANDONED], [$run->status, $run->failure, $run->error]);
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame(0, Wait::query()->count());
        Event::assertNotDispatched(RunWaiting::class);
        // The waiting step is closed all the same, with what its node was given and spent, and no port.
        $pause = $run->steps()->where('node_id', 'pause')->sole();
        $this->assertSame(['shown' => 'Publish this?'], $pause->input);
        $this->assertNull($pause->port);
        $this->assertNotNull($pause->finished_at);
        $this->assertIsInt($pause->duration_ms);
        $this->assertSame(['anthropic', 'm1', 10, 2], [$pause->provider, $pause->model, $pause->input_tokens, $pause->output_tokens]);
        $this->assertEqualsWithDelta(0.000012, (float) $pause->cost_usd, 1e-9);
    }

    // Fails without: a play rolling back only the transaction it opened.
    public function test_a_play_that_finds_its_row_closed_at_the_wait_and_cannot_close_the_step_rolls_back_only_its_own_transaction()
    {
        $this->waits();
        $this->app->make(Registry::class)->node(new ClosureNode('draft', function () {
            Run::query()->where('status', 'running')->update(['status' => 'failed', 'failure' => 'limit', 'error' => Run::ABANDONED]);

            return new Outcome('out', ['text' => 'Draft.']);
        }));
        $thrown = false;
        Step::updating(function (Step $step) use (&$thrown) {
            if (! $thrown && $step->node_id === 'pause') {
                $thrown = true;
                throw new \RuntimeException('The disk is full.');
            }
        });
        $run = $this->queued(['input' => ['text' => 'Hi', 'n' => 1.0]]);
        $run->take();
        $connection = DB::connection(config('plexus.connection'));
        $level = $connection->transactionLevel();

        $this->assertFalse($this->app->make(Interpreter::class)->play($run));

        $this->assertTrue($thrown);
        $this->assertSame($level, $connection->transactionLevel());
        $this->assertSame(['failed', Run::ABANDONED], [$run->fresh()->status, $run->fresh()->error]);
        $this->assertSame(0, Wait::query()->count());
    }

    // Fails without: the report of a listener that throws (run() would write its run failed over the wait it stored)
    public function test_a_listener_that_throws_leaves_the_run_waiting()
    {
        $this->waits();
        Event::listen(RunWaiting::class, fn () => throw new \RuntimeException('listener'));

        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);

        $this->assertSame(['waiting', 'waiting'], [$run->status, $run->fresh()->status]);
        $this->assertSame(1, Wait::query()->where('run_id', $run->getKey())->count());
    }

    // Fails without: the thread rule (a chat turn's run would wait, and its thread would never hear an answer)
    public function test_a_run_on_a_thread_fails_at_a_wait()
    {
        $this->waits();
        $thread = $this->plexus()->thread('waits');

        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0], $thread);

        $this->assertSame(['failed', 'node', Wait::ON_A_THREAD], [$run->status, $run->failure, $run->error]);
        $this->assertSame(0, Wait::query()->count());
        $this->assertSame(0, $thread->messages()->count());
        $this->assertSame('node', $run->steps()->where('node_id', 'pause')->sole()->failure);
    }

    // Fails without: Worker::works() at a wait (the answer would be played inside the request that gives it, or never)
    public function test_a_run_fails_at_a_wait_where_no_queue_can_take_it_on_later()
    {
        $this->waits();

        foreach (['sync', 'nowhere'] as $connection) {
            config(['plexus.queue.connection' => $connection]);

            $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);

            $this->assertSame(['failed', 'queue', Wait::NO_QUEUE], [$run->status, $run->failure, $run->error], $connection);
        }
        $this->assertSame(0, Wait::query()->count());
    }

    // Fails without: the wait asking whether a worker plays ResumeRun, the job that takes the run on, on the connection a host's queue route names.
    public function test_a_run_fails_at_a_wait_where_a_queue_route_would_take_it_on_at_once()
    {
        if (! method_exists(QueueManager::class, 'route')) {
            $this->markTestSkipped('Queue routes are Laravel 13\'s.');
        }
        $this->waits();
        config(['plexus.queue.connection' => null, 'queue.default' => 'database']);
        Queue::route(ResumeRun::class, connection: 'sync');

        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);

        $this->assertSame(['failed', 'queue', Wait::NO_QUEUE], [$run->status, $run->failure, $run->error]);
        $this->assertSame(0, Wait::query()->count());
    }

    // Fails without: an empty PLEXUS_QUEUE_CONNECTION read as the default connection, where a run failed at its wait with NO_QUEUE.
    public function test_an_empty_queue_connection_lets_a_run_wait_on_the_default_connection()
    {
        $this->waits();
        config(['plexus.queue.connection' => '', 'queue.default' => 'database']);

        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);

        $this->assertSame(['waiting', null], [$run->status, $run->failure]);
        $this->assertSame(1, Wait::query()->where('run_id', $run->getKey())->count());
    }

    // Fails without: the check that the node's type implements Waits (a run would stop where nothing can take it on)
    public function test_a_node_type_that_is_not_one_that_waits_cannot_wait()
    {
        $this->waits();
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('sneaky', fn () => new Outcome('out', [], null, WaitFor::person('Publish this?', now()->addHour()))));
        $version = Version::draft(Flow::create(['slug' => 'sneaky', 'name' => 'Sneaky']), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'mid', 'type' => 'sneaky'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'mid']]], $registry));

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'Hi']);

        $this->assertSame(['failed', 'node', 'A node of type sneaky cannot wait: it does not implement Waits.'], [$run->status, $run->failure, $run->error]);
        $this->assertSame(0, Wait::query()->count());
    }

    public static function zones(): array
    {
        return [
            'a zone behind UTC' => ['UTC', 'America/New_York'],
            'a zone ahead of UTC' => ['UTC', 'Asia/Tokyo'],
            'a zone behind the application\'s' => ['Europe/Vilnius', 'America/New_York'],
            'a zone ahead of the application\'s' => ['Europe/Vilnius', 'Asia/Tokyo'],
            'UTC' => ['Europe/Vilnius', 'UTC'],
        ];
    }

    // Fails without: the moment a node gives WaitFor::person() and WaitFor::time() put in the application's zone, the one a stored time is read in
    #[DataProvider('zones')]
    public function test_a_wait_until_a_time_of_another_zone_is_stored_due_at_that_moment(string $application, string $zone)
    {
        $before = date_default_timezone_get();
        config(['app.timezone' => $application]);
        date_default_timezone_set($application);
        try {
            $this->waits();
            $until = new \DateTimeImmutable('2027-01-15 09:00:00', new \DateTimeZone($zone));

            $due = [];
            foreach ([WaitFor::person('Publish this?', $until), WaitFor::time($until)] as $wait) {
                $this->app->make(Registry::class)->node(new class($wait) extends WaitingNode
                {
                    public function __construct(private readonly WaitFor $wait) {}

                    public function run(array $config, RunContext $context): Outcome
                    {
                        return new Outcome(wait: $this->wait);
                    }
                });
                $due[] = $this->waitOf($this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]))->due_at->getTimestamp();
            }
        } finally {
            date_default_timezone_set($before);
        }

        $this->assertSame([$until->getTimestamp(), $until->getTimestamp()], $due);
    }
}
