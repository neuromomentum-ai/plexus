<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use LogicException;
use NeuroMomentum\Plexus\Exceptions\LockNotTaken;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\TestCase;

class TwoSessionsTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;
    use TwoSessions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->twoSessionsOnly();
    }

    private function held(string $what): int
    {
        return (int) $this->otherSession()->selectOne('select GET_LOCK(?, 0) as held', [Lock::name($what)])->held;
    }

    // Fails without: the GET_LOCK statement of hold() (the other session then takes the name inside: 1).
    public function test_another_session_cannot_take_a_name_while_it_is_held_and_takes_it_after(): void
    {
        $inside = null;
        (new Lock)->hold('a', function () use (&$inside) {
            $inside = $this->held('a');
        });

        $this->assertSame(0, $inside);
        $this->assertSame(1, $this->held('a'));
        $this->otherSession()->select('select RELEASE_LOCK(?)', [Lock::name('a')]);
    }

    // Fails without: the report() of hold() (nothing is reported).
    public function test_a_name_another_session_holds_is_waited_for_its_seconds_then_reported_and_its_closure_run(): void
    {
        $this->assertSame(1, $this->held('a'));
        Exceptions::fake();

        $started = microtime(true);
        $answer = (new Lock(1))->hold('a', fn () => 'ran');

        $this->assertSame('ran', $answer);
        $this->assertGreaterThanOrEqual(1.0, microtime(true) - $started);
        Exceptions::assertReported(fn (LockNotTaken $e) => $e->what === 'a'
            && $e->getMessage() === "Plexus's lock a was not had within 1 second; what it guards went on without it.");
    }

    // Fails without: the release in the finally of hold() (the other session gets 0).
    public function test_a_lock_held_inside_a_transaction_is_let_go_before_the_transaction_ends(): void
    {
        $seen = null;
        DB::connection()->transaction(function () use (&$seen) {
            (new Lock)->hold('a', fn () => null);
            $seen = $this->held('a');
        });

        $this->assertSame(1, $seen);
    }

    // Fails without: the finally of hold() (the other session gets 0 after the throw). Added to the brief's three:
    // within one session MariaDB lets a name be taken again, so LockTest cannot see a release that did not happen.
    public function test_a_lock_is_let_go_when_its_closure_throws(): void
    {
        try {
            (new Lock)->hold('a', fn () => throw new LogicException('x'));
        } catch (LogicException) {
        }

        $this->assertSame(1, $this->held('a'));
    }

    private function aChat(): Run
    {
        $plexus = $this->app->make(Plexus::class);

        return $plexus->run('decide', ['text' => 'Hi'], $plexus->thread('decide', 'v1'), null, 'ann');
    }

    // Fails without: the hold in admit() (no wait, nothing reported).
    public function test_a_chat_on_a_flow_with_a_limit_waits_for_another_session_that_holds_its_flows_lock(): void
    {
        $this->decide(['limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 5, 'per_hours' => 1]]]);
        $this->fake($this->answer('Hello.'));
        $what = 'flow.'.$this->flow->getKey();
        $this->assertSame(1, $this->held($what));
        $this->app->instance(Lock::class, new Lock(1));
        Exceptions::fake();

        $started = microtime(true);
        $run = $this->aChat();

        $this->assertSame('done', $run->status);
        $this->assertGreaterThanOrEqual(1.0, microtime(true) - $started);
        Exceptions::assertReported(fn (LockNotTaken $e) => $e->what === $what);
    }

    // Fails without: the condition on limits in admit() (a lock taken always: the chat waits a second).
    public function test_a_flow_without_a_limit_takes_no_lock_while_another_session_holds_its_name(): void
    {
        $this->decide();
        $this->fake($this->answer('Hello.'));
        $this->assertSame(1, $this->held('flow.'.$this->flow->getKey()));
        $this->app->instance(Lock::class, new Lock(1));
        Exceptions::fake();

        $started = microtime(true);
        $run = $this->aChat();

        $this->assertSame('done', $run->status);
        $this->assertLessThan(1.0, microtime(true) - $started);
        Exceptions::assertNothingReported();
    }

    // Fails without: the split of run() (the release comes after the first step, or the lock is not taken before the count).
    public function test_the_statements_of_a_chat_on_a_flow_with_a_limit_come_in_this_order(): void
    {
        $this->decide(['limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 5, 'per_hours' => 1]]]);
        $this->fake($this->answer('Hello.'));
        $plexus = $this->app->make(Plexus::class);
        $thread = $plexus->thread('decide', 'v1');
        $seen = [];
        DB::listen(function ($query) use (&$seen) {
            $sql = strtolower($query->sql);
            $mark = match (true) {
                str_contains($sql, 'get_lock') => 'GET_LOCK',
                str_contains($sql, 'release_lock') => 'RELEASE_LOCK',
                str_starts_with($sql, 'select count(*)') && str_contains($sql, 'plexus_runs') => 'count',
                str_starts_with($sql, 'insert into') && str_contains($sql, 'plexus_runs') => 'insert run',
                str_starts_with($sql, 'insert into') && str_contains($sql, 'plexus_steps') => 'insert step',
                default => null,
            };
            if ($mark !== null) {
                $seen[] = [$mark, $query->bindings[0] ?? null];
            }
        });

        $plexus->run('decide', ['text' => 'Hi'], $thread, null, 'ann');

        $marks = array_column($seen, 0);
        $this->assertSame(['GET_LOCK', 'count', 'insert run', 'RELEASE_LOCK', 'insert step'], array_slice($marks, 0, 5));
        $this->assertSame(1, count(array_keys($marks, 'GET_LOCK', true)));
        $this->assertSame(1, count(array_keys($marks, 'RELEASE_LOCK', true)));
        $this->assertSame($seen[0][1], $seen[3][1]);
        $this->assertSame(Lock::name('flow.'.$this->flow->getKey()), $seen[0][1]);
    }

    // Fails without: underTheCeiling() around alone() (no wait, nothing reported).
    public function test_a_start_waits_for_another_session_that_holds_the_ceilings_lock(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'queue.connections.later' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default'],
            'queue.default' => 'later',
            'plexus.evaluations.monthly_limit_usd' => 10,
        ]);
        $this->app->make(Registry::class)->version('engine', '0.1.0');
        Queue::fake();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        $this->decide();
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 5] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));
        $this->assertSame(1, $this->held('evaluations'));
        $this->app->instance(Lock::class, new Lock(1));
        Exceptions::fake();

        $started = microtime(true);
        $response = $this->call('POST', "/plexus/api/versions/{$this->version->getKey()}/evaluations", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode((object) ['limit' => '2.00']));

        $response->assertCreated();
        $this->assertGreaterThanOrEqual(1.0, microtime(true) - $started);
        Exceptions::assertReported(fn (LockNotTaken $e) => $e->what === 'evaluations');
    }
}
