<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\LoopingFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;

class BreakerTest extends TestCase
{
    use EndedRuns;
    use LoopingFlow;
    use RefreshDatabase;

    private const BREAKER = ['breaker' => ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10]];

    private FakeCaller $caller;

    private function imported(?array $breaker = ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10]): Version
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $settings = ['refused' => ['resting' => 'Resting for a while.']];
        if ($breaker !== null) {
            $settings['breaker'] = $breaker;
        }
        $version->flow->update(['settings' => $settings, 'active_version_id' => $version->getKey()]);

        return $version->fresh('flow');
    }

    private function answer(string $finish, ?array $structured = null): AgentResult
    {
        return new AgentResult('', $structured, [], $finish, new Usage('anthropic', 'm1', 1, 1));
    }

    /** @param  list<string>  $finishes  what each call answers with: error, ok or nostructure */
    private function calls(string ...$finishes): void
    {
        $this->caller = new FakeCaller(...array_map(fn (string $what) => match ($what) {
            'error' => $this->answer('error'),
            'ok' => $this->answer('stop', ['kind' => 'answer', 'lang' => 'en', 'text' => 'Yes.']),
            'nostructure' => $this->answer('stop'),
        }, $finishes));
        $this->app->instance(Caller::class, $this->caller);
    }

    private function go(): Run
    {
        return $this->app->make(Plexus::class)->run('decide', ['text' => 'hi'], caller: 'a');
    }

    public function test_five_provider_failures_in_five_minutes_rest_the_flow_until_the_rest_ends()
    {
        $this->imported();
        $this->calls('error', 'error', 'error', 'error', 'error', 'ok', 'ok');

        foreach (range(1, 5) as $_) {
            $run = $this->go();
            $this->assertSame('provider', $run->failure);
            $this->travel(30)->seconds();
        }
        $this->assertCount(5, $this->caller->specs);

        $refused = $this->go();
        $this->assertSame('refused', $refused->status);
        $this->assertSame('resting', $refused->failure);
        $this->assertSame('Resting for a while.', $refused->output['text']);
        $this->assertCount(5, $this->caller->specs, 'A resting flow makes no call.');

        $this->travel(9)->minutes();
        $this->assertSame('resting', $this->go()->failure);
        $this->assertCount(5, $this->caller->specs);

        $this->travel(2)->minutes();
        $this->assertSame('done', $this->go()->status);
        $this->assertCount(6, $this->caller->specs);
    }

    // Fails without: Breaker::report() leaving out a draft's run.
    public function test_a_drafts_runs_count_nothing_toward_resting_the_flow(): void
    {
        config(['plexus.queue.connection' => 'database']);
        Queue::fake();
        $version = $this->imported();
        $this->calls('error', 'error', 'error', 'error', 'error', 'error');
        $runs = $this->app->make(QueuedRuns::class);

        foreach (range(1, 5) as $_) {
            $run = $runs->ask($version->flow->fresh(), ['text' => 'hi'], StartedBy::DRAFT, 'editor:Ona');
            $runs->play($run->getKey(), time(), 270);
            $this->assertSame(['provider', 0], [$run->fresh()->failure, $this->counted($run)]);
        }

        $run = $this->go();
        $this->assertSame(['failed', 1], [$run->status, $this->counted($run)]);
        $this->assertFalse($this->app->make(Breaker::class)->resting($version->flow->fresh()));
    }

    public function test_the_rest_ends_by_the_clock_not_by_the_cache_being_cleared()
    {
        $version = $this->imported(['failures' => 1, 'window_minutes' => 5, 'rest_minutes' => 10]);
        $this->calls('error', 'ok');
        $this->go();
        $fences = $this->app->make(Fences::class);

        $this->assertSame('resting', $fences->check($version->flow, $version, null, 'a', null)->reason);
        $this->travel(601)->seconds();
        $this->assertNull($fences->check($version->flow, $version, null, 'a', null));
        $this->assertNotNull(Cache::get('plexus:breaker:'.$version->flow_id), 'The entry is still there: only time ended the rest.');
    }

    public function test_failures_further_apart_than_the_window_do_not_rest_the_flow()
    {
        $this->imported();
        $this->calls(...array_fill(0, 8, 'error'));

        foreach (range(1, 8) as $_) {
            $this->assertSame('failed', $this->go()->status);
            $this->travel(2)->minutes();
        }

        $this->assertCount(8, $this->caller->specs, 'No run was refused.');
    }

    public function test_a_structure_or_node_failure_does_not_count_and_neither_does_a_success_reset()
    {
        $this->imported(['failures' => 3, 'window_minutes' => 5, 'rest_minutes' => 10]);
        // Two provider failures, then a success, a structure failure and a node failure (the fake has nothing left).
        $this->calls('error', 'error', 'ok', 'nostructure');
        $this->assertSame('provider', $this->go()->failure);
        $this->assertSame('provider', $this->go()->failure);
        $this->assertSame('done', $this->go()->status);
        $this->assertSame('structure', $this->go()->failure);
        $this->assertSame('node', $this->go()->failure);

        // The third provider failure still rests it: the others neither counted nor reset the two.
        $this->calls('error', 'ok');
        $this->assertSame('provider', $this->go()->failure);
        $this->assertSame('resting', $this->go()->failure);
    }

    // Fails without: || $run->failure !== 'provider' (Breaker::report)
    public function test_a_size_failure_does_not_count()
    {
        $this->imported(['failures' => 3, 'window_minutes' => 5, 'rest_minutes' => 10]);
        // Two provider failures, then three calls over the cap, which are never made.
        $this->calls('error', 'error');
        $this->assertSame('provider', $this->go()->failure);
        $this->assertSame('provider', $this->go()->failure);
        config(['plexus.max_prompt_bytes' => 10]);
        foreach (range(1, 3) as $_) {
            $this->assertSame('size', $this->go()->failure);
        }
        $this->assertCount(2, $this->caller->specs);

        // The third provider failure is what rests it: the size failures did not count.
        config(['plexus.max_prompt_bytes' => null]);
        $this->calls('error', 'ok');
        $this->assertSame('provider', $this->go()->failure);
        $this->assertSame('resting', $this->go()->failure);
    }

    public function test_a_flow_without_a_breaker_counts_nothing_and_never_rests()
    {
        $version = $this->imported(null);
        $this->calls(...array_fill(0, 10, 'error'));

        foreach (range(1, 10) as $_) {
            $this->assertSame('provider', $this->go()->failure);
        }

        $this->assertNull(Cache::get('plexus:breaker:'.$version->flow_id));
    }

    public function test_the_state_stays_small_and_a_check_writes_nothing()
    {
        $version = $this->imported(['failures' => 3, 'window_minutes' => 60, 'rest_minutes' => 10]);
        $this->calls('error', 'error');
        $this->go();
        $this->go();
        $before = Cache::get('plexus:breaker:'.$version->flow_id);
        $this->assertCount(2, $before['failures']);

        $this->app->make(Fences::class)->check($version->flow, $version, null, 'a', null);

        $this->assertSame($before, Cache::get('plexus:breaker:'.$version->flow_id));
    }

    public function test_the_breaker_is_per_flow()
    {
        $this->imported(['failures' => 1, 'window_minutes' => 5, 'rest_minutes' => 10]);
        $data = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $data['flow']['slug'] = 'other';
        $other = $this->app->make(Plexus::class)->import($data);
        $other->flow->update(['settings' => ['breaker' => ['failures' => 1, 'window_minutes' => 5, 'rest_minutes' => 10]], 'active_version_id' => $other->getKey()]);
        $this->calls('error', 'ok');

        $this->go();

        $this->assertSame('resting', $this->go()->failure);
        $this->assertSame('done', $this->app->make(Plexus::class)->run('other', ['text' => 'hi'])->status);
    }

    /** A breaker whose cache store fails as told: on every read, on every write, or both. */
    private function brokenCache(bool $read, bool $write): void
    {
        $cache = \Mockery::mock(Repository::class);
        $read
            ? $cache->shouldReceive('get')->andThrow(new \RuntimeException('The cache is down.'))
            : $cache->shouldReceive('get')->andReturn(null);
        $write
            ? $cache->shouldReceive('put')->andThrow(new \RuntimeException('The cache is down.'))
            : $cache->shouldReceive('put')->andReturn(true);
        $this->app->instance(Breaker::class, new Breaker($cache));
        $this->app->forgetInstance(Fences::class);
    }

    public function test_a_cache_that_throws_on_read_lets_the_run_through_with_its_answer_and_reports_the_error()
    {
        Exceptions::fake();
        $this->imported();
        $this->brokenCache(read: true, write: true);
        $this->calls('ok', 'error');

        $run = $this->go();
        $this->assertSame('done', $run->status);
        $this->assertSame('Yes.', $run->output['text']);
        $this->assertTrue($run->exists);

        $failed = $this->go();
        $this->assertSame('failed', $failed->status);
        $this->assertSame('provider', $failed->failure);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The cache is down.');
    }

    public function test_a_cache_that_throws_on_write_returns_the_finished_run_and_reports_the_error()
    {
        Exceptions::fake();
        $this->imported();
        $this->brokenCache(read: false, write: true);
        $this->calls('error');

        $run = $this->go();

        $this->assertSame('failed', $run->status);
        $this->assertSame('provider', $run->failure);
        $this->assertSame(1, Run::count());
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The cache is down.');
    }

    /** How many failures the breaker holds for the run's flow. */
    private function counted(Run $run): int
    {
        return count(Cache::get('plexus:breaker:'.$run->flow_id)['failures'] ?? []);
    }

    // Fails without: Breaker::providerFailed() leaving out the steps up to the last going on
    public function test_a_failure_before_a_going_on_is_not_counted_at_the_next_ending(): void
    {
        config(['plexus.queue.connection' => 'database']);
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('does-summarize', fn () => throw new AgentFailed('no')));
        $failed = false;
        $registry->node(new ClosureNode('does-send', function () use (&$failed) {
            if (! $failed) {
                $failed = true;
                throw new \RuntimeException('no');
            }

            return new Outcome('out', []);
        }));
        $version = $this->activated('handled', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'summarize', 'type' => 'does-summarize', 'config' => ['on_failure' => 'error']],
            ['id' => 'send', 'type' => 'does-send'],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'summarize'],
            ['from' => 'summarize', 'port' => 'out', 'to' => 'send'],
            ['from' => 'summarize', 'port' => 'error', 'to' => 'send'],
        ]);
        $version->flow->update(['settings' => self::BREAKER]);
        $run = $this->play($version->fresh());

        $this->work($this->sentOn($run));

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame(0, $this->counted($run));
    }

    // Fails without: the same, of the last step of a run that a limit ends before it plays another
    public function test_a_limit_met_on_going_on_does_not_count_the_old_failure(): void
    {
        config(['plexus.queue.connection' => 'database']);
        $version = $this->flow(['send' => fn () => throw new AgentFailed('no')]);
        $version->flow->update(['settings' => self::BREAKER]);
        $run = $this->play($version->fresh());
        $job = $this->sentOn($run);
        config(['plexus.max_steps' => 2]);

        $this->work($job);

        $this->assertSame('limit', $run->fresh()->failure);
        $this->assertSame(0, $this->counted($run));
    }

    // Fails without: the steps after the last going on still asked about, so the second failure is counted
    public function test_a_provider_that_fails_again_after_a_going_on_is_counted_again(): void
    {
        config(['plexus.queue.connection' => 'database']);
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('does-summarize', fn () => throw new AgentFailed('no')));
        $checks = 0;
        $registry->node(new ClosureNode('does-check', function () use (&$checks) {
            return match (++$checks) {
                1 => throw new \RuntimeException('no'),
                2 => new Outcome('again', []),
                default => new Outcome('done', []),
            };
        }, ['again', 'done'], ['again']));
        $registry->node(new ClosureNode('does-send', fn () => new Outcome('out', [])));
        $version = $this->activated('again', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'summarize', 'type' => 'does-summarize', 'config' => ['on_failure' => 'error']],
            ['id' => 'check', 'type' => 'does-check'],
            ['id' => 'send', 'type' => 'does-send'],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'summarize'],
            ['from' => 'summarize', 'port' => 'out', 'to' => 'check'],
            ['from' => 'summarize', 'port' => 'error', 'to' => 'check'],
            ['from' => 'check', 'port' => 'again', 'to' => 'summarize'],
            ['from' => 'check', 'port' => 'done', 'to' => 'send'],
        ]);
        $version->flow->update(['settings' => self::BREAKER]);
        $run = $this->play($version->fresh());
        $this->app->make(Breaker::class)->report($run->flow, $run);

        $this->work($this->sentOn($run));

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame(2, $this->counted($run));
    }

    private function providerFailure(): Run
    {
        $run = new Run(['status' => 'failed', 'failure' => 'provider']);
        $run->status = 'failed';
        $run->failure = 'provider';

        return $run;
    }

    public function test_a_stale_failure_does_not_clear_a_rest_set_since()
    {
        // Fails without: the writer that read the older entry stores until null over the rest another worker set.
        $flow = $this->imported()->flow;
        $key = 'plexus:breaker:'.$flow->getKey();
        $until = now()->addMinutes(10)->getTimestamp();
        $stale = ['failures' => [now()->getTimestamp() - 5], 'until' => null];

        $cache = new class(new ArrayStore, $stale, $key) extends \Illuminate\Cache\Repository
        {
            private int $reads = 0;

            public function __construct($store, private array $stale, private string $key)
            {
                parent::__construct($store);
            }

            public function get($key, $default = null): mixed
            {
                return $key === $this->key && $this->reads++ === 0 ? $this->stale : parent::get($key, $default);
            }
        };
        $cache->put($key, ['failures' => [], 'until' => $until], 600);

        (new Breaker($cache))->report($flow, $this->providerFailure());

        $this->assertSame($until, $cache->get($key)['until']);
    }

    public function test_a_store_without_locks_still_counts()
    {
        // Fails without: a breaker that needs a lock provider counts nothing on a store without one.
        $flow = $this->imported(['failures' => 2, 'window_minutes' => 5, 'rest_minutes' => 10])->flow;
        $store = new class implements Store
        {
            private array $data = [];

            public function get($key)
            {
                return $this->data[$key] ?? null;
            }

            public function many(array $keys)
            {
                return array_map(fn ($k) => $this->get($k), array_combine($keys, $keys));
            }

            public function put($key, $value, $seconds)
            {
                $this->data[$key] = $value;

                return true;
            }

            public function putMany(array $values, $seconds)
            {
                foreach ($values as $k => $v) {
                    $this->put($k, $v, $seconds);
                }

                return true;
            }

            public function increment($key, $value = 1)
            {
                return false;
            }

            public function decrement($key, $value = 1)
            {
                return false;
            }

            public function forever($key, $value)
            {
                return $this->put($key, $value, 0);
            }

            public function forget($key)
            {
                unset($this->data[$key]);

                return true;
            }

            public function flush()
            {
                $this->data = [];

                return true;
            }

            public function touch($key, $seconds)
            {
                return true;
            }

            public function getPrefix()
            {
                return '';
            }
        };
        $breaker = new Breaker(new \Illuminate\Cache\Repository($store));

        $breaker->report($flow, $this->providerFailure());
        $this->assertFalse($breaker->resting($flow));
        $breaker->report($flow, $this->providerFailure());
        $this->assertTrue($breaker->resting($flow));
    }

    public function test_a_lock_that_fails_otherwise_than_by_a_timeout_is_reported_and_the_failure_still_counts()
    {
        // Fails without: Breaker::count() catching any Throwable of the lock, not only LockTimeoutException, and going on to tally().
        Exceptions::fake();
        $flow = $this->imported(['failures' => 2, 'window_minutes' => 5, 'rest_minutes' => 10])->flow;
        // A database store with no cache_locks table, or a Redis hiccup on the lock key alone.
        $store = new class extends ArrayStore
        {
            public function lock($name, $seconds = 0, $owner = null)
            {
                return new class($name, $seconds, $owner) extends Lock
                {
                    public function acquire()
                    {
                        throw new \RuntimeException('The lock is down.');
                    }

                    public function release()
                    {
                        throw new \LogicException('A lock never had is not let go.');
                    }

                    public function forceRelease()
                    {
                        throw new \LogicException('A lock never had is not let go.');
                    }

                    protected function getCurrentOwner()
                    {
                        return null;
                    }
                };
            }
        };
        $breaker = new Breaker(new \Illuminate\Cache\Repository($store));

        $breaker->report($flow, $this->providerFailure());
        $this->assertFalse($breaker->resting($flow));
        $breaker->report($flow, $this->providerFailure());
        $this->assertTrue($breaker->resting($flow));
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The lock is down.');
        Exceptions::assertNotReported(\LogicException::class);
    }

    /** The flow `handles`, resting after two: two agents, each of whose failure leaves by `error` and is gone on from. */
    private function handling(array $config = []): Version
    {
        $agent = ['instructions' => 'Answer.', 'on_failure' => 'error', 'output' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']]] + $config;
        $version = $this->app->make(Plexus::class)->import(['plexus' => 1, 'flow' => ['slug' => 'handles', 'name' => 'Handles'], 'version' => ['graph' => ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'first', 'type' => 'agent', 'config' => $agent],
            ['id' => 'second', 'type' => 'agent', 'config' => $agent],
            ['id' => 'end', 'type' => 'output'],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'first'],
            ['from' => 'first', 'port' => 'out', 'to' => 'second'],
            ['from' => 'first', 'port' => 'error', 'to' => 'second'],
            ['from' => 'second', 'port' => 'out', 'to' => 'end'],
            ['from' => 'second', 'port' => 'error', 'to' => 'end'],
        ]]]]);
        $version->flow->update(['settings' => ['breaker' => ['failures' => 2, 'window_minutes' => 5, 'rest_minutes' => 10]], 'active_version_id' => $version->getKey()]);

        return $version->fresh('flow');
    }

    private function handled(): Run
    {
        return $this->app->make(Plexus::class)->run('handles', [], caller: 'a');
    }

    // Fails without: the question about the steps, for a run that did not itself fail with `provider`
    public function test_a_run_that_handled_the_providers_failure_counts_once()
    {
        $this->handling();
        $this->calls('error', 'error', 'error', 'error');

        $this->assertSame('done', $this->handled()->status);
        $this->assertSame('done', $this->handled()->status, 'Two handled steps of one run count once.');
        $this->assertSame('resting', $this->handled()->failure);
    }

    // Fails without: a step that its loop skipped counted among those left by `error`
    public function test_a_providers_failure_whose_item_a_loop_skipped_counts(): void
    {
        $version = $this->looping(['write' => fn () => throw new AgentFailed('no')], ['item_fails' => 'skip']);
        $version->flow->update(['settings' => self::BREAKER]);
        $run = $this->over(2, $version);

        $this->app->make(Breaker::class)->report($run->flow, $run);

        $this->assertSame('done', $run->status);
        $this->assertSame(1, $this->counted($run));
    }

    // Fails without: the question about the steps for a run that ended failed another way
    public function test_a_run_that_handled_the_providers_failure_and_was_ended_as_failed_counts()
    {
        $version = $this->app->make(Plexus::class)->import(['plexus' => 1, 'flow' => ['slug' => 'gives-up', 'name' => 'Gives up'], 'version' => ['graph' => ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'draft', 'type' => 'agent', 'config' => ['instructions' => 'Answer.', 'on_failure' => 'error']],
            ['id' => 'end', 'type' => 'output'],
            ['id' => 'give_up', 'type' => 'fail'],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'draft'],
            ['from' => 'draft', 'port' => 'out', 'to' => 'end'],
            ['from' => 'draft', 'port' => 'error', 'to' => 'give_up'],
        ]]]]);
        $version->flow->update(['settings' => ['breaker' => ['failures' => 1, 'window_minutes' => 5, 'rest_minutes' => 10]], 'active_version_id' => $version->getKey()]);
        $this->calls('error');

        $this->assertSame('ended', $this->app->make(Plexus::class)->run('gives-up', [], caller: 'a')->failure);
        $this->assertTrue($this->app->make(Breaker::class)->resting($version->flow->fresh()));
    }

    // Fails without: the last step asked of a run that a limit ended before the next try
    public function test_a_providers_failure_that_a_limit_kept_from_its_next_try_counts()
    {
        $this->handling(['try_again' => 3]);
        config(['plexus.max_steps' => 2]);
        $this->calls('error', 'error');

        $this->assertSame('limit', $this->handled()->failure);
        $this->assertSame('limit', $this->handled()->failure);
        $this->assertSame('resting', $this->handled()->failure);
    }

    // Fails without: only the last step asked of a run that a limit ended
    public function test_a_limit_reached_after_a_try_that_passed_does_not_count()
    {
        $this->handling(['try_again' => 1]);
        config(['plexus.max_steps' => 3]);
        $this->calls('error', 'ok', 'error', 'ok', 'error', 'ok');

        foreach (range(1, 3) as $_) {
            $this->assertSame('limit', $this->handled()->failure);
        }
    }

    // Fails without: only a step left by `error` counted among those that failed
    public function test_a_try_that_passed_in_the_end_does_not_count()
    {
        $this->handling(['try_again' => 1]);
        $this->calls('error', 'ok', 'ok', 'error', 'ok', 'ok', 'ok', 'ok');

        foreach (range(1, 3) as $_) {
            $this->assertSame('done', $this->handled()->status);
        }
    }

    /**
     * A run of the flow `pauses`, resting after one: an agent whose provider fails and is gone on from, then a wait that a
     * person answers $minutes later.
     */
    private function answeredAfter(int $minutes): Flow
    {
        config(['plexus.queue.connection' => 'database']);
        $this->app->make(Registry::class)->node(new WaitingNode);
        $plexus = $this->app->make(Plexus::class);
        $agent = ['instructions' => 'Answer.', 'on_failure' => 'error', 'output' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']]];
        $version = $plexus->import(['plexus' => 1, 'flow' => ['slug' => 'pauses', 'name' => 'Pauses'], 'version' => ['graph' => ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'draft', 'type' => 'agent', 'config' => $agent],
            ['id' => 'pause', 'type' => 'pause'],
            ['id' => 'end', 'type' => 'output'],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'draft'],
            ['from' => 'draft', 'port' => 'out', 'to' => 'pause'],
            ['from' => 'draft', 'port' => 'error', 'to' => 'pause'],
            ['from' => 'pause', 'port' => 'yes', 'to' => 'end'],
        ]]]]);
        $version->flow->update(['settings' => ['breaker' => ['failures' => 1, 'window_minutes' => 5, 'rest_minutes' => 10]], 'active_version_id' => $version->getKey()]);
        $this->calls('error');
        Bus::fake([ResumeRun::class]);
        $run = $plexus->run('pauses', [], caller: 'a');
        $this->assertSame('waiting', $run->status);

        $this->travel($minutes)->minutes();
        $plexus->answer(Wait::query()->where('run_id', $run->getKey())->sole(), true, 'ada');
        $this->app->forgetScopedInstances();
        $this->app->call([Bus::dispatched(ResumeRun::class)->sole(), 'handle']);
        $this->assertSame('done', $run->fresh()->status);

        return $version->flow->fresh();
    }

    // Fails without: the handled step's `finished_at` asked against the window
    public function test_a_failure_handled_longer_ago_than_the_window_does_not_count()
    {
        $this->assertFalse($this->app->make(Breaker::class)->resting($this->answeredAfter(6)));
    }

    // Fails without: a failure handled before a wait counted where the run ends inside the window
    public function test_a_failure_handled_before_a_wait_inside_the_window_counts()
    {
        $this->assertTrue($this->app->make(Breaker::class)->resting($this->answeredAfter(4)));
    }

    // Fails without: only the provider's failure counted among those handled
    public function test_a_handled_failure_of_another_kind_does_not_count()
    {
        $this->handling();
        $this->calls(...array_fill(0, 6, 'nostructure'));

        foreach (range(1, 3) as $_) {
            $this->assertSame('done', $this->handled()->status);
        }
    }
}
