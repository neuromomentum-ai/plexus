<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\Config;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;

/** "Run now": one run of the flow's active version asked for on the queue, as manual, credited to who pressed. */
class RunNowEndpointTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;

    private const ORDER = [['name' => 'order', 'type' => 'integer', 'required' => true]];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        // The hook's address is on, so that what it answers for a fence can be set beside what the dashboard answers.
        $app['config']->set('plexus.hooks', ['path' => 'hooks']);
        $app['config']->set('plexus.queue.connection', 'database');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('runPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->fake();
    }

    private function send(string $body, string $slug = 'decide'): TestResponse
    {
        return $this->call('POST', "/plexus/api/flows/{$slug}/runs", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    /** @return array{0: int, 1: ?string} */
    private function said(TestResponse $response): array
    {
        return [$response->getStatusCode(), $response->json('message')];
    }

    /** A done run of the flow started now, with one step that cost this much. */
    private function spentToday(string $cost, string $caller = 'someone'): Run
    {
        $run = $this->queued(['status' => 'done', 'caller' => $caller, 'started_at' => now('UTC')]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => $cost, 'started_at' => now('UTC')]);

        return $run;
    }

    public function test_the_answers_come_in_their_order(): void
    {
        $this->scheduled([], [], 'trigger.chat');
        $plexus = $this->app->make(Plexus::class);
        $reason = 'A deploy is under way.';
        $plexus->unableToQueue(function () use (&$reason) {
            return $reason;
        });
        $this->flow->update(['active_version_id' => null, 'settings' => ['budget' => ['day' => 1, 'month' => 10, 'usd_rate' => 1, 'currency' => 'USD']]]);
        $this->spentToday('1.50');
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $send = fn (string $body) => $this->call('POST', '/plexus/api/flows/decide/runs', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);

        $this->assertSame([404, 'Not found.'], $this->said($this->call('POST', '/plexus/api/flows/nope/runs', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'x')));
        $this->assertSame([415, 'The body must be JSON.'], $this->said($this->call('POST', '/plexus/api/flows/decide/runs', [], [], [], ['CONTENT_TYPE' => 'text/plain'], str_repeat('x', 70000))));
        $this->assertSame([413, 'The body is larger than 65536 bytes.'], $this->said($send('{"input":{"text":"'.str_repeat('x', 65536).'"}}')));
        $this->assertSame([413, 'The body is larger than 65536 bytes.'], $this->said($send(str_repeat('x', 65537))), 'Too long, and no JSON.');
        $this->assertSame([422, 'The body must be a JSON object.'], $this->said($send('[]')));
        $this->assertSame([422, 'input must be a JSON object.'], $this->said($send('{"input":"Hello"}')));
        $body = '{"input":{"text":"Hello"}}';
        $this->assertSame([503, 'A deploy is under way.'], $this->said($send($body)));
        $reason = null;
        $this->assertSame([409, 'The flow has no active version.'], $this->said($send($body)));
        $this->flow->update(['active_version_id' => $this->version->getKey()]);
        $this->assertSame([503, "Nothing can be run from here: this host's queue would play the run inside the request."], $this->said($send($body)));
        config(['plexus.queue.connection' => 'database']);
        $this->withInput($this->flow, self::ORDER);
        $this->assertSame([422, 'The input does not fit what the flow takes.'], $this->said($send($body)));
        $body = '{"input":{"text":"Hello","order":1}}';
        $this->assertSame([503, "The flow's budget is spent."], $this->said($send($body)));
        $this->flow->update(['settings' => []]);
        $this->assertSame([202, null], $this->said($send($body)));

        $this->assertSame(2, Run::query()->count(), 'The spent run, and the last asking alone.');
    }

    // Fails without: "Run now" answering InputDoesNotFit with its 422, the problems under `input.` and no run, where it was a 500
    public function test_an_input_that_does_not_fit_is_422_with_its_problems_under_input_and_counts_against_no_limit(): void
    {
        $this->scheduled([$this->entry()], ['limits' => [['name' => 'each', 'max' => 1, 'per_hours' => 1, 'by' => 'caller']]]);
        $this->withInput($this->flow, self::ORDER);

        $answer = $this->send('{"input":{}}');

        $this->assertSame(422, $answer->getStatusCode());
        $this->assertSame(
            ['message' => 'The input does not fit what the flow takes.', 'problems' => ['input.order' => ['order is required']]],
            $answer->json(),
        );
        $this->assertSame(0, Run::query()->count());
        Queue::assertNothingPushed();

        $this->assertSame(202, $this->send('{"input":{"order":3}}')->getStatusCode(), 'The refused press used none of the one run an hour.');
    }

    // Fails without: an empty PLEXUS_QUEUE_CONNECTION read as the default connection, where "Run now" answered 503.
    public function test_an_empty_queue_connection_asks_for_the_run_on_the_default_connection(): void
    {
        $this->scheduled([$this->entry()]);
        config(['plexus.queue.connection' => '', 'queue.default' => 'database']);

        $answer = $this->send('{"input":{"text":"Hello"}}');

        $this->assertSame(202, $answer->getStatusCode(), (string) $answer->getContent());
        $this->assertSame(['run' => Run::query()->sole()->getKey(), 'status' => 'queued'], $answer->json());
        Queue::assertPushed(RunQueued::class, 1);
    }

    public function test_a_run_is_asked_for_as_manual_credited_to_who_pressed(): void
    {
        $this->scheduled([$this->entry()]);

        $answer = $this->send('{"input":{"text":"Hello"}}')->assertStatus(202);

        $run = Run::query()->sole();
        $this->assertSame(['run' => $run->getKey(), 'status' => 'queued'], $answer->json());
        $this->assertSame(
            ['manual', 'dashboard:ada@example.com', null, null, null, ['text' => 'Hello'], $this->version->getKey()],
            [$run->triggered_by, $run->caller, $run->request_key, $run->tag, $run->thread_id, $run->input, $run->version_id],
        );
        Queue::assertPushedOn(Config::queue(), RunQueued::class);
        Queue::assertPushed(RunQueued::class, 1);

        // Nobody named: the caller says only where it came from.
        $this->app->make(Plexus::class)->actor(fn () => null);
        $this->send('{"input":{"text":"Hello"}}')->assertStatus(202);
        $this->assertSame('dashboard', Run::query()->orderByDesc('id')->first()->caller);

        // A long name is cut so that the caller fits its column.
        $this->app->make(Plexus::class)->actor(fn () => str_repeat('é', 300));
        $this->send('{"input":{"text":"Hello"}}')->assertStatus(202);
        $caller = Run::query()->orderByDesc('id')->first()->caller;
        $this->assertSame(191, mb_strlen($caller));
        $this->assertStringStartsWith('dashboard:éé', $caller);
    }

    public function test_a_json_object_is_the_input_as_sent_and_an_empty_one_is_stored_as_an_empty_list(): void
    {
        $this->scheduled([$this->entry()]);

        $this->send('{"input":{"order":1042,"lines":[{"sku":"a"}]}}')->assertStatus(202);
        $this->assertSameStored(['order' => 1042, 'lines' => [['sku' => 'a']]], Run::query()->orderByDesc('id')->first()->input);

        $this->send('{"input":{}}')->assertStatus(202);
        $this->assertSame([], Run::query()->orderByDesc('id')->first()->input);

        // An object whose keys read as a list is an object still.
        $this->send('{"input":{"0":"a"}}')->assertStatus(202);
        $this->assertSame(3, Run::query()->count());
    }

    public function test_the_bodys_bounds_and_the_inputs_shape(): void
    {
        $this->scheduled([$this->entry()]);
        $nested = fn (int $levels) => '{"input":'.str_repeat('{"a":', $levels).'1'.str_repeat('}', $levels).'}';

        // 65536 bytes exactly is read; 21 bytes of the body's own make the text 65515.
        $this->send('{"input":{"text":"'.str_repeat('x', 65515).'"}}')->assertStatus(202);
        $this->assertSame(1, Run::query()->count());
        $this->assertSame(413, $this->send('{"input":{"text":"'.str_repeat('x', 65516).'"}}')->getStatusCode());

        // The body's levels: the top object, `input`, and what is inside it.
        $this->send($nested(31))->assertStatus(202);
        $this->assertSame([422, 'The body may nest at most 32 levels deep.'], $this->said($this->send($nested(32))));
        $this->assertSame([422, 'A number in the body is not finite.'], $this->said($this->send('{"input":{"n":1e999}}')));

        $this->assertSame(2, Run::query()->count());
        // The last is an object with an input, and a key that no property can have, which the reading to objects refuses.
        foreach (['{"input":[1,2]}', '{"input":null}', '{"input":"Hello"}', '{"input":7}', '{}', '{"text":"Hello"}', '{"\u0000a":1,"input":{}}'] as $body) {
            $answer = $this->send($body);
            $this->assertSame(422, $answer->getStatusCode(), $body);
            $this->assertSame(
                ['message' => 'input must be a JSON object.', 'problems' => ['input' => ['input must be a JSON object.']]],
                $answer->json(),
                $body,
            );
        }
        foreach (['', 'not json', '"text"', '7', '[]', '[{"input":{}}]'] as $body) {
            $this->assertSame([422, 'The body must be a JSON object.'], $this->said($this->send($body)), $body);
        }
        $this->assertSame(2, Run::query()->count(), 'No refusal stored a run.');
    }

    /** What the hook's address answers for the flow in the state it is in, as [status, message, reason]. */
    private function hookSays(string $token): array
    {
        $answer = $this->call('POST', '/hooks/decide', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], '{"text":"Hi"}');

        return [$answer->getStatusCode(), $answer->json('message'), $answer->json('reason')];
    }

    public function test_the_fences_refuse_with_the_hooks_own_words_and_store_nothing(): void
    {
        $this->scheduled([], [], 'trigger.webhook');
        [, $token] = $this->app->make(Tokens::class)->make($this->flow, 'github', 'tests');
        $budget = ['day' => 1, 'month' => 10, 'usd_rate' => 1, 'currency' => 'USD'];
        $breaker = ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10];
        $cases = [
            'rate' => [
                ['limits' => [['name' => 'each', 'max' => 1, 'per_hours' => 1, 'by' => 'caller']]],
                function () {
                    $this->queued(['status' => 'done', 'caller' => 'dashboard:ada@example.com', 'started_at' => now()]);
                    $this->queued(['status' => 'done', 'caller' => 'hook:github', 'started_at' => now()]);
                },
                429, 'Too many runs of this flow were asked for. Try again later.',
            ],
            'budget' => [
                ['budget' => $budget], fn () => $this->spentToday('5'), 503, "The flow's budget is spent.",
            ],
            'resting' => [
                ['breaker' => $breaker], fn () => Cache::put('plexus:breaker:'.$this->flow->getKey(), ['failures' => [], 'until' => now()->addMinutes(10)->getTimestamp()]),
                503, 'The flow is resting after repeated failures of its provider.',
            ],
            'unpriced' => [
                ['budget' => $budget], fn () => config(['plexus.prices' => []]), 503, 'The flow cannot be run: a model it calls has no price.',
            ],
        ];

        foreach ($cases as $reason => [$settings, $setUp, $status, $fixed]) {
            $setUp();
            $rows = Run::query()->count();
            foreach ([[$settings + ['refused' => [$reason => "The flow's own words for {$reason}."]], "The flow's own words for {$reason}."], [$settings, $fixed]] as [$set, $message]) {
                $this->flow->update(['settings' => $set]);
                $own = $this->send('{"input":{"text":"Hi"}}');

                $this->assertSame([$status, $message, $reason], [$own->getStatusCode(), $own->json('message'), $own->json('reason')], $reason);
                $this->assertSame($this->hookSays($token), [$own->getStatusCode(), $own->json('message'), $own->json('reason')], $reason.': what the hook says for the same state.');
                $this->assertSame($rows, Run::query()->count(), $reason);
            }
            $this->flow->update(['settings' => []]);
            DB::table('plexus_steps')->delete();
            Run::query()->delete();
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
        $closed = $this->send('{"input":{"text":"Hi"}}');
        $this->assertSame([503, 'The flow refused the run.', 'closed'], [$closed->getStatusCode(), $closed->json('message'), $closed->json('reason')]);
        $this->assertSame($this->hookSays($token), [$closed->getStatusCode(), $closed->json('message'), $closed->json('reason')]);

        $this->assertSame(0, Run::query()->count());
        Queue::assertNothingPushed();
    }

    // Fails without: the answer of a fence that refused between the look and the asking: its status, its words, its two keys.
    public function test_a_fence_that_refuses_at_the_asking_is_answered_as_at_the_look(): void
    {
        $this->scheduled([$this->entry()]);
        // Lets the look pass and refuses the asking, which asks check() again.
        $fences = new class($this->app->make(Registry::class), $this->app->make(Breaker::class)) extends Fences
        {
            public ?Refusal $refusal = null;

            public int $asked = 0;

            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                return ++$this->asked === 1 ? null : $this->refusal;
            }
        };
        $this->app->instance(Fences::class, $fences);
        $cases = [
            [new Refusal('rate', ''), 429, 'Too many runs of this flow were asked for. Try again later.'],
            [new Refusal('closed', ''), 503, 'The flow refused the run.'],
            [new Refusal('budget', "The flow's own words."), 503, "The flow's own words."],
        ];

        foreach ($cases as [$refusal, $status, $message]) {
            [$fences->refusal, $fences->asked] = [$refusal, 0];
            $answer = $this->send('{"input":{"text":"Hi"}}');

            $this->assertSame(2, $fences->asked, $refusal->reason);
            $this->assertSame([$status, ['message' => $message, 'reason' => $refusal->reason]], [$answer->getStatusCode(), $answer->json()], $refusal->reason);
        }

        $this->assertSame(0, Run::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_the_exception_of_the_queue_is_reported_and_none_of_its_words_are_answered(): void
    {
        Exceptions::fake();
        $this->scheduled([$this->entry()]);
        $this->app->instance(Dispatcher::class, new class($this->app) extends \Illuminate\Bus\Dispatcher
        {
            public function dispatch($command)
            {
                throw new \RuntimeException('Connection refused by queue.internal:6379');
            }
        });

        $answer = $this->send('{"input":{"text":"Hello"}}');

        $this->assertSame([500, 'The run could not be asked for.'], $this->said($answer));
        $this->assertStringNotContainsString('queue.internal', $answer->getContent());
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'queue.internal'));
        $run = Run::query()->sole();
        $this->assertSame(['failed', 'queue'], [$run->status, $run->failure]);
    }

    public function test_a_resolver_that_throws_is_let_out_on_a_write_and_nothing_is_stored(): void
    {
        Exceptions::fake();
        $this->scheduled([$this->entry()]);
        $this->app->make(Plexus::class)->actor(fn () => throw new \RuntimeException('The directory of users is down.'));

        $this->send('{"input":{"text":"Hello"}}')->assertStatus(500);

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The directory of users is down.');
        $this->assertSame(0, Run::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_the_hosts_closure_is_asked_once_a_press_and_one_that_throws_is_let_out(): void
    {
        Exceptions::fake();
        $this->scheduled([$this->entry()]);
        $asked = 0;
        $this->app->make(Plexus::class)->unableToQueue(function () use (&$asked) {
            $asked++;

            return null;
        });

        $this->send('{"input":{"text":"Hello"}}')->assertStatus(202);
        $this->assertSame(1, $asked);

        $this->app->make(Plexus::class)->unableToQueue(fn () => throw new \RuntimeException('The deploy lock is unreadable.'));
        $this->send('{"input":{"text":"Hello"}}')->assertStatus(500);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The deploy lock is unreadable.');
        $this->assertSame(1, Run::query()->count());
    }

    private function sendKeyed(string $key, string $body = '{"input":{"text":"Hello"}}', string $slug = 'decide'): TestResponse
    {
        return $this->call('POST', "/plexus/api/flows/{$slug}/runs", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key], $body);
    }

    public function test_two_presses_with_one_key_ask_for_one_run_and_the_second_is_told_of_the_first(): void
    {
        $this->scheduled([$this->entry()]);

        $first = $this->sendKeyed('9b2f-dialog-1')->assertStatus(202);
        $second = $this->sendKeyed('9b2f-dialog-1')->assertStatus(200);

        $run = Run::query()->sole();
        $this->assertSame(['run' => $run->getKey(), 'status' => 'queued'], $first->json());
        $this->assertSame($first->json(), $second->json());
        $this->assertSame('dashboard:9b2f-dialog-1', $run->request_key);
        Queue::assertPushed(RunQueued::class, 1);

        // Another key is another press.
        $this->sendKeyed('9b2f-dialog-2')->assertStatus(202);
        $this->assertSame(2, Run::query()->count());
    }

    public function test_a_held_run_is_answered_before_the_hosts_reason_the_version_the_queue_or_the_fences(): void
    {
        $this->scheduled([$this->entry()], ['budget' => ['day' => 1, 'month' => 10, 'usd_rate' => 1, 'currency' => 'USD']]);
        $id = $this->sendKeyed('dialog-1')->assertStatus(202)->json('run');

        $this->spentToday('1.50');
        $this->app->make(Plexus::class)->unableToQueue(fn () => 'A deploy is under way.');
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->flow->update(['active_version_id' => null]);

        $this->assertSame([503, 'A deploy is under way.'], $this->said($this->send('{"input":{"text":"Hello"}}')));
        $again = $this->sendKeyed('dialog-1')->assertStatus(200);
        $this->assertSame(['run' => $id, 'status' => 'queued'], $again->json());
        $this->assertSame(2, Run::query()->count(), 'The held run and the spent one.');
    }

    public function test_a_key_that_is_not_one_to_128_visible_characters_sent_once_is_refused_and_nothing_is_queued(): void
    {
        $this->scheduled([$this->entry()]);
        $message = '{"message":"Idempotency-Key must be 1 to 128 visible ASCII characters with no space, sent once."}';

        foreach ([str_repeat('k', 129), '', 'a b'] as $bad) {
            $answer = $this->sendKeyed($bad);
            $this->assertSame([422, $message], [$answer->getStatusCode(), $answer->getContent()], json_encode($bad));
        }

        $request = Request::create('/plexus/api/flows/decide/runs', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{"input":{"text":"Hello"}}');
        $request->headers->set('Idempotency-Key', ['one', 'two']);
        $twice = TestResponse::fromBaseResponse($this->app->make(Kernel::class)->handle($request));
        $this->assertSame([422, $message], [$twice->getStatusCode(), $twice->getContent()], 'Two headers.');

        $this->assertSame(0, Run::query()->count());
        Queue::assertNothingPushed();

        $this->sendKeyed(str_repeat('k', 128))->assertStatus(202);
        $this->assertSame('dashboard:'.str_repeat('k', 128), Run::query()->sole()->request_key);
    }

    public function test_a_holder_that_throws_is_reported_and_answered_500_and_nothing_is_stored(): void
    {
        Exceptions::fake();
        $this->scheduled([$this->entry()]);
        $this->app->bind(QueuedRuns::class, fn () => new class extends QueuedRuns
        {
            public function holder(Flow $flow, string $key): ?Run
            {
                throw new \RuntimeException('The runs table is unreadable at db.internal:5432');
            }
        });

        $answer = $this->sendKeyed('9b2f-dialog-holder');

        $this->assertSame([500, 'The run could not be asked for.'], $this->said($answer));
        $this->assertStringNotContainsString('db.internal', $answer->getContent());
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'db.internal'));
        $this->assertSame(0, Run::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_press_with_no_key_is_asked_for_each_time_with_no_key_stored(): void
    {
        $this->scheduled([$this->entry()]);

        $this->send('{"input":{"text":"Hello"}}')->assertStatus(202);
        $this->send('{"input":{"text":"Hello"}}')->assertStatus(202);

        $this->assertSame([null, null], Run::query()->pluck('request_key')->all());
        Queue::assertPushed(RunQueued::class, 2);
    }

    public function test_a_hook_key_with_the_same_text_does_not_collide_with_the_dashboards(): void
    {
        $this->scheduled([$this->entry()]);
        $this->queued(['request_key' => 'hook:1:order-7']);
        $this->queued(['request_key' => 'order-7']);

        $this->sendKeyed('order-7')->assertStatus(202);
        $this->sendKeyed('1:order-7')->assertStatus(202);

        $this->assertSame(['hook:1:order-7', 'order-7', 'dashboard:order-7', 'dashboard:1:order-7'], Run::query()->orderBy('id')->pluck('request_key')->all());
    }

    public function test_two_presses_at_once_with_one_key_leave_one_row_which_the_unique_index_holds(): void
    {
        $this->scheduled([$this->entry()]);
        $other = null;
        $lookings = 0;
        // The first look is RunNow's own, the second is the queue's inside ask(): the other press stores its row after
        // both, so that only the unique index under createOrFirst can hold the key.
        DB::listen(function (QueryExecuted $query) use (&$other, &$lookings) {
            $sql = strtolower($query->sql);
            if ($other !== null || ! str_starts_with($sql, 'select') || ! str_contains($sql, 'plexus_runs') || ! str_contains($sql, 'request_key')) {
                return;
            }
            if (++$lookings < 2) {
                return;
            }
            $other = $this->queued(['request_key' => 'dashboard:dialog-1', 'caller' => 'dashboard:other']);
        });

        $answer = $this->sendKeyed('dialog-1');

        $this->assertNotNull($other, 'The other press stored its row.');
        $this->assertSame(1, Run::query()->count());
        $this->assertSame([200, ['run' => $other->getKey(), 'status' => 'queued']], [$answer->getStatusCode(), $answer->json()]);
        Queue::assertNothingPushed();
    }

    // Fails without: the four fields under `input.fields` taken as sent and held by the run.
    public function test_run_now_starts_a_mail_triggers_flow_with_the_four_fields(): void
    {
        $this->listeningToMail();
        $input = ['mailbox' => 'support', 'fields' => ['from' => 'ann@example.com', 'to' => 'support@example.com', 'subject' => 'Invoice 1042 is wrong', 'text' => 'Hello']];

        $this->send(json_encode(['input' => $input]), 'mailed')->assertStatus(202);

        $this->assertSameStored($input, Run::query()->sole()->input);
    }

    // Fails without: none of a mail's four fields required of a run asked for by hand.
    public function test_a_mail_triggers_run_now_requires_none_of_the_four(): void
    {
        $this->listeningToMail();

        $this->send('{"input":{"mailbox":"support"}}', 'mailed')->assertStatus(202);

        $this->assertSame(1, Run::query()->count());
    }
}
