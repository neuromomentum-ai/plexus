<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Composer\InstalledVersions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Mcp\Server\Registrar;
use NeuroMomentum\Plexus\Http\Middleware\AgentToken as KnowsTheToken;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Offers\Offer;
use NeuroMomentum\Plexus\Offers\Schema;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Tests\Support\OfferedFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutAgentTokensMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Who reaches the outside agents' address, and which tools a token is shown there. */
class OffersAddressTest extends TestCase
{
    use OfferedFlow {
        defineEnvironment as private offersEnvironment;
    }
    use RefreshDatabase;
    use WithoutAgentTokensMigration;

    /** A host that turned the discovery of laravel/mcp's provider off. */
    protected function getPackageProviders($app)
    {
        return array_values(array_diff(parent::getPackageProviders($app), [McpServiceProvider::class]));
    }

    protected function defineEnvironment($app)
    {
        $this->offersEnvironment($app);

        match ($this->name()) {
            'test_the_routes_stand_behind_the_hosts_middleware_and_can_be_cached' => $app['config']->set(
                'plexus.mcp',
                ['path' => 'mcp', 'domain' => 'agents.example.test', 'middleware' => 'throttle:60,1'],
            ),
            'test_with_no_path_named_there_is_no_address' => $app['config']->set('plexus.mcp', ['path' => null]),
            default => null,
        };
    }

    /** @return list<string> the names of the tools a token is shown */
    private function names(string $token): array
    {
        return array_column($this->mcp('tools/list', [], $token)->assertOk()->json('result.tools'), 'name');
    }

    // Fails without: the middleware that knows an outside agent's token, on every method of the address.
    public function test_no_token_a_hooks_token_and_a_deleted_one_are_refused(): void
    {
        $flow = $this->offered();
        [, $hook] = $this->hookToken('github', $flow);
        [$row, $deleted] = $this->agentToken();
        $this->app->make(Tokens::class)->delete($row->getKey());

        $refused = ['none' => null, 'of a hook' => $hook, 'deleted' => $deleted, 'no shape' => 'plx_1'];
        foreach ($refused as $which => $token) {
            $answer = $this->mcp('tools/call', ['name' => 'news', 'arguments' => (object) []], $token);

            $this->assertSame(401, $answer->getStatusCode(), $which);
            $this->assertSame('{"message":"Unauthenticated."}', $answer->getContent(), $which);
            $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'), $which);
            $this->assertStringStartsWith('Bearer', $answer->headers->get('WWW-Authenticate'), $which);
        }
        foreach (['GET', 'DELETE'] as $method) {
            $this->call($method, '/mcp')->assertStatus(401);
        }
        $this->assertSame(0, Run::count());
    }

    // Fails without: the write of a token's last use, and the package's own answer to the methods it does not serve.
    public function test_a_known_token_is_noted_as_used_and_only_a_post_is_served(): void
    {
        $this->travelTo('2026-12-31 08:00:00');
        [$row, $token] = $this->agentToken();

        $this->call('GET', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token])->assertStatus(405);
        $this->assertSame('2026-12-31 08:00:00', $row->fresh()->last_used_at->format('Y-m-d H:i:s'));
    }

    // Fails without: a known token's body held to the length, the kind and the shape a webhook's is.
    public function test_a_body_is_held_to_what_a_webhooks_is_once_the_token_is_known(): void
    {
        [, $token] = $this->agentToken();
        $ping = fn (string $more) => '{"jsonrpc":"2.0","id":7,"method":"ping"'.$more.'}';
        $long = $ping(',"x":"'.str_repeat('x', 65536 - strlen($ping(',"x":""'))).'"');
        $deep = $ping(',"x":'.str_repeat('{"a":', 32).'1'.str_repeat('}', 32));

        $this->sent($long, $token)->assertOk()->assertJsonPath('id', 7);
        $this->sent($long.' ', null)->assertStatus(401);
        $refused = [
            [413, 'The body is larger than 65536 bytes.', $long.' ', []],
            [413, 'The body is larger than 65536 bytes.', $ping(''), ['HTTP_CONTENT_LENGTH' => '65537']],
            [415, 'The body must be JSON.', $ping(''), ['CONTENT_TYPE' => 'text/plain']],
            [422, 'The body may nest at most 32 levels deep.', $deep, []],
            [422, 'A number in the body is not finite.', $ping(',"x":1e999'), []],
            [422, 'The body must be a JSON object.', '['.$ping('').']', []],
        ];
        foreach ($refused as [$status, $message, $content, $server]) {
            $answer = $this->sent($content, $token, $server);

            $this->assertSame([$status, ['message' => $message]], [$answer->getStatusCode(), $answer->json()]);
            $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'), $message);
        }
    }

    // Fails without: the server's own name, version and instructions.
    public function test_the_server_says_who_it_is(): void
    {
        [, $token] = $this->agentToken();
        $client = ['name' => 'x', 'version' => '1'];
        $hello = ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => $client];

        $said = $this->mcp('initialize', $hello, $token)->assertOk()->json('result');

        $version = InstalledVersions::getPrettyVersion('neuromomentum/plexus');
        $this->assertSame(['name' => 'Plexus', 'version' => $version], $said['serverInfo']);
        $this->assertSame(
            'The flows this application offers as tools. A call starts a run and gives what it returned.',
            $said['instructions'],
        );
    }

    // Fails without: a tool of each offered flow, made of its offer and of what its active version takes.
    public function test_the_list_holds_the_offered_flow_with_what_it_takes_and_run_result(): void
    {
        $this->offered('news', ['type' => 'trigger.chat', 'config' => ['input' => [
            ['name' => 'tone', 'type' => 'string', 'one_of' => ['dry', 'warm']],
        ]]]);
        [, $token] = $this->agentToken();

        [$news, $result] = $this->mcp('tools/list', [], $token)->assertOk()->json('result.tools');

        $this->assertSame(['news', 'news', 'Tells the news.'], [$news['name'], $news['title'], $news['description']]);
        $this->assertEquals([
            'type' => 'object',
            'properties' => ['text' => ['type' => 'string'], 'tone' => ['type' => 'string', 'enum' => ['dry', 'warm']]],
            'required' => ['text'],
        ], $news['inputSchema']);
        $this->assertSame([
            'run_result',
            'Gives what a run started through this address returned, or its status while it is still under way. '
                ."Takes the run's number.",
        ], [$result['title'], $result['description']]);
        $this->assertEquals(
            ['type' => 'object', 'properties' => ['run' => ['type' => 'integer']], 'required' => ['run']],
            $result['inputSchema'],
        );
    }

    // Fails without: the token's list of flows, the active version and the offer, each asked before a flow is shown.
    public function test_a_token_is_shown_only_the_flows_it_may_call_that_can_be_called(): void
    {
        $news = $this->offered('news');
        $this->offered('weather');
        $this->offered('asleep')->update(['active_version_id' => null]);
        $this->offered('kept')->update(['settings' => []]);
        [, $every] = $this->agentToken('every');
        [, $one] = $this->agentToken('one', [$news]);

        $this->assertSame(['news', 'weather', 'run_result'], $this->names($every));
        $this->assertSame(['news', 'run_result'], $this->names($one));
    }

    // Fails without: a page longer than the fifteen tools laravel/mcp gives by itself, its versions read at once.
    public function test_more_than_fifteen_flows_come_in_one_page(): void
    {
        for ($flow = 1; $flow <= 16; $flow++) {
            $this->offered("flow_{$flow}");
        }
        [, $token] = $this->agentToken();

        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            $reads += (int) str_contains($query->sql, 'plexus_versions');
        });

        $said = $this->mcp('tools/list', [], $token)->assertOk()->json('result');

        $this->assertCount(17, $said['tools']);
        $this->assertArrayNotHasKey('nextCursor', $said);
        $this->assertSame(1, $reads);
    }

    // Fails without: one tool a name, the first flow's by id, and no flow under the name of Plexus's own tool.
    public function test_a_name_two_flows_hold_is_listed_once_and_is_the_first_ones(): void
    {
        $first = $this->offered('news');
        $second = $this->offered('weather');
        $third = $this->offered('digest');
        $this->writeOffer($second, 'news');
        $this->writeOffer($third, Offer::RESERVED);
        [, $token] = $this->agentToken();

        $this->assertSame(['news', 'run_result'], $this->names($token));
        $this->callTool('news', ['text' => 'Hi'], $token);
        $this->assertSame([$first->getKey()], Run::query()->pluck('flow_id')->map(intval(...))->all());
    }

    // Fails without: the names compared as texts, where PHP reads two of digits as one number.
    public function test_two_names_that_are_one_number_are_two_tools(): void
    {
        $this->offered('10');
        $this->offered('1e1');
        [, $token] = $this->agentToken();

        $this->assertSame(['10', '1e1', 'run_result'], $this->names($token));
    }

    // Fails without: the flows left unread for a message that needs no tool.
    public function test_the_flows_are_read_only_for_the_tools(): void
    {
        [, $token] = $this->agentToken();
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            $reads += (int) str_contains($query->sql, 'plexus_flows');
        });

        $this->mcp('ping', [], $token)->assertOk();
        $this->mcp('resources/list', [], $token)->assertOk();

        $this->assertSame(0, $reads);
    }

    // Fails without: the name kept by the first flow that holds it, also where a token may not call that one.
    public function test_a_second_flow_of_a_name_is_listed_for_no_token(): void
    {
        $this->offered('news');
        $second = $this->offered('weather');
        $this->writeOffer($second, 'news');
        [, $token] = $this->agentToken('one', [$second]);

        $this->assertSame(['run_result'], $this->names($token));
    }

    /** Writes an offer past the guard of a save, as a host's own statement may. */
    private function writeOffer(Flow $flow, string $name): void
    {
        DB::table('plexus_flows')->where('id', $flow->getKey())
            ->update(['settings' => json_encode(['tool' => $this->offer($name)])]);
    }

    // Fails without: each kind of a start's row as the JSON schema of it.
    public function test_every_kind_of_row_has_its_schema(): void
    {
        $types = new JsonSchemaTypeFactory;
        $group = ['type' => 'group', 'fields' => [['name' => 'deep', 'type' => 'group', 'fields' => [
            ['name' => 'n', 'type' => 'integer', 'required' => true],
        ]]]];

        $said = $types->object(Schema::of($types, [
            ['name' => 'text', 'type' => 'string', 'required' => true],
            ['name' => 'price', 'type' => 'number'],
            ['name' => 'yes', 'type' => 'boolean'],
            ['name' => 'changed', 'type' => 'string', 'list' => true, 'one_of' => ['id', 'total']],
            ['name' => 'one'] + $group,
            ['name' => 'many', 'list' => true] + $group,
            ['name' => 'open', 'type' => 'group'],
            ['name' => 'any', 'type' => 'any'],
        ]))->toArray();

        $deep = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']], 'required' => ['n']];
        $object = ['type' => 'object', 'properties' => ['deep' => $deep]];
        $this->assertEquals(['type' => 'object', 'required' => ['text'], 'properties' => [
            'text' => ['type' => 'string'],
            'price' => ['type' => 'number'],
            'yes' => ['type' => 'boolean'],
            'changed' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['id', 'total']]],
            'one' => $object,
            'many' => ['type' => 'array', 'items' => $object],
            'open' => ['type' => 'object'],
            'any' => ['type' => ['string', 'integer', 'number', 'boolean', 'object', 'array', 'null']],
        ]], $said);
    }

    // Fails without: the hook's fixed 500 where the tables are not there, with the cause reported.
    public function test_a_host_that_has_not_migrated_answers_as_the_hooks_address_does(): void
    {
        Exceptions::fake();
        config(['app.debug' => true]);
        $token = 'plx_'.str_repeat('a', 40);

        $call = function () use ($token) {
            $answer = $this->mcp('tools/list', [], $token);

            return [$answer->getStatusCode(), $answer->getContent(), (string) $answer->headers->get('Cache-Control')];
        };

        [$status, $content, $cache] = $this->withoutAgentTokensMigration(fn () => $this->failingByDesign($call));

        $this->assertSame([500, '{"message":"The run could not be asked for."}'], [$status, $content]);
        $this->assertStringContainsString('no-store', $cache);
        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'plexus_agent_tokens'));
    }

    // Fails without: the asking whether the calls' table is there before a run is started that could not be noted.
    public function test_a_host_with_the_tokens_table_alone_starts_no_run(): void
    {
        $this->offered();
        [, $token] = $this->agentToken();
        $this->app->instance(AgentToken::MIGRATED, false);

        $answer = $this->mcp('tools/call', ['name' => 'news', 'arguments' => (object) ['text' => 'Hi']], $token);

        $this->assertSame([500, 0], [$answer->getStatusCode(), Run::count()]);
    }

    // Fails without: a failure told in a fixed sentence, by whether an answer was not read or a run not asked for.
    public function test_a_failure_while_the_flows_are_read_says_nothing_of_its_cause(): void
    {
        Exceptions::fake();
        config(['app.debug' => true]);
        [, $token] = $this->agentToken();
        DB::listen(function (QueryExecuted $query) {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'plexus_flows')) {
                throw new \RuntimeException('The host db.internal is down.');
            }
        });

        $unread = 'The answer could not be read. Try again later.';
        $told = [
            ['tools/list', [], $unread],
            ['tools/call', ['name' => 'run_result', 'arguments' => (object) ['run' => 1]], $unread],
            ['tools/call', ['name' => 'news', 'arguments' => (object) []], 'The run could not be asked for.'],
        ];
        foreach ($told as [$method, $params, $message]) {
            $answer = $this->mcp($method, $params, $token);

            $this->assertSame(500, $answer->getStatusCode());
            $error = ['code' => -32603, 'message' => $message];
            $this->assertSame(['jsonrpc' => '2.0', 'id' => 7, 'error' => $error], $answer->json());
        }
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host db.internal is down.');
    }

    // Fails without: the host's domain and middleware on all three routes, and routes a host can cache.
    public function test_the_routes_stand_behind_the_hosts_middleware_and_can_be_cached(): void
    {
        $routes = array_filter(Route::getRoutes()->getRoutes(), fn ($route) => $route->uri() === 'mcp');

        $this->assertCount(3, $routes);
        $this->assertTrue(Route::has('plexus-mcp'));
        foreach ($routes as $route) {
            $this->assertSame('agents.example.test', $route->getDomain());
            $this->assertSame(['throttle:60,1', KnowsTheToken::class], array_slice($route->gatherMiddleware(), 0, 2));
            $route->prepareForSerialization();
            $this->assertIsString($route->getAction('uses'));
        }
    }

    // Fails without: laravel/mcp's provider registered where it is not discovered: without it a call has no arguments.
    public function test_a_host_that_discovers_no_package_is_served_all_the_same(): void
    {
        $this->offered();
        [, $token] = $this->agentToken();

        $this->callTool('news', ['text' => 'Hi'], $token);

        $this->assertSame(['text' => 'Hi'], Run::sole()->input);
    }

    // Fails without: the asking whether a path is named before a route is made.
    public function test_with_no_path_named_there_is_no_address(): void
    {
        $this->assertFalse(Route::has('plexus-mcp'));
        $this->assertFalse($this->app->bound(Registrar::class));
    }
}
