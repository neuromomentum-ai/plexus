<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Offers\Calls;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\BearerToken;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutAgentTokensMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The tokens of outside agents and the flows offered to them, as the page Triggers reads and changes them. */
class AgentTokensEndpointTest extends TestCase
{
    use HookedFlow;
    use RefreshDatabase;
    use WithoutAgentTokensMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        Queue::fake();
    }

    private function offered(string $slug, string $name, bool $active = true): void
    {
        $tool = ['name' => $name, 'text' => 'Does it.', 'since' => '2026-12-30T09:00:00Z', 'by' => null];
        $flow = $this->hooked(['tool' => $tool], 'trigger.manual', $slug);
        if (! $active) {
            $flow->update(['active_version_id' => null]);
        }
    }

    private function agents(): ?array
    {
        return $this->getJson('/plexus/api/triggers')->assertOk()->json('agents');
    }

    private function make(mixed $body): TestResponse
    {
        return $this->postJson('/plexus/api/agent-tokens', $body);
    }

    // Fails without: the 201's row and clear token, under an answer no cache keeps, and the token in nothing after.
    public function test_the_token_is_in_the_answer_that_made_it_and_in_nothing_after(): void
    {
        $this->offered('decide', 'decide_it');
        $lines = [];
        Log::listen(function ($message) use (&$lines) {
            $lines[] = $message->message.json_encode($message->context);
        });

        $answer = $this->make(['name' => 'desk', 'flows' => ['decide']])->assertCreated();
        $token = $answer->json('token');

        $this->assertMatchesRegularExpression(BearerToken::SHAPE, $token);
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->assertSame(['made', 'token'], array_keys($answer->json()));
        $row = AgentToken::query()->sole();
        $keys = ['id', 'name', 'last_four', 'author', 'created_at', 'last_used_at', 'flows'];
        $this->assertSame($keys, array_keys($answer->json('made')));
        $this->assertSame(
            ['desk', substr($token, -4), 'ada@example.com', ['decide_it']],
            [$row->name, $answer->json('made.last_four'), $answer->json('made.author'), $answer->json('made.flows')],
        );

        $after = [
            $this->getJson('/plexus/api/triggers')->getContent(),
            $this->getJson('/plexus/api/flows/decide')->getContent(),
            $this->make(['name' => 'DESK', 'flows' => null])->getContent(),
            $this->deleteJson('/plexus/api/agent-tokens/'.$row->getKey())->getContent(),
            implode("\n", $lines),
            json_encode(DB::table('plexus_agent_tokens')->get()),
        ];
        foreach ($after as $said) {
            $this->assertStringNotContainsString(substr($token, 0, 15), $said);
        }
    }

    // Fails without: each refusal with its sentence under `name` or `flows`, and no token made.
    public function test_a_token_that_cannot_be_made_is_refused_with_its_sentence(): void
    {
        $this->offered('decide', 'decide_it');
        $this->hooked([], 'trigger.manual', 'plain');
        $choose = 'Choose at least one flow.';
        $refusals = [
            [['name' => 'desk', 'flows' => []], ['flows' => [$choose]]],
            [['name' => 'desk'], ['flows' => [$choose]]],
            [['name' => 'desk', 'flows' => 'decide'], ['flows' => [$choose]]],
            [['name' => 'desk', 'flows' => [7]], ['flows' => [$choose]]],
            [['name' => 'desk', 'flows' => ['a' => 'decide']], ['flows' => [$choose]]],
            [['name' => 'desk', 'flows' => ['', str_repeat('a', 65)]], ['flows' => [$choose]]],
            [['name' => 'desk', 'flows' => ['decide', str_repeat('a', 5000), '']], ['flows' => [$choose]]],
            [['name' => 'desk', 'flows' => ['gone', 'gone', 'No Slug']], ['flows' => [
                'gone is not a flow that is offered.', $choose,
            ]]],
            [['name' => 'desk', 'flows' => ['decide', 'plain', 'gone']], ['flows' => [
                'plain is not a flow that is offered.', 'gone is not a flow that is offered.',
            ]]],
            [['name' => 'a b', 'flows' => null], [
                'name' => ["A token's name must be 1 to 64 letters, digits, - or _."],
            ]],
            [['name' => '', 'flows' => []], [
                'name' => ["A token's name must be 1 to 64 letters, digits, - or _."], 'flows' => [$choose],
            ]],
        ];
        foreach ($refusals as [$body, $problems]) {
            $answer = $this->make($body)->assertStatus(422);
            $this->assertSame($problems, $answer->json('problems'));
            $this->assertSame(reset($problems)[0], $answer->json('message'));
        }
        $this->assertSame(0, AgentToken::query()->count());

        $this->make(['name' => 'desk', 'flows' => null])->assertCreated()->assertJsonPath('made.flows', null);
        $taken = "An outside agent's token is already named DESK, whatever the case of its letters.";
        $this->make(['name' => 'DESK', 'flows' => null])->assertStatus(422)
            ->assertExactJson(['message' => $taken, 'problems' => ['name' => [$taken]]]);
        $this->call('POST', '/plexus/api/agent-tokens', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'name=desk')
            ->assertStatus(415);
    }

    // Fails without: the byte bound of a body, as the dashboard's other writes have it.
    public function test_a_body_over_the_bound_is_not_read(): void
    {
        $this->make(['name' => 'desk', 'flows' => null, 'pad' => str_repeat('a', JsonBody::MAX_BYTES)])
            ->assertStatus(413)
            ->assertExactJson(['message' => JsonBody::tooLong(JsonBody::MAX_BYTES)]);
        $this->assertSame(0, AgentToken::query()->count());
    }

    // Fails without: `agents` in the triggers' answer: the address, the offered flows and the tokens with their flows.
    public function test_the_page_triggers_reads_the_address_the_offered_flows_and_the_tokens(): void
    {
        config(['plexus.mcp.path' => 'agents']);
        Route::post('agents', fn () => '')->name('plexus-mcp');
        Route::getRoutes()->refreshNameLookups();
        $this->hooked([], 'trigger.manual', 'plain');
        $this->offered('later', 'later_on', false);
        $this->offered('decide', 'decide_it');
        $tokens = $this->app->make(Tokens::class);
        [$all] = $tokens->make('all', null, 'ada@example.com');
        $later = (int) DB::table('plexus_flows')->where('slug', 'later')->value('id');
        $tokens->make('some', [$this->flow->getKey(), $later]);
        $tokens->make('stale', [999999]);
        $this->app->make(Calls::class)->record($all, $this->queued());

        $agents = $this->agents();

        $this->assertSame(['address', 'off', 'offered', 'tokens'], array_keys($agents));
        $this->assertSame([url('agents'), null], [$agents['address'], $agents['off']]);
        $this->assertSame([
            ['name' => 'later_on', 'flow' => ['slug' => 'later', 'name' => 'Later'], 'calls' => 0, 'shown' => false],
            ['name' => 'decide_it', 'flow' => ['slug' => 'decide', 'name' => 'Decide'], 'calls' => 1, 'shown' => true],
        ], $agents['offered']);
        $this->assertSame(
            ['all' => null, 'some' => ['later_on', 'decide_it'], 'stale' => []],
            array_column($agents['tokens'], 'flows', 'name'),
        );
        $this->assertSame(
            ['id', 'name', 'last_four', 'author', 'created_at', 'last_used_at', 'flows'],
            array_keys($agents['tokens'][0]),
        );
    }

    // Fails without: no address and the sentence of why, where none is named.
    public function test_with_no_address_the_page_says_why(): void
    {
        $agents = $this->agents();

        $this->assertSame([
            'address' => null,
            'off' => 'No address answers on this host: its configuration names no path for outside agents.',
            'offered' => [],
            'tokens' => [],
        ], $agents);
    }

    // Fails without: a token deleted by its id, and 404 for no token's id.
    public function test_a_token_is_deleted_by_its_id(): void
    {
        $id = $this->make(['name' => 'desk', 'flows' => null])->assertCreated()->json('made.id');

        $this->deleteJson("/plexus/api/agent-tokens/0{$id}")->assertNotFound();
        $this->delete("/plexus/api/agent-tokens/{$id}")->assertOk()->assertExactJson(['deleted' => true]);
        $this->deleteJson("/plexus/api/agent-tokens/{$id}")->assertNotFound();
        $this->assertSame(0, AgentToken::query()->count());
    }

    // Fails without: the tables asked for before any of the three reads or writes names them.
    public function test_without_the_agents_tables_no_statement_fails(): void
    {
        $this->withoutAgentTokensMigration(function () {
            $this->offered('decide', 'decide_it');

            $this->assertNull($this->agents());
            $this->make(['name' => 'desk', 'flows' => null])->assertNotFound();
            $this->deleteJson('/plexus/api/agent-tokens/1')->assertNotFound();
        });
    }
}
