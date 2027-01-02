<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\AgentCall;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Offers\Answer;
use NeuroMomentum\Plexus\Offers\Calls;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\WaitKind;
use NeuroMomentum\Plexus\Tests\Support\DraftsCallers;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Pending;
use NeuroMomentum\Plexus\Versions\Pins;

/**
 * The count of a limit read where no transaction is open, as a chat's is read: from the write connection. Without
 * RefreshDatabase, whose transaction makes every read use the write PDO; the schema is migrated afresh here.
 */
class AdmissionOutsideATransactionTest extends TestCase
{
    use DraftsCallers;
    use ListeningFlow;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('A second database in memory stands for a replica on SQLite only.');
        }

        $this->artisan('migrate:fresh');
    }

    // Fails without: useWritePdo() on the count of rate().
    public function test_the_count_under_the_lock_reads_the_write_connection(): void
    {
        $this->decide(['limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]], 'refused' => ['rate' => 'Slow down.']]);
        Run::create([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'api',
            'caller' => 'ann', 'status' => 'done', 'input' => [], 'started_at' => now(),
        ]);
        $this->assertSame(0, DB::connection()->transactionLevel());
        DB::connection()->setReadPdo(new \PDO('sqlite::memory:'));

        try {
            $refusal = $this->app->make(Fences::class)->admit($this->flow, $this->version, null, 'ann', null, fn () => throw new \LogicException('stored'));
        } catch (QueryException) {
            $this->fail('The count was read from the read connection.');
        }

        $this->assertSame('rate', $refusal->reason);
    }

    // Fails without: useWritePdo() on the look for an outside agent's run and on each read of the wait for its end
    public function test_an_outside_agents_run_is_read_from_the_write_connection(): void
    {
        $this->decide([]);
        [$token] = $this->app->make(Tokens::class)->make('desk-agent', null);
        $run = Run::create([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'mcp',
            'status' => 'done', 'input' => [], 'output' => ['text' => 'Three stories.'], 'started_at' => now(),
        ]);
        $calls = $this->app->make(Calls::class);
        $calls->record($token, $run);
        Exceptions::fake();
        DB::connection()->setReadPdo(new \PDO('sqlite::memory:'));

        $said = Answer::after($calls->startedBy($token, $run->getKey()), $token);

        $this->assertSame('Three stories.', (string) $said->content());
        // A read that fails during the wait is reported, and the run told as it was.
        Exceptions::assertNothingReported();
    }

    // Fails without: prune's own delete of the calls, on SQLite, whose keys are off only outside a transaction
    public function test_a_pruned_runs_call_goes_where_the_foreign_keys_are_off(): void
    {
        $this->decide([]);
        config(['plexus.retention_days' => 30]);
        [$token] = $this->app->make(Tokens::class)->make('desk-agent', null);
        $run = Run::create([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'mcp',
            'status' => 'done', 'input' => [], 'started_at' => now()->subDays(40),
        ]);
        $this->app->make(Calls::class)->record($token, $run);
        $step = $run->steps()->create(['sequence' => 1, 'node_id' => 'reply', 'type' => 'agent', 'started_at' => now()]);
        ToolCall::create(['run_id' => $run->getKey(), 'step_id' => $step->getKey(), 'tool' => 'look_up', 'position' => 1]);

        Schema::withoutForeignKeyConstraints(fn () => $this->artisan('plexus:prune')->assertExitCode(0)->run());

        $this->assertSame([0, 0, 0], [Run::count(), AgentCall::count(), ToolCall::count()]);
    }

    // Fails without: a second attempt at the delete of a token, tried only where no transaction is open around it
    public function test_a_token_is_deleted_after_a_deadlock(): void
    {
        $tokens = $this->app->make(Tokens::class);
        [$token] = $tokens->make('desk-agent', null);
        $fallen = false;
        DB::listen(function (QueryExecuted $query) use (&$fallen) {
            if (! $fallen && str_starts_with($query->sql, 'delete from "plexus_agent_tokens"')) {
                $fallen = true;

                throw new \PDOException('Deadlock found when trying to get lock');
            }
        });

        $this->assertTrue($tokens->delete($token->getKey()));
        $this->assertTrue($fallen);
    }

    // Fails without: useWritePdo() on the breaker's question about a run's handled steps
    public function test_the_breaker_asks_the_write_connection_for_a_handled_step(): void
    {
        $this->decide(['breaker' => ['failures' => 1, 'window_minutes' => 5, 'rest_minutes' => 10]]);
        $run = Run::create([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'api',
            'status' => 'done', 'input' => [], 'started_at' => now(),
        ]);
        Step::create(['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'port' => 'error', 'failure' => 'provider', 'started_at' => now(), 'finished_at' => now()]);
        DB::connection()->setReadPdo(new \PDO('sqlite::memory:'));
        $breaker = $this->app->make(Breaker::class);

        $breaker->report($this->flow, $run);

        $this->assertTrue($breaker->resting($this->flow));
    }

    // Fails without: useWritePdo() on the read of which run a wait is for
    public function test_a_wait_for_a_going_run_stays_open_beside_a_replica_that_does_not_hold_it(): void
    {
        $this->decide([]);
        $columns = ['flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'api', 'status' => 'waiting', 'input' => [], 'started_at' => now()];
        $caller = Run::create($columns);
        $wait = Wait::create([
            'run_id' => $caller->getKey(), 'flow_id' => $this->flow->getKey(), 'node_id' => 'decide', 'step' => 1,
            'kind' => WaitKind::RUN, 'round' => 1, 'shown' => (string) Run::create($columns)->getKey(), 'due_at' => now(),
        ]);
        $replica = new \PDO('sqlite::memory:');
        $replica->exec('create table plexus_waits (id integer, kind text, shown text)');
        DB::connection()->setReadPdo($replica);

        $this->app->make(WaitingRuns::class)->closeIfOver($wait);

        $this->assertNull(Wait::query()->useWritePdo()->sole()->answer);
    }

    // Fails without: useWritePdo() on the question for the run that holds the key, asked after a refusal
    public function test_the_run_that_holds_the_key_is_asked_of_the_write_connection_after_a_refusal(): void
    {
        $this->decide([]);
        $flow = $this->flow->load('activeVersion');
        $holder = Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'event', 'status' => 'queued',
            'input' => [], 'queued_at' => now(), 'started_at' => now(), 'request_key' => 'order-7',
        ]);
        $replica = new \PDO('sqlite::memory:');
        $replica->exec('create table plexus_runs (id integer, flow_id integer, request_key text)');
        DB::connection()->setReadPdo($replica);

        $answered = $this->app->make(QueuedRuns::class)->ask($flow, [], 'event', key: 'order-7', refusedKey: fn () => 'refused-7', origin: new Origin(40, 5, 12));

        $this->assertSame($holder->getKey(), $answered->getKey());
        $this->assertSame(1, Run::query()->useWritePdo()->count());
    }

    // Fails without: useWritePdo() on the flow and its versions, whose state decides what a waiting firing becomes
    public function test_a_tick_asks_the_write_connection_which_version_is_active(): void
    {
        Queue::fake();
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        $this->travel(31)->seconds();
        $replica = new \PDO('sqlite::memory:');
        $replica->exec('create table plexus_flows (id integer)');
        $replica->exec('create table plexus_runs (id integer, flow_id integer, request_key text)');
        $replica->exec('create table plexus_firings (id integer, flow_id integer, version_id integer, pending_key text, state text, due_at text)');
        $firing = Firing::sole();
        $replica->prepare('insert into plexus_firings values (?, ?, ?, ?, ?, ?)')->execute(array_values($firing->only(['id', 'flow_id', 'version_id', 'pending_key', 'state']) + ['due_at' => $firing->getRawOriginal('due_at')]));
        DB::connection()->setReadPdo($replica);

        $this->assertSame(['started' => 1], array_filter((new Pending)->sweep()));
        $this->assertSame([$flow->getKey()], Run::query()->useWritePdo()->pluck('flow_id')->all());
    }

    // Fails without: useWritePdo() in both readers of Pins
    public function test_the_version_a_flow_calls_is_read_from_the_write_connection(): void
    {
        $this->decide([]);
        $registry = $this->app->make(Registry::class);
        $caller = Version::draft(Flow::create(['slug' => 'caller', 'name' => 'Caller']), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'call', 'type' => 'subflow', 'config' => ['flow' => $this->flow->slug]],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'call']]], $registry));
        $pins = $this->app->make(Pins::class);
        $pins->forget();
        $replica = new \PDO('sqlite::memory:');
        $replica->exec('create table plexus_flows (id integer, slug text, active_version_id integer)');
        $replica->exec('create table plexus_versions (id integer, flow_id integer, hash text)');
        DB::connection()->setReadPdo($replica);

        $this->assertSame(['flow:decide' => $this->version->hash], $pins->now(['decide']));
        $this->assertTrue($this->version->is($pins->called($caller, 'decide')));
    }

    // Fails without: useWritePdo() on the flows of the callers, and on the flow a version is deleted from
    public function test_a_version_is_kept_for_a_caller_the_read_connection_does_not_have(): void
    {
        $note = $this->flow('customer-note');
        $called = $this->active($note);
        $caller = $this->active($this->flow('thanks'), ['customer-note']);
        $this->active($note, step: 'later');
        $replica = new \PDO('sqlite::memory:');
        $replica->exec('create table plexus_flows (id integer, slug text, active_version_id integer)');
        DB::connection()->setReadPdo($replica);

        $this->assertTrue($caller->is($this->app->make(Pins::class)->callers($note)->sole()));
        $this->expectExceptionMessage('Version 1 is called by a version of another flow and cannot be deleted.');
        $called->delete();
    }
}
