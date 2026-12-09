<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\RecordedLock;
use NeuroMomentum\Plexus\Tests\TestCase;

class AdmissionTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;

    private RecordedLock $lock;

    private const LIMIT = ['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        $this->lock = new RecordedLock;
        $this->app->instance(Lock::class, $this->lock);
    }

    private function limited(array $more = []): void
    {
        $this->decide($more + ['limits' => [self::LIMIT], 'refused' => ['rate' => 'Slow down.']]);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** Notes the statements that count runs, store a run or store a step, in the lock's events. */
    private function listen(): void
    {
        DB::listen(function ($query) {
            $sql = strtolower($query->sql);
            if (str_starts_with($sql, 'select count(*)') && str_contains($sql, 'plexus_runs')) {
                $this->lock->events[] = 'count runs';
            } elseif (str_starts_with($sql, 'insert into') && str_contains($sql, 'plexus_runs')) {
                $this->lock->events[] = 'insert run';
            } elseif (str_starts_with($sql, 'insert into') && str_contains($sql, 'plexus_steps')) {
                $this->lock->events[] = 'insert step';
            }
        });
    }

    private function storeADoneRun(string $caller): void
    {
        Run::create([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'api',
            'caller' => $caller, 'status' => 'done', 'input' => [], 'started_at' => now(),
        ]);
    }

    // Fails without: the hold in admit() (the meanwhile never runs, and the run passes).
    public function test_a_run_stored_by_another_asking_while_this_one_waited_is_counted(): void
    {
        $this->limited();
        $fake = $this->fake($this->answer('Hello.'));
        $this->lock->meanwhile = fn () => $this->storeADoneRun('ann');

        $run = $this->plexus()->run('decide', ['text' => 'Hi'], null, null, 'ann');

        $this->assertSame('refused', $run->status);
        $this->assertSame('rate', $run->failure);
        $this->assertSame(['text' => 'Slow down.'], $run->output);
        $this->assertFalse($run->exists);
        $this->assertSame(1, Run::count());
        $this->assertSame([], $fake->specs);

        // A queued asking is refused by a run stored while it waited, as a chat is.
        Run::query()->delete();
        $this->lock->meanwhile = fn () => $this->storeADoneRun('ann');
        Queue::fake();
        $queued = $this->plexus()->queue('decide', ['text' => 'Hi'], 'ann');

        $this->assertSame('refused', $queued->status);
        $this->assertSame('rate', $queued->failure);
        $this->assertFalse($queued->exists);
        $this->assertSame(1, Run::count());
        Queue::assertNothingPushed();
    }

    // Fails without: the split (with the whole run() inside admit(), "let go" comes after "model").
    public function test_the_flows_lock_is_let_go_after_the_row_and_before_the_model_is_called(): void
    {
        $this->limited();
        $this->listen();
        $this->fake(function () {
            $this->lock->events[] = 'model';

            return $this->answer('Hello.');
        });

        $thread = $this->plexus()->thread('decide', 'v1');
        $run = $this->plexus()->run('decide', ['text' => 'Hi'], $thread, null, 'ann');

        $this->assertSame('done', $run->status);
        $id = $this->flow->getKey();
        $events = $this->lock->events;
        $this->assertContains('model', $events);
        // The steps before the model's node are stored one by one (the start's first): none comes before the release.
        $before = array_slice($events, 0, array_search('model', $events, true) + 1);
        $this->assertSame(["take flow.{$id}", 'count runs', 'insert run', "let go flow.{$id}", 'insert step'], array_slice($before, 0, 5));
        $this->assertSame('model', end($before));
        $this->assertSame([], array_diff(array_slice($before, 4, -1), ['insert step']));
    }

    // Fails without: the condition on limits (a lock taken always).
    public function test_a_flow_without_a_limit_asks_for_no_lock(): void
    {
        $this->decide(['budget' => ['day' => 100.0, 'month' => 1000.0, 'currency' => 'USD', 'usd_rate' => 1.0]]);
        $this->fake($this->answer('One.'));
        Queue::fake();

        $chat = $this->plexus()->run('decide', ['text' => 'Hi'], $this->plexus()->thread('decide', 'v1'), null, 'ann');
        $queued = $this->plexus()->queue('decide', ['text' => 'Hi'], 'ann');

        $this->assertSame('done', $chat->status);
        $this->assertSame('queued', $queued->status);
        $this->assertSame([], $this->lock->events);
    }

    // Fails without: the hold in admit().
    public function test_a_queued_run_is_stored_under_the_flows_lock_and_handed_over_after_it(): void
    {
        $this->limited();
        $this->listen();
        Queue::fake();

        $run = $this->plexus()->queue('decide', ['text' => 'Hi'], 'ann');

        $this->assertSame('queued', $run->status);
        $id = $this->flow->getKey();
        $this->assertSame(["take flow.{$id}", 'count runs', 'insert run', "let go flow.{$id}"], $this->lock->events);
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: $this->check() inside the closure admit() holds (asked before the lock, "check" comes before "take").
    public function test_a_hosts_own_check_is_asked_under_the_lock(): void
    {
        $this->limited();
        $lock = $this->lock;
        $this->app->bind(Fences::class, fn () => new class($lock) extends Fences
        {
            public function __construct(private RecordedLock $lock) {}

            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                $this->lock->events[] = 'check';

                return new Refusal('rate', 'Slow down.');
            }
        });
        $fake = $this->fake($this->answer('Hello.'));

        $run = $this->plexus()->run('decide', ['text' => 'Hi'], null, null, 'ann');

        $id = $this->flow->getKey();
        $this->assertSame(["take flow.{$id}", 'check', "let go flow.{$id}"], $this->lock->events);
        $this->assertSame('refused', $run->status);
        $this->assertSame('rate', $run->failure);
        $this->assertSame(['text' => 'Slow down.'], $run->output);
        $this->assertFalse($run->exists);
        $this->assertSame([], $fake->specs);
    }

    /**
     * What the site reads of the returned run: its status, failure, output and cost. The split of run() into the row
     * and the play changes nothing of the run that is returned (ruled after the site's word). A pin.
     */
    public function test_run_returns_the_ended_run_as_before_the_split(): void
    {
        $this->limited(['time_limit' => 30]);
        $this->fake($this->answer('Hello.'));
        $thread = $this->plexus()->thread('decide', 'v1');

        $run = $this->plexus()->run('decide', ['text' => 'Hi'], $thread, null, 'ann', 'chat');

        $this->assertTrue($run->exists);
        $this->assertSame('done', $run->status);
        $this->assertNull($run->failure);
        $this->assertSame('Hello.', $run->output['text']);
        $this->assertSameStored($run->fresh()->output, $run->output);
        $this->assertEquals($run->fresh()->cost_usd, $run->cost_usd);
        $this->assertGreaterThan(0, (float) $run->cost_usd);
        $this->assertSame('chat', $run->triggered_by);
        $this->assertSame('ann', $run->caller);
        $this->assertSame('chat', $run->tag);
        $this->assertNotNull($run->finished_at);
        $this->assertSame('done', $run->fresh()->status);
    }

    /** A flow with no limits gains no statement: the count of its statements is the run's own, with no lock. A pin. */
    public function test_a_flow_without_limits_stores_its_run_with_no_statement_more(): void
    {
        $this->decide();
        $this->fake($this->answer('Hello.'));
        $thread = $this->plexus()->thread('decide', 'v1');
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower($query->sql);
        });

        $this->plexus()->run('decide', ['text' => 'Hi'], $thread, null, 'ann');

        $this->assertSame([], array_values(array_filter($statements, fn ($sql) => str_contains($sql, 'get_lock') || str_contains($sql, 'release_lock') || str_contains($sql, 'advisory'))));
        $this->assertSame([], $this->lock->events);
        $this->assertCount(0, array_filter($statements, fn ($sql) => str_starts_with($sql, 'select count(*)') && str_contains($sql, 'plexus_runs')));
        $this->assertCount(1, array_filter($statements, fn ($sql) => str_starts_with($sql, 'insert into') && str_contains($sql, 'plexus_runs')));
    }

    // Fails without: the deadline reckoned before admit() on the limited path (reckoned after the lock's wait, it is
    // later than the limit from the moment the chat was asked), or handed to proceed() (null).
    public function test_the_locks_wait_counts_against_the_time_limit_of_a_flow_with_limits(): void
    {
        $this->limited(['time_limit' => 30]);
        $seen = [];
        $interpreter = new class($this->app->make(Registry::class), $seen) extends Interpreter
        {
            public function __construct($registry, public array &$seen)
            {
                parent::__construct($registry);
            }

            public function proceed(Run $run, Version $version, array $input, ?Thread $thread = null, ?float $deadline = null, bool $budgeted = false): Run
            {
                $this->seen[] = $deadline;

                return $run;
            }
        };
        $plexus = new Plexus($this->app->make(Registry::class), $this->app->make(Portable::class), $interpreter);
        $thread = $plexus->thread('decide', 'v1');
        $this->lock->meanwhile = fn () => usleep(600_000);

        $before = microtime(true);
        $plexus->run('decide', ['text' => 'Hi'], $thread, null, 'ann');

        $this->assertCount(1, $seen);
        $this->assertGreaterThanOrEqual($before + 30, $seen[0]);
        $this->assertLessThan($before + 30.4, $seen[0]);
    }

    // Fails without: $budgeted handed to proceed() (a call that cannot be priced is played, and the run is done).
    public function test_a_flow_with_limits_and_a_budget_fails_a_run_whose_model_cannot_be_priced(): void
    {
        $this->limited(['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]);
        $this->fake(new AgentResult('ok', ['kind' => 'answer', 'lang' => 'en', 'text' => 'Hi.'], [], 'stop', new Usage('anthropic', 'mystery-1', 10, 5, 0, 0, null)));

        $run = $this->plexus()->run('decide', ['text' => 'Hi'], null, null, 'ann');

        $this->assertSame('failed', $run->status);
        $this->assertSame('node', $run->failure);
        $this->assertStringContainsString('A model call could not be priced: mystery-1.', $run->error);
    }

    // Fails without: Plexus::run() asking Fences::locks() (it reads the limits itself: the whole run, model call
    // included, is then played inside admit(), under the lock).
    public function test_run_follows_fences_in_which_flow_takes_the_lock(): void
    {
        $this->decide();
        $this->listen();
        $this->fake(function () {
            $this->lock->events[] = 'model';

            return $this->answer('Hello.');
        });
        $this->app->bind(Fences::class, fn () => new class($this->app->make(Registry::class), $this->app->make(Breaker::class)) extends Fences
        {
            public function locks(Flow $flow): bool
            {
                return true;
            }
        });

        $thread = $this->plexus()->thread('decide', 'v1');
        $run = $this->plexus()->run('decide', ['text' => 'Hi'], $thread, null, 'ann');

        $this->assertSame('done', $run->status);
        $id = $this->flow->getKey();
        $events = $this->lock->events;
        $this->assertSame(["take flow.{$id}", 'insert run', "let go flow.{$id}"], array_slice($events, 0, 3));
        $this->assertLessThan(array_search('model', $events, true), array_search("let go flow.{$id}", $events, true));
    }
}
