<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server\Middleware\AddAuthorizationFramingHeaders;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Http\Controllers\HookController;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A request that records the argument of each call of getContent(): what the package read of a body, and how. */
class CountingRequest extends Request
{
    /** @var list<bool> */
    public static array $reads = [];

    /** The resource the last call that asked for one was given: how far it was read is what the package took. */
    public static mixed $resource = null;

    public function getContent(bool $asResource = false): mixed
    {
        self::$reads[] = $asResource;
        $content = parent::getContent($asResource);
        if ($asResource) {
            self::$resource = $content;
        }

        return $content;
    }
}

class HookRefusalsTest extends TestCase
{
    use HookedFlow;
    use RefreshDatabase;
    use TakesInput;

    private const UNAUTHENTICATED = [401, '{"message":"Unauthenticated."}', 'Bearer', 'no-store, private', 'application/json', []];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /**
     * The answer of one call and the statements made during it, each as its SQL and its bindings.
     *
     * @return array{0: TestResponse, 1: list<array{0: string, 1: array}>}
     */
    private function asked(Closure $call): array
    {
        $statements = [];
        $listening = true;
        DB::listen(function ($query) use (&$statements, &$listening) {
            if ($listening) {
                $statements[] = [$query->sql, $query->bindings];
            }
        });

        try {
            $answer = $call();
        } finally {
            $listening = false;
        }

        return [$answer, $statements];
    }

    /** What a refusal is, whole: status, body and the headers that matter. */
    private function whole(TestResponse $answer): array
    {
        return [$answer->getStatusCode(), $answer->getContent(), $answer->headers->get('WWW-Authenticate'), $answer->headers->get('Cache-Control'), $answer->headers->get('Content-Type'), $answer->headers->getCookies()];
    }

    public function test_an_unknown_flow_a_wrong_token_and_another_flows_token_read_alike()
    {
        $this->hooked();
        [$row, $token] = $this->token();
        $other = $this->hooked([], 'trigger.webhook', 'other');
        [$others] = $this->token('github', $other);
        $never = 'plx_'.str_repeat('a', 40);

        $calls = [
            'no flow, no header' => ['nothing-here', null],
            'a flow, no header' => ['decide', null],
            'no flow, a token never made' => ['nothing-here', $never],
            'a flow, a token never made' => ['decide', $never],
            'a flow, another flow\'s token' => ['other', $token],
            'no flow, a real token' => ['nothing-here', $token],
            'the slug in another case' => ['DECIDE', $token],
        ];
        $seen = [];
        foreach ($calls as $case => [$slug, $bearer]) {
            [$answer, $statements] = $this->asked(fn () => $this->hook($slug, $bearer));
            $seen[$case] = $this->whole($answer);
            // Before the caller is known the slug reaches no statement, and with a token of the right shape there is one.
            $this->assertCount($bearer === null ? 0 : 1, $statements, $case);
            foreach ($statements as [$sql, $bindings]) {
                $this->assertStringStartsWith('select', strtolower($sql), $case);
                $this->assertStringContainsString('plexus_hook_tokens', $sql, $case);
                $this->assertNotContains($slug, $bindings, $case);
                $this->assertNotContains($bearer, $bindings, $case);
            }
        }

        $this->assertSame([self::UNAUTHENTICATED], array_values(array_unique($seen, SORT_REGULAR)));
        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
        $this->assertSame([null, null], [$row->fresh()->last_used_at, $others->fresh()->last_used_at], 'A token sent to another flow\'s address was not used.');
    }

    // Fails without: the MCP package's provider among the tests' providers, whose global middlewares a hook passes.
    public function test_a_hook_is_asked_through_the_mcp_packages_middlewares(): void
    {
        $kernel = $this->app->make(Kernel::class);

        $this->assertTrue($kernel->hasMiddleware(AddWwwAuthenticateHeader::class));
        $this->assertTrue($kernel->hasMiddleware(AddAuthorizationFramingHeaders::class));
    }

    public function test_a_header_out_of_shape_is_the_same_401_and_makes_no_statement()
    {
        $this->hooked();
        [, $token] = $this->token();

        $headers = [
            'Bearer', 'Bearer ', 'Bearer '.$token.' ', 'Basic '.$token, 'Token '.$token, $token, 'Bearer plx_short',
            'Bearer '.$token.', Bearer '.$token, 'Basic dXNlcjpwYXNz Bearer '.$token, str_repeat('x', 100000), 'Bearer '.$token."\n", 'Bearer'."\t".$token,
            'Bearer '.$token.'x', 'Bearer '.substr($token, 0, -1),
        ];
        foreach ($headers as $header) {
            [$answer, $statements] = $this->asked(fn () => $this->hook('decide', null, '{"text":"Hi"}', ['HTTP_AUTHORIZATION' => $header]));

            $this->assertSame(self::UNAUTHENTICATED, $this->whole($answer), substr($header, 0, 40));
            $this->assertSame([], $statements, substr($header, 0, 40));
        }
    }

    public function test_a_scheme_in_any_case_and_more_than_one_blank_are_let_in()
    {
        $this->hooked();
        [, $token] = $this->token();

        foreach (['bearer '.$token, 'BEARER '.$token, 'Bearer  '.$token] as $header) {
            $answer = $this->hook('decide', null, '{"text":"Hi"}', ['HTTP_AUTHORIZATION' => $header]);

            $this->assertNotSame(401, $answer->getStatusCode(), $header);
        }
    }

    public function test_a_token_in_the_address_or_the_body_is_no_token()
    {
        $this->hooked();
        [, $token] = $this->token();

        $inAddress = $this->call('POST', '/hooks/decide?token='.$token, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html'], '{"text":"Hi"}');
        $inBody = $this->hook('decide', null, json_encode(['token' => $token, 'authorization' => 'Bearer '.$token]));

        $this->assertSame(self::UNAUTHENTICATED, $this->whole($inAddress));
        $this->assertSame(self::UNAUTHENTICATED, $this->whole($inBody));
    }

    public function test_a_revoked_token_is_the_401_from_the_next_call_on_and_a_flow_deleted_takes_its_tokens_way_in_with_it()
    {
        $this->hooked();
        [$row, $token] = $this->token();
        [, $second] = $this->token('stripe');

        $this->assertNotSame(401, $this->hook('decide', $token)->getStatusCode());
        $row->delete();
        $this->assertSame(self::UNAUTHENTICATED, $this->whole($this->hook('decide', $token)));
        $this->assertNotSame(401, $this->hook('decide', $second)->getStatusCode());

        $this->flow->delete();
        $this->assertSame(0, HookToken::count());
        $this->assertSame(self::UNAUTHENTICATED, $this->whole($this->hook('decide', $second)));
    }

    public function test_the_token_is_marked_as_used_when_its_caller_is_known()
    {
        $this->hooked();
        [$row, $token] = $this->token();
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $this->hook('decide', 'plx_'.str_repeat('b', 40));
        $this->hook('nothing-here', $token);
        $this->assertNull($row->fresh()->last_used_at, 'A 401 marks nothing.');

        $this->hook('decide', $token);
        $this->assertEquals($now, $row->fresh()->last_used_at);

        $this->travelTo($now->copy()->addSeconds(30));
        [, $statements] = $this->asked(fn () => $this->hook('decide', $token));
        $updates = array_filter($statements, fn (array $statement) => str_starts_with(strtolower($statement[0]), 'update') && str_contains($statement[0], 'plexus_hook_tokens'));
        $this->assertSame([], array_values($updates), 'Sent again within the minute, it writes nothing.');
        $this->assertEquals($now, $row->fresh()->last_used_at);

        $this->travelTo($now->copy()->addSeconds(61));
        $this->hook('decide', $token);
        $this->assertEquals($now->copy()->addSeconds(61), $row->fresh()->last_used_at);
    }

    private function refusal(int $status, string $message): array
    {
        return [$status, json_encode(['message' => $message]), null, 'no-store, private', 'application/json', []];
    }

    /** A sound JSON object of exactly this many bytes. */
    private function objectOf(int $bytes): string
    {
        return '{"text":"'.str_repeat('a', $bytes - 11).'"}';
    }

    /**
     * A call made through the application's HTTP kernel with a request that counts its reads of the body.
     *
     * @return array{0: TestResponse, 1: list<bool>}
     */
    private function counted(string $type, ?string $token, string $body, array $server = []): array
    {
        $server += ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'text/html'] + ($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        CountingRequest::$reads = [];
        CountingRequest::$resource = null;

        $response = $this->app->make(Kernel::class)->handle(CountingRequest::create('/hooks/decide', 'POST', [], [], [], $server, $body));

        return [TestResponse::fromBaseResponse($response), CountingRequest::$reads];
    }

    public function test_the_package_reads_no_byte_of_a_body_before_the_caller_is_known_and_never_more_than_the_limit_and_one()
    {
        $this->hooked();
        [, $token] = $this->token();
        $never = 'plx_'.str_repeat('a', 40);

        // A stranger's body, however big or long it says it is, is read by nobody.
        foreach ([null, $never] as $bearer) {
            foreach ([['{'.str_repeat('{', 1000000), []], ['{"a":1}', ['CONTENT_LENGTH' => '5000000']]] as [$body, $server]) {
                [$answer, $reads] = $this->counted('text/plain', $bearer, $body, $server);

                $this->assertSame(self::UNAUTHENTICATED, $this->whole($answer));
                $this->assertSame([], $reads);
            }
        }

        // The caller known and a short body: read once, by a bound, as a resource.
        [$answer, $reads] = $this->counted('text/plain', $token, '{"text":"Hi"}');
        $this->assertSame($this->refusal(415, 'The body must be JSON.'), $this->whole($answer));
        $this->assertSame([true], $reads);

        // A header that names more than the limit: refused with nothing read.
        [$answer, $reads] = $this->counted('text/plain', $token, '{"text":"Hi"}', ['CONTENT_LENGTH' => '70000']);
        $this->assertSame($this->refusal(413, 'The body is larger than 65536 bytes.'), $this->whole($answer));
        $this->assertSame([], $reads);

        // No header and a body of 70 000 bytes: the resource is read to one byte past the limit and no further.
        [$answer, $reads] = $this->counted('text/plain', $token, str_repeat('a', 70000));
        $this->assertSame($this->refusal(413, 'The body is larger than 65536 bytes.'), $this->whole($answer));
        $this->assertSame([true], $reads);
        $this->assertIsResource(CountingRequest::$resource);
        $this->assertLessThanOrEqual(65537, ftell(CountingRequest::$resource));
    }

    public function test_the_claim_that_no_body_is_read_for_a_stranger_is_the_packages_alone()
    {
        $this->hooked();

        // Sent as JSON, the framework's own TrimStrings reads and decodes the body before any route is chosen, for every
        // address of the host: the package can hold its own reads, and no more. The answer is the same all the same.
        [$answer, $reads] = $this->counted('application/json', null, '{"a":1}');

        $this->assertSame(self::UNAUTHENTICATED, $this->whole($answer));
        $this->assertNotSame([], $reads);
    }

    public function test_a_body_longer_than_the_limit_is_413_by_the_header_or_by_what_was_read()
    {
        $this->hooked();
        [$row, $token] = $this->token();
        $refused = $this->refusal(413, 'The body is larger than 65536 bytes.');

        $this->assertSame($refused, $this->whole($this->hook('decide', $token, $this->objectOf(65537))), 'No header, one byte more.');
        $this->assertSame($refused, $this->whole($this->hook('decide', $token, $this->objectOf(65537), ['CONTENT_LENGTH' => '65537'])), 'An honest header.');
        $this->assertSame($refused, $this->whole($this->hook('decide', $token, '{"text":"Hi"}', ['CONTENT_LENGTH' => '70000'])), 'Refused by the header.');
        $this->assertSame($refused, $this->whole($this->hook('decide', $token, $this->objectOf(70000), ['CONTENT_LENGTH' => '10'])), 'Refused by what was read.');
        $this->assertSame($refused, $this->whole($this->hook('decide', $token, '{"text":"Hi"}', ['CONTENT_LENGTH' => '8000000'])), 'A header of megabytes.');
        // The host's own ValidatePostSize answers first for a length over post_max_size (8M here), so a header of any
        // size is put to the controller as it is.
        foreach (['9999999999999999999999', '0000009999999999999999'] as $length) {
            $request = Request::create('/hooks/decide', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => $length, 'HTTP_AUTHORIZATION' => 'Bearer '.$token], '{"text":"Hi"}');

            $this->assertSame($refused, $this->whole(TestResponse::fromBaseResponse(app(HookController::class)($request, 'decide'))), $length);
        }
        $this->assertNotNull($row->fresh()->last_used_at, 'A token whose call is a 413 is used all the same.');

        // Not refused here: exactly the limit, and a header that says nothing a length is.
        $this->assertNotSame(413, $this->hook('decide', $token, $this->objectOf(65536))->getStatusCode());
        foreach (['-1', '', '0000000000000000010'] as $length) {
            $this->assertNotSame(413, $this->hook('decide', $token, '{"text":"Hi"}', ['CONTENT_LENGTH' => $length])->getStatusCode(), $length);
        }
        // `abc` is compared as a string to post_max_size by the host's own middleware, which refuses it as too long:
        // put to the controller alone, it is no length at all.
        $request = Request::create('/hooks/decide', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => 'abc', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], '{"text":"Hi"}');
        $this->assertNotSame(413, app(HookController::class)($request, 'decide')->getStatusCode());
    }

    public function test_the_limit_is_the_one_configured()
    {
        $this->hooked();
        [, $token] = $this->token();
        config(['plexus.hooks' => ['path' => 'hooks', 'max_bytes' => 10]]);

        $this->assertSame($this->refusal(413, 'The body is larger than 10 bytes.'), $this->whole($this->hook('decide', $token, '{"text":"Hi"}')));
        $this->assertNotSame(413, $this->hook('decide', $token, '{"a":1234}')->getStatusCode());
        $this->assertSame(413, $this->hook('decide', $token, '{"a":12345}')->getStatusCode());
    }

    public function test_a_body_not_sent_as_json_is_415()
    {
        $this->hooked();
        [, $token] = $this->token();

        foreach (['text/plain', 'application/x-www-form-urlencoded', ''] as $type) {
            $answer = $this->hook('decide', $token, '{"text":"Hi"}', ['CONTENT_TYPE' => $type]);

            $this->assertSame($this->refusal(415, 'The body must be JSON.'), $this->whole($answer), var_export($type, true));
        }

        $this->assertNotSame(415, $this->hook('decide', $token, '{"text":"Hi"}', ['CONTENT_TYPE' => 'application/vnd.api+json; charset=utf-8'])->getStatusCode());
    }

    public function test_a_body_that_is_not_a_json_object_is_422()
    {
        $this->hooked();
        [, $token] = $this->token();

        foreach (['[]', '[1,2]', '"text"', '5', 'null', 'true', '', '{"a":', "\xff\xfe{}", "{\"a\":\"\xff\"}", ' []', "\n\t[{}]", ' "x"', ' 1', ' null'] as $body) {
            $answer = $this->hook('decide', $token, $body);

            $this->assertSame($this->refusal(422, 'The body must be a JSON object.'), $this->whole($answer), bin2hex($body));
        }

        $this->assertNotSame(422, $this->hook('decide', $token, '{}')->getStatusCode());
    }

    public function test_an_object_is_told_by_the_first_byte_that_is_no_json_blank_and_a_key_that_is_a_nul_is_one()
    {
        $this->hooked();
        [, $token] = $this->token();

        // A key that begins with a NUL cannot be a property of an object, and is an object all the same.
        foreach (['{"\u0000a":1}', '{}', ' {}', " \n {}", "\r\t{\"a\":1}"] as $body) {
            $answer = $this->hook('decide', $token, $body);

            $this->assertSame(202, $answer->getStatusCode(), $body);
        }
    }

    public function test_a_body_nested_deeper_than_32_levels_is_422_with_its_own_sentence()
    {
        $this->hooked();
        [, $token] = $this->token();
        $objects = fn (int $levels) => str_repeat('{"a":', $levels - 1).'{}'.str_repeat('}', $levels - 1);
        $lists = fn (int $levels) => '{"a":'.str_repeat('[', $levels - 1).str_repeat(']', $levels - 1).'}';

        foreach ([$objects(33), $lists(33), $objects(60)] as $body) {
            $this->assertSame($this->refusal(422, 'The body may nest at most 32 levels deep.'), $this->whole($this->hook('decide', $token, $body)));
        }
        foreach ([$objects(32), $lists(32)] as $body) {
            $this->assertNotSame(422, $this->hook('decide', $token, $body)->getStatusCode());
        }
    }

    public function test_a_number_that_is_not_finite_is_422()
    {
        $this->hooked();
        [, $token] = $this->token();

        foreach (['{"n":1e999}', '{"a":{"b":[-1e999]}}'] as $body) {
            $this->assertSame($this->refusal(422, 'A number in the body is not finite.'), $this->whole($this->hook('decide', $token, $body)), $body);
        }
    }

    public function test_a_flow_whose_active_version_starts_elsewhere_answers_409_and_starts_nothing()
    {
        Event::fake([RunEnded::class]);
        foreach (['trigger.chat' => 'chatty', 'trigger.manual' => 'manual', 'trigger.schedule' => 'scheduled'] as $trigger => $slug) {
            $flow = $this->hooked([], $trigger, $slug);
            [, $token] = $this->token('github', $flow);
            $before = $flow->fresh()->getAttributes();

            $answer = $this->hook($slug, $token);

            $this->assertSame($this->refusal(409, "The flow's active version does not start at a webhook trigger."), $this->whole($answer), $trigger);
            $this->assertSame($before, $flow->fresh()->getAttributes(), $trigger);
        }

        $flow = $this->hooked([], 'trigger.webhook', 'asleep');
        [, $token] = $this->token('github', $flow);
        $flow->update(['active_version_id' => null]);

        $this->assertSame($this->refusal(409, 'The flow has no active version.'), $this->whole($this->hook('asleep', $token)));
        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the hook answering InputDoesNotFit with its 422 and the problems, where the catch of \Throwable made it a 500
    public function test_an_input_that_does_not_fit_the_flows_list_is_422_with_its_problems_and_stores_nothing()
    {
        $flow = $this->hooked();
        [, $token] = $this->token();
        $this->withInput($flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);

        $answer = $this->hook('decide', $token, '{}');

        $this->assertSame(422, $answer->getStatusCode());
        $this->assertSame(
            ['message' => 'The input does not fit what the flow takes.', 'problems' => ['order' => ['order is required']]],
            $answer->json(),
        );
        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();

        $this->assertSame(202, $this->hook('decide', $token, '{"order":3}')->getStatusCode());
    }

    public function test_a_queue_that_would_play_the_run_inside_the_request_is_503_and_asks_nothing()
    {
        $this->hooked();
        [, $token] = $this->token();
        $fake = $this->fake($this->answer('Hello'));
        config(['queue.connections.nothing' => ['driver' => 'null']]);

        foreach ([['plexus.queue.connection' => null, 'queue.default' => 'sync'], ['plexus.queue.connection' => 'nothing'], ['plexus.queue.connection' => 'not-configured']] as $set) {
            config($set);

            $answer = $this->hook('decide', $token);

            $this->assertSame($this->refusal(503, "Nothing was started: this host's queue would play the run inside the request."), $this->whole($answer), json_encode($set));
        }

        $this->assertSame(0, Run::count());
        $this->assertSame([], $fake->specs);
        Queue::assertNothingPushed();
    }

    // Fails without: the hook asking whether a worker plays RunQueued, the job it hands over, on the connection a host's queue route names.
    public function test_a_queue_route_that_would_play_the_run_inside_the_request_is_503()
    {
        if (! method_exists(QueueManager::class, 'route')) {
            $this->markTestSkipped('Queue routes are Laravel 13\'s.');
        }
        $this->hooked();
        [, $token] = $this->token();
        config(['plexus.queue.connection' => null, 'queue.default' => 'database']);
        Queue::route(RunQueued::class, connection: 'sync');

        $answer = $this->hook('decide', $token);

        $this->assertSame($this->refusal(503, "Nothing was started: this host's queue would play the run inside the request."), $this->whole($answer));
        $this->assertSame(0, Run::count());
    }

    // Fails without: an empty PLEXUS_QUEUE_CONNECTION read as the default connection, where the address answered 503.
    public function test_an_empty_queue_connection_starts_the_run_on_the_default_connection()
    {
        $this->hooked();
        [, $token] = $this->token();
        config(['plexus.queue.connection' => '', 'queue.default' => 'database']);

        $answer = $this->hook('decide', $token);

        $this->assertSame(202, $answer->getStatusCode(), $answer->getContent());
        $this->assertSame('{"run":'.Run::sole()->getKey().',"status":"queued"}', $answer->getContent());
        Queue::assertPushed(RunQueued::class, 1);
    }

    public function test_the_refusals_before_the_key_come_in_the_designs_order()
    {
        $chat = $this->hooked([], 'trigger.chat', 'chatty');
        [, $chatToken] = $this->token('github', $chat);
        $webhook = $this->hooked([], 'trigger.webhook', 'hooked');
        [, $webhookToken] = $this->token('github', $webhook);
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $list = '['.str_repeat('1,', 32767).'1]';
        $this->assertSame(65537, strlen($list));

        $this->assertSame(413, $this->hook('chatty', $chatToken, $list, ['CONTENT_TYPE' => 'text/plain'])->getStatusCode());
        $this->assertSame(415, $this->hook('chatty', $chatToken, '[1,1,1]', ['CONTENT_TYPE' => 'text/plain'])->getStatusCode());
        $this->assertSame(422, $this->hook('chatty', $chatToken, '[1,1,1]')->getStatusCode());
        $this->assertSame(409, $this->hook('chatty', $chatToken, '{"a":1}')->getStatusCode());
        $this->assertSame(503, $this->hook('hooked', $webhookToken, '{"a":1}')->getStatusCode());
        $this->assertSame(0, Run::count());
    }

    public function test_nothing_sent_is_echoed_by_any_refusal()
    {
        $marker = 'ECHO-7f3a';
        $chat = $this->hooked([], 'trigger.chat', 'chatty');
        [, $chatToken] = $this->token('github', $chat);
        $webhook = $this->hooked([], 'trigger.webhook', 'hooked');
        [, $webhookToken] = $this->token('github', $webhook);
        $server = ['HTTP_IDEMPOTENCY_KEY' => $marker, 'HTTP_X_ANYTHING' => $marker];
        $query = '?x='.$marker;
        $text = fn (int $filler) => '{"a":"'.$marker.str_repeat('a', $filler).'"}';

        $answers = [
            'no token' => $this->hook('hooked'.$query, null, $text(0), $server),
            'a wrong token' => $this->hook('hooked'.$query, 'plx_'.str_repeat('a', 40), $text(0), $server),
            '413' => $this->hook('hooked'.$query, $webhookToken, $text(70000), $server),
            '415' => $this->hook('hooked'.$query, $webhookToken, $text(0), $server + ['CONTENT_TYPE' => 'text/plain']),
            '422 object' => $this->hook('hooked'.$query, $webhookToken, '["'.$marker.'"]', $server),
            '422 depth' => $this->hook('hooked'.$query, $webhookToken, str_repeat('{"'.$marker.'":', 40).'1'.str_repeat('}', 40), $server),
            '422 finite' => $this->hook('hooked'.$query, $webhookToken, '{"'.$marker.'":1e999}', $server),
            '409' => $this->hook('chatty'.$query, $chatToken, $text(0), $server),
        ];
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $answers['503'] = $this->hook('hooked'.$query, $webhookToken, $text(0), $server);

        foreach ($answers as $case => $answer) {
            $this->assertNotSame(200, $answer->getStatusCode(), $case);
            $this->assertStringNotContainsString($marker, (string) $answer->getContent(), $case);
            $this->assertStringNotContainsString($marker, (string) $answer->headers, $case);
        }
    }

    public function test_something_thrown_on_the_way_is_one_reported_500_that_says_nothing_of_it()
    {
        Exceptions::fake();
        config(['app.debug' => true]);
        $this->hooked();
        [, $token] = $this->token();
        $listening = true;
        DB::listen(function ($query) use (&$listening) {
            if ($listening && ! str_contains($query->sql, 'plexus_hook_tokens') && str_contains($query->sql, 'plexus_flows')) {
                throw new \RuntimeException('The database is down at db-7.');
            }
        });

        $answer = $this->hook('decide', $token);
        $listening = false;

        $this->assertSame($this->refusal(500, 'The run could not be asked for.'), $this->whole($answer));
        $this->assertStringNotContainsString('db-7', (string) $answer->getContent());
        $this->assertStringNotContainsString($token, (string) $answer->getContent());
        Exceptions::assertReported(\RuntimeException::class);
    }
}
