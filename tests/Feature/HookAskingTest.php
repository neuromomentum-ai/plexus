<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Mockery;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

class HookAskingTest extends TestCase
{
    use HookedFlow;
    use RefreshDatabase;

    private const BUDGET = ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0];

    private const LIMIT = [['name' => 'each', 'max' => 1, 'per_hours' => 1, 'by' => 'caller']];

    public function test_a_call_with_a_token_of_the_flow_asks_for_a_queued_run_with_the_body_as_its_input()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->hooked();
        [$row, $token] = $this->token();
        $this->travelTo('2026-12-07 06:00:30');

        $answer = $this->hook('decide', $token, '{"text":"Order 1042 was paid.","order":{"id":1042,"lines":[{"sku":"A-1"}]}}');

        $this->assertSame(1, Run::count(), 'A run was asked for.');
        $run = Run::sole();
        $this->assertSame([202, '{"run":'.$run->getKey().',"status":"queued"}', 'no-store, private', 'application/json', []], [
            $answer->getStatusCode(), $answer->getContent(), $answer->headers->get('Cache-Control'), $answer->headers->get('Content-Type'), $answer->headers->getCookies(),
        ]);
        $this->assertNull($answer->headers->get('WWW-Authenticate'));
        $this->assertSame(
            ['queued', 'webhook', 'hook:github', null, null, null, ['text' => 'Order 1042 was paid.', 'order' => ['id' => 1042, 'lines' => [['sku' => 'A-1']]]]],
            [$run->status, $run->triggered_by, $run->caller, $run->request_key, $run->tag, $run->thread_id, $run->input],
        );
        $this->assertSame($this->version->getKey(), (int) $run->version_id);
        $this->assertSame('2026-12-07 06:00:30', $run->queued_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 06:00:30', $row->fresh()->last_used_at->format('Y-m-d H:i:s'));
        Queue::assertPushed(RunQueued::class, 1);
        Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->run === $run->getKey() && $job->timeout === 270);
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_the_same_key_sent_twice_is_one_run_answered_202_and_then_200()
    {
        Queue::fake();
        $this->hooked();
        [$row, $token] = $this->token();
        [, $second] = $this->token('stripe');
        $key = ['HTTP_IDEMPOTENCY_KEY' => 'evt_1042'];

        $first = $this->hook('decide', $token, '{"text":"Paid."}', $key);
        $this->assertSame(1, Run::count(), 'The first sending asked for a run.');
        $run = Run::sole();
        $this->assertSame("hook:{$row->getKey()}:evt_1042", $run->request_key);
        $again = $this->hook('decide', $token, '{"text":"Another body."}', $key);

        $this->assertSame([202, '{"run":'.$run->getKey().',"status":"queued"}'], [$first->getStatusCode(), $first->getContent()]);
        $this->assertSame([200, '{"run":'.$run->getKey().',"status":"queued"}'], [$again->getStatusCode(), $again->getContent()]);
        $this->assertSame([1, ['text' => 'Paid.']], [Run::count(), $run->fresh()->input]);
        Queue::assertPushed(RunQueued::class, 1);

        // As the run stands now; and the name belongs to one token: another token's same name is another run.
        $run->close(['status' => 'done', 'output' => ['text' => 'Noted.'], 'finished_at' => now()], 'queued');
        $this->assertSame('{"run":'.$run->getKey().',"status":"done"}', $this->hook('decide', $token, '{}', $key)->getContent());
        $this->assertSame(202, $this->hook('decide', $second, '{"text":"Paid."}', $key)->getStatusCode());
        $this->assertSame(2, Run::count());

        // Without the header a request sent twice is two runs.
        $this->hook('decide', $token);
        $this->hook('decide', $token);
        $this->assertSame(4, Run::count());
    }

    public function test_a_key_is_stored_whole_up_to_128_characters_and_one_out_of_bounds_is_the_422_of_the_key()
    {
        Queue::fake();
        $this->hooked();
        [$row, $token] = $this->token();
        $long = str_repeat('k', 128);

        $answer = $this->hook('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => $long]);

        $this->assertSame(202, $answer->getStatusCode());
        $this->assertSame("hook:{$row->getKey()}:{$long}", Run::sole()->request_key);
        $this->assertLessThanOrEqual(191, strlen('hook:'.PHP_INT_MAX.':'.$long), 'The largest id and the longest header fit a key.');
        $this->assertSame(153, strlen('hook:'.PHP_INT_MAX.':'.$long));

        $message = '{"message":"Idempotency-Key must be 1 to 128 visible ASCII characters with no space, sent once."}';
        foreach ([str_repeat('k', 129), '', 'a b', 'ąžuolas', "a\tb", ' '] as $bad) {
            $answer = $this->hook('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => $bad]);

            $this->assertSame([422, $message], [$answer->getStatusCode(), $answer->getContent()], json_encode($bad));
        }

        $request = Request::create('/hooks/decide', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], '{"text":"Hi"}');
        $request->headers->set('Idempotency-Key', ['one', 'two']);
        $twice = TestResponse::fromBaseResponse($this->app->make(Kernel::class)->handle($request));

        $this->assertSame([422, $message], [$twice->getStatusCode(), $twice->getContent()], 'Two headers.');
        $this->assertSame(1, Run::count(), 'Nothing but the first was asked for.');
        Queue::assertPushed(RunQueued::class, 1);
    }

    /** The decide fixture, starting at a chat trigger, imported as a second version of the flow. */
    private function chatVersion(): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config']['model'] = 'm1';

        return $this->app->make(Plexus::class)->import($file);
    }

    private function activate(?Version $version): void
    {
        Flow::query()->whereKey($this->flow->getKey())->update(['active_version_id' => $version?->getKey()]);
    }

    private function settle(array $settings): void
    {
        Flow::query()->whereKey($this->flow->getKey())->first()->update(['settings' => $settings]);
    }

    /** A day's spend of 5 USD, by a run of this caller. */
    private function spend(string $caller = 'hook:github'): Run
    {
        $run = $this->queued(['status' => 'done', 'triggered_by' => 'webhook', 'caller' => $caller, 'started_at' => now('UTC')]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => 5, 'started_at' => now('UTC')]);

        return $run;
    }

    public function test_a_request_sent_again_is_told_of_its_run_even_while_the_flow_sleeps_rests_or_is_spent()
    {
        Queue::fake();
        $this->hooked(['budget' => self::BUDGET, 'limits' => [['name' => 'each', 'max' => 5, 'per_hours' => 1, 'by' => 'caller']]]);
        [, $token] = $this->token();
        $key = ['HTTP_IDEMPOTENCY_KEY' => 'evt_1'];
        $chat = $this->chatVersion();
        $this->assertSame(202, $this->hook('decide', $token, '{"text":"Hi"}', $key)->getStatusCode());
        $run = Run::sole();
        $expect = '{"run":'.$run->getKey().',"status":"queued"}';

        $this->activate(null);
        $this->assertSame([200, $expect], $this->sameKey($token, $key), 'The flow has no active version.');
        $this->activate($chat);
        $this->assertSame([200, $expect], $this->sameKey($token, $key), 'The active version starts at a chat trigger.');
        $this->activate($this->version);
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->assertSame([200, $expect], $this->sameKey($token, $key), 'The queue would play the run inside the request.');
        config(['plexus.queue.connection' => 'database']);
        $this->spend();
        $rows = Run::count();
        $this->assertSame([200, $expect], $this->sameKey($token, $key), 'The budget is spent.');
        $this->settle(['limits' => self::LIMIT]);
        $this->assertSame([200, $expect], $this->sameKey($token, $key), 'The limit is reached.');

        $this->assertSame($rows, Run::count());
        Queue::assertPushed(RunQueued::class, 1);
    }

    /** @return array{0: int, 1: string} */
    private function sameKey(string $token, array $key): array
    {
        $answer = $this->hook('decide', $token, '{"text":"Hi"}', $key);

        return [$answer->getStatusCode(), $answer->getContent()];
    }

    public function test_a_held_key_whose_run_expired_is_answered_failed_and_closed()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->hooked();
        [$row, $token] = $this->token();
        $run = $this->queued([
            'request_key' => "hook:{$row->getKey()}:evt_1", 'triggered_by' => 'webhook', 'caller' => 'hook:github',
            'queued_at' => now()->subMinutes(16), 'started_at' => now()->subMinutes(16),
        ]);

        $answer = $this->hook('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'evt_1']);

        $this->assertSame([200, '{"run":'.$run->getKey().',"status":"failed"}'], [$answer->getStatusCode(), $answer->getContent()]);
        $closed = $run->fresh();
        $this->assertSame(['failed', 'expired'], [$closed->status, $closed->failure]);
        $this->assertSame(1, Run::count());
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Queue::assertNothingPushed();
    }

    /** Calls $then once, after the $nth select of plexus_runs that names request_key has been made. */
    private function afterSelectOfKey(int $nth, Closure $then): void
    {
        $seen = 0;
        DB::listen(function (QueryExecuted $query) use (&$seen, $nth, $then) {
            if (! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'plexus_runs') || ! str_contains($query->sql, 'request_key')) {
                return;
            }
            if (++$seen === $nth) {
                $then();
            }
        });
    }

    public function test_two_sendings_of_one_key_at_once_are_one_run()
    {
        foreach ([1 => 'the controller\'s look', 2 => 'the asking\'s own look'] as $nth => $which) {
            Queue::fake();
            Run::query()->delete();
            $this->hooked([], 'trigger.webhook', 'decide'.$nth);
            [$row, $token] = $this->token('github', $this->flow);
            $other = null;
            $this->afterSelectOfKey($nth, function () use (&$other, $row) {
                $other = $this->queued([
                    'request_key' => "hook:{$row->getKey()}:evt_1", 'triggered_by' => 'webhook', 'caller' => 'hook:github', 'input' => ['text' => 'The other sending'],
                ]);
            });

            $answer = $this->hook('decide'.$nth, $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'evt_1']);

            $this->assertNotNull($other, "The other sending was stored after {$which}.");
            $this->assertSame([200, '{"run":'.$other->getKey().',"status":"queued"}'], [$answer->getStatusCode(), $answer->getContent()], $which);
            $this->assertSame(1, Run::count(), $which);
            $this->assertSame(['text' => 'The other sending'], Run::sole()->input);
            Queue::assertNothingPushed();
        }
    }

    public function test_a_token_revoked_between_the_look_and_the_asking_is_still_asked_for_and_is_the_401_from_the_next_call_on()
    {
        Queue::fake();
        Exceptions::fake();
        $this->hooked();
        [$row, $token] = $this->token();
        $revoked = false;
        DB::listen(function (QueryExecuted $query) use (&$revoked, $row) {
            if (! $revoked && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'plexus_hook_tokens')) {
                $revoked = true;
                HookToken::query()->whereKey($row->getKey())->delete();
            }
        });

        $answer = $this->hook('decide', $token);

        $this->assertTrue($revoked);
        $this->assertSame(202, $answer->getStatusCode());
        $this->assertSame('hook:github', Run::sole()->caller);
        Exceptions::assertNothingReported();
        $this->assertSame(401, $this->hook('decide', $token)->getStatusCode());
        $this->assertSame(1, Run::count());
    }

    public function test_the_active_version_changed_between_the_check_and_the_asking_is_not_the_one_played()
    {
        Queue::fake();
        $this->hooked();
        [, $token] = $this->token();
        $chat = $this->chatVersion();

        // The webhook version is checked; then the chat version is made the active one, as the asking looks for the key.
        $this->afterSelectOfKey(2, fn () => $this->activate($chat));
        $answer = $this->hook('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'evt_1']);

        $this->assertSame(202, $answer->getStatusCode());
        $this->assertSame($this->version->getKey(), (int) Run::sole()->version_id, 'The version that was checked.');
        $this->assertSame($chat->getKey(), (int) $this->flow->fresh()->active_version_id);

        // And as the version is checked: the chat version becomes the active one right after it was read, with no key
        // to look for, so that a flow read again for the asking would play it.
        Run::query()->delete();
        $this->activate($this->version);
        $moved = false;
        DB::listen(function (QueryExecuted $query) use (&$moved, $chat) {
            if (! $moved && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'plexus_versions')) {
                $moved = true;
                $this->activate($chat);
            }
        });

        $answer = $this->hook('decide', $token);

        $this->assertTrue($moved);
        $this->assertSame(202, $answer->getStatusCode());
        $this->assertSame($this->version->getKey(), (int) Run::sole()->version_id, 'The version that was checked.');
    }

    public function test_the_other_way_about_a_chat_version_checked_is_a_409_whatever_becomes_active_after()
    {
        Queue::fake();
        $this->hooked();
        [, $token] = $this->token();
        $chat = $this->chatVersion();
        $this->activate($chat);
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done) {
            if (! $done && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'plexus_versions')) {
                $done = true;
                $this->activate($this->version);
            }
        });

        $answer = $this->hook('decide', $token);

        $this->assertTrue($done);
        $this->assertSame([409, '{"message":"The flow\'s active version does not start at a webhook trigger."}'], [$answer->getStatusCode(), $answer->getContent()]);
        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
    }

    public function test_with_strict_models_a_call_is_asked_for()
    {
        Queue::fake();
        $this->hooked();
        [, $token] = $this->token();
        Model::preventLazyLoading();

        try {
            $answer = $this->hook('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'evt_1']);
        } finally {
            Model::preventLazyLoading(false);
        }

        $this->assertSame(202, $answer->getStatusCode());
        $this->assertSame(1, Run::count());
    }

    public function test_a_limit_refuses_with_429_and_each_token_is_a_caller_apart()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->hooked(['limits' => self::LIMIT, 'refused' => ['rate' => 'Slow down.']]);
        [, $token] = $this->token();
        [, $second] = $this->token('stripe');

        $this->assertSame(202, $this->hook('decide', $token)->getStatusCode());
        $refused = $this->hook('decide', $token);

        $this->assertSame([429, '{"message":"Slow down.","reason":"rate"}', 'no-store, private'], [$refused->getStatusCode(), $refused->getContent(), $refused->headers->get('Cache-Control')]);
        $this->assertNull($refused->headers->get('Retry-After'));
        $this->assertSame(1, Run::count());
        $this->assertSame(202, $this->hook('decide', $second)->getStatusCode(), 'Another token is another caller.');

        $this->settle(['limits' => self::LIMIT]);
        $refused = $this->hook('decide', $token);

        $this->assertSame([429, '{"message":"Too many runs of this flow were asked for. Try again later.","reason":"rate"}'], [$refused->getStatusCode(), $refused->getContent()]);
        $this->assertSame(2, Run::count());
        Queue::assertPushed(RunQueued::class, 2);
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_a_budget_spent_a_resting_flow_and_a_model_with_no_price_are_503_with_the_flows_words_or_a_fixed_sentence()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->hooked();
        [, $token] = $this->token();
        $breaker = ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10];
        $cases = [
            'budget' => [
                ['budget' => self::BUDGET], fn () => $this->spend(), "The flow's budget is spent.",
            ],
            'resting' => [
                ['breaker' => $breaker], fn () => Cache::put('plexus:breaker:'.$this->flow->getKey(), ['failures' => [], 'until' => now()->addMinutes(10)->getTimestamp()]),
                'The flow is resting after repeated failures of its provider.',
            ],
            'unpriced' => [
                ['budget' => self::BUDGET], fn () => config(['plexus.prices' => []]), 'The flow cannot be run: a model it calls has no price.',
            ],
        ];

        foreach ($cases as $reason => [$settings, $setUp, $fixed]) {
            $setUp();
            $rows = Run::count();
            $this->settle($settings + ['refused' => [$reason => "The flow's own words for {$reason}."]]);
            $own = $this->hook('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'evt_'.$reason]);
            $this->settle($settings);
            $plain = $this->hook('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'evt_'.$reason]);

            $this->assertSame([503, json_encode(['message' => "The flow's own words for {$reason}.", 'reason' => $reason])], [$own->getStatusCode(), $own->getContent()], $reason);
            $this->assertSame([503, json_encode(['message' => $fixed, 'reason' => $reason])], [$plain->getStatusCode(), $plain->getContent()], $reason);
            $this->assertSame($rows, Run::count(), $reason);
            $this->settle([]);
            Cache::forget('plexus:breaker:'.$this->flow->getKey());
            config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        }

        // A reason a host's own fences give is the fixed 503 of any other reason.
        $this->app->instance(Fences::class, new class($this->app->make(Registry::class), $this->app->make(Breaker::class)) extends Fences
        {
            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                return new Refusal('closed', '');
            }
        });
        $closed = $this->hook('decide', $token);
        $this->assertSame([503, '{"message":"The flow refused the run.","reason":"closed"}'], [$closed->getStatusCode(), $closed->getContent()]);

        $this->assertSame(1, Run::count(), 'Only the spent run is a row: nothing was asked for.');
        Queue::assertNothingPushed();
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_a_refusal_holds_no_key_the_same_key_sent_once_the_fence_has_lifted_is_asked_for()
    {
        Queue::fake();
        $this->hooked(['budget' => self::BUDGET]);
        [, $token] = $this->token();
        $key = ['HTTP_IDEMPOTENCY_KEY' => 'evt_1'];
        $spent = $this->spend();

        $this->assertSame(503, $this->hook('decide', $token, '{"text":"Hi"}', $key)->getStatusCode());
        $this->assertSame(1, Run::count());
        $spent->steps()->delete();

        $answer = $this->hook('decide', $token, '{"text":"Hi"}', $key);

        $this->assertSame(202, $answer->getStatusCode());
        $this->assertSame(2, Run::count());
    }

    public function test_a_burst_of_hooks_does_not_walk_past_a_budget()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->hooked(['budget' => self::BUDGET, 'refused' => ['budget' => 'Closed for today.']]);
        [, $token] = $this->token();
        // One token in and one out, at a million dollars a million tokens: 2 USD a run, against 1 USD a day.
        config(['plexus.prices' => ['m1' => ['input' => 1_000_000, 'output' => 1_000_000]]]);
        $fake = $this->fake($this->answer('Hello.'), $this->answer('Hello.'), $this->answer('Hello.'), $this->answer('Hello.'));
        $stand = fn () => Run::query()->orderBy('id')->get()->map(fn (Run $run) => [$run->status, $run->failure])->all();

        foreach ([1, 2, 3] as $_) {
            $this->assertSame(202, $this->hook('decide', $token)->getStatusCode());
        }
        $this->assertSame([['queued', null], ['queued', null], ['queued', null]], $stand());
        foreach (Queue::pushed(RunQueued::class) as $job) {
            $this->app->call([$job, 'handle']);
        }

        $this->assertSame([['done', null], ['refused', 'budget'], ['refused', 'budget']], $stand());
        $this->assertCount(1, $fake->specs, 'One play was paid for.');
        $fourth = $this->hook('decide', $token);
        $this->assertSame([503, '{"message":"Closed for today.","reason":"budget"}'], [$fourth->getStatusCode(), $fourth->getContent()]);
        $this->assertSame(3, Run::count());
        Queue::assertPushed(RunQueued::class, 3);
        Event::assertDispatchedTimes(RunEnded::class, 3);
    }

    public function test_a_run_a_hook_asked_for_is_not_played_after_its_minutes()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->hooked();
        [, $token] = $this->token();
        $fake = $this->fake($this->answer('Hello.'));
        $key = ['HTTP_IDEMPOTENCY_KEY' => 'evt_1'];

        $this->assertSame(202, $this->hook('decide', $token, '{"text":"Hi"}', $key)->getStatusCode());
        $run = Run::sole();
        $job = Queue::pushed(RunQueued::class)->first();
        $this->travel(16)->minutes();

        $this->app->call([$job, 'handle']);

        $closed = $run->fresh();
        $this->assertSame(['failed', 'expired'], [$closed->status, $closed->failure]);
        $this->assertSame([], $fake->specs, 'No model was asked.');
        Event::assertDispatchedTimes(RunEnded::class, 1);
        $again = $this->hook('decide', $token, '{"text":"Hi"}', $key);
        $this->assertSame([200, '{"run":'.$run->getKey().',"status":"failed"}'], [$again->getStatusCode(), $again->getContent()]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_a_queue_that_throws_is_the_500_with_no_word_of_it_and_the_run_is_stored_failed()
    {
        Queue::fake();
        Exceptions::fake();
        Event::fake([RunEnded::class]);
        $this->hooked();
        [, $token] = $this->token();
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->andThrow(new \RuntimeException('The queue is down at db-7.'));
        $this->app->instance(Dispatcher::class, $bus);
        $key = ['HTTP_IDEMPOTENCY_KEY' => 'evt_1'];

        $answer = $this->hook('decide', $token, '{"text":"Hi"}', $key);

        $this->assertSame([500, '{"message":"The run could not be asked for."}'], [$answer->getStatusCode(), $answer->getContent()]);
        $this->assertStringNotContainsString('db-7', (string) $answer->getContent());
        $this->assertSame(1, Run::count(), 'A run was stored before the queue was asked.');
        $run = Run::sole();
        $this->assertSame(['failed', 'queue', Run::NOT_HANDED], [$run->status, $run->failure, $run->error]);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The queue is down at db-7.');
        $again = $this->hook('decide', $token, '{"text":"Hi"}', $key);
        $this->assertSame([200, '{"run":'.$run->getKey().',"status":"failed"}'], [$again->getStatusCode(), $again->getContent()]);
    }

    public function test_an_object_whose_keys_are_0_and_1_is_the_202_and_its_input_is_a_list()
    {
        Queue::fake();
        $this->hooked();
        [, $token] = $this->token();

        $answer = $this->hook('decide', $token, '{"0":"a","1":"b"}');

        $this->assertSame(202, $answer->getStatusCode());
        $this->assertSame(['a', 'b'], Run::sole()->input);
    }

    public function test_a_real_database_queue_stores_one_job_with_no_token_and_a_worker_plays_it()
    {
        // The queue's tables are made here, and on MariaDB and MySQL a table made commits the test's transaction, which
        // would leave this test's rows to the next one. SQLite and PostgreSQL make tables inside a transaction, so they run it.
        // What is proven is the framework's, not the database's.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Making a table here would commit the test\'s transaction on this database.');
        }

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
        $this->hooked();
        config([
            'queue.connections.stored' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
            'plexus.queue.connection' => 'stored',
        ]);
        [, $token] = $this->token();
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));

        $answer = $this->hook('decide', $token, '{"text":"Order 1042 was paid."}');

        $this->assertSame(202, $answer->getStatusCode());
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertStringNotContainsString($token, (string) DB::table('jobs')->value('payload'));
        $this->assertStringNotContainsString(substr($token, 4, 20), (string) DB::table('jobs')->value('payload'));

        $this->artisan('queue:work', ['connection' => 'stored', '--once' => true])->assertExitCode(0);

        $run = Run::sole();
        $this->assertSame(['done', 'webhook'], [$run->status, $run->triggered_by]);
        $first = $run->steps()->orderBy('sequence')->first();
        $this->assertSame('trigger.webhook', $first->type);
        $this->assertSame(['text' => 'Order 1042 was paid.'], $first->output);
        $this->assertCount(1, $fake->specs);
        $this->assertSame(0, DB::table('jobs')->count());
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_the_answers_come_in_the_designs_order()
    {
        Queue::fake();
        $this->hooked(['budget' => self::BUDGET, 'limits' => self::LIMIT]);
        [$row, $token] = $this->token();
        $chat = $this->chatVersion();
        $list = '['.str_repeat('1,', 32767).'1]';
        $this->assertSame(65537, strlen($list));
        // The worst state a flow can be in: asleep, on a queue that plays at once, with its budget spent and its limit reached.
        $spent = $this->spend();
        $held = $this->queued(['request_key' => "hook:{$row->getKey()}:held", 'triggered_by' => 'webhook', 'caller' => 'hook:github']);
        $this->activate(null);
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $new = ['HTTP_IDEMPOTENCY_KEY' => 'new'];
        $seen = [];
        $call = function (?string $bearer, string $body = '{"a":1}', array $server = []) use (&$seen) {
            $answer = $this->hook('decide', $bearer, $body, $server);
            $seen[] = $answer->getStatusCode();

            return $answer;
        };

        $call(null);
        $call($token, $list, ['CONTENT_TYPE' => 'text/plain']);
        $call($token, '[1]', ['CONTENT_TYPE' => 'text/plain']);
        $call($token, '[1]');
        $call($token, '{"a":1}', ['HTTP_IDEMPOTENCY_KEY' => str_repeat('k', 129)]);
        $this->assertSame('{"run":'.$held->getKey().',"status":"queued"}', $call($token, '{"a":1}', ['HTTP_IDEMPOTENCY_KEY' => 'held'])->getContent());
        $call($token, '{"a":1}', $new);
        $this->activate($chat);
        $call($token, '{"a":1}', $new);
        $this->activate($this->version);
        $call($token, '{"a":1}', $new);
        config(['plexus.queue.connection' => 'database']);
        $call($token, '{"a":1}', $new);
        $spent->steps()->delete();
        $call($token, '{"a":1}', $new);
        $this->settle(['limits' => [['name' => 'each', 'max' => 9, 'per_hours' => 1, 'by' => 'caller']]]);
        $first = $call($token, '{"a":1}', $new);
        $call($token, '{"a":1}', $new);

        $this->assertSame([401, 413, 415, 422, 422, 200, 409, 409, 503, 503, 429, 202, 200], $seen);
        $this->assertCount(13, $seen);
        $this->assertSame('{"run":'.Run::query()->where('request_key', "hook:{$row->getKey()}:new")->value('id').',"status":"queued"}', $first->getContent());
        $this->assertSame(3, Run::count(), 'The spent run, the held one and the one asked for.');
        Queue::assertPushed(RunQueued::class, 1);
    }
}
