<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A flow's webhook tokens, made and deleted by one who may set how it is started: shown once, in the answer that made one. */
class HookTokensEndpointTest extends TestCase
{
    use HookedFlow;
    use RefreshDatabase;

    private const UNSOUND = "A token's name must be 1 to 64 letters, digits, - or _.";

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('plexus.hooks', ['path' => 'hooks']);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->hooked();
        Queue::fake();
    }

    private function make(mixed $body, string $slug = 'decide'): TestResponse
    {
        return $this->postJson("/plexus/api/flows/{$slug}/hook-tokens", $body);
    }

    public function test_the_token_is_in_the_answer_that_made_it_and_in_nothing_after(): void
    {
        $lines = [];
        Log::listen(function ($message) use (&$lines) {
            $lines[] = $message->message.json_encode($message->context);
        });

        $answer = $this->postJson('/plexus/api/flows/decide/hook-tokens', ['name' => 'crm'])->assertCreated();
        $token = $answer->json('token');

        $this->assertMatchesRegularExpression(Tokens::SHAPE, $token);
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $row = HookToken::query()->sole();
        $this->assertSame([hash('sha256', $token), substr($token, -4), 'ada@example.com'], [$row->token_hash, $row->last_four, $row->author]);
        $this->assertSame(['id', 'name', 'last_four', 'author', 'created_at', 'last_used_at'], array_keys($answer->json('made')));

        $after = [
            $this->getJson('/plexus/api/flows/decide')->getContent(),
            $this->postJson('/plexus/api/flows/decide/hook-tokens', ['name' => 'other'])->getContent(),
            $this->deleteJson('/plexus/api/flows/decide/hook-tokens/'.HookToken::query()->where('name', 'other')->value('id'))->getContent(),
            implode("\n", $lines),
            json_encode(DB::table('plexus_hook_tokens')->get()),
        ];
        foreach ($after as $said) {
            $this->assertStringNotContainsString($token, $said);
            $this->assertStringNotContainsString(substr($token, 0, 15), $said);
        }
        // The hook knows it: the token works.
        $this->call('POST', '/hooks/decide', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(202);
    }

    public function test_a_name_that_is_not_one_or_is_taken_is_refused_with_the_consoles_sentence_and_nothing_is_made(): void
    {
        $refused = [
            ['name' => ''], ['name' => 'a b'], ['name' => str_repeat('a', 65)], [], ['name' => 7],
        ];
        foreach ($refused as $body) {
            $answer = $this->make($body)->assertStatus(422);
            $this->assertSame(self::UNSOUND, $answer->json('message'));
            $this->assertSame([self::UNSOUND], $answer->json('problems.name'));
        }
        $this->assertSame(0, HookToken::query()->count());

        $this->make(['name' => 'crm'])->assertCreated();
        $answer = $this->make(['name' => 'CRM'])->assertStatus(422);
        $taken = 'The flow decide already has a token named CRM, whatever the case of its letters.';
        $this->assertSame($taken, $answer->json('message'));
        $this->assertSame([$taken], $answer->json('problems.name'));
        $this->assertSame(1, HookToken::query()->count());
    }

    public function test_the_body_must_be_json_and_the_flow_must_exist(): void
    {
        $this->call('POST', '/plexus/api/flows/decide/hook-tokens', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], 'name=crm')
            ->assertStatus(415)->assertJson(['message' => 'The body must be JSON.']);
        $this->make(['name' => 'crm'], 'nothing')->assertNotFound()->assertJson(['message' => 'Not found.']);
        $this->make(['name' => 'crm'], 'Decide')->assertNotFound();
        $this->assertSame(0, HookToken::query()->count());
    }

    // Fails without: this route's own reading of a body: no bound, no sentence of a body's shape, and the flow looked for first.
    public function test_a_body_is_read_with_no_bound_and_one_that_is_no_object_is_one_of_no_fields(): void
    {
        $raw = fn (string $body, string $slug = 'decide', string $type = 'application/json') => $this->call('POST', "/plexus/api/flows/{$slug}/hook-tokens", [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
        $nested = fn (int $levels) => '{"name":"deep","a":'.str_repeat('[', $levels - 1).str_repeat(']', $levels - 1).'}';

        $raw('name=crm', 'nothing', 'text/plain')->assertNotFound();
        foreach (['', 'not json', 'null', '"crm"', '["crm"]', $nested(33)] as $body) {
            $raw($body)->assertStatus(422)->assertExactJson(['message' => self::UNSOUND, 'problems' => ['name' => [self::UNSOUND]]]);
        }
        $this->assertSame(0, HookToken::query()->count());

        $raw(str_repeat(' ', 262145).'{"name":"long"}')->assertCreated();
        $raw($nested(32))->assertCreated();
        $raw('{"name":"infinite","n":1e999}')->assertCreated();
        $this->assertSame(3, HookToken::query()->count());
    }

    public function test_a_token_is_made_while_hooks_are_off_as_the_console_makes_one(): void
    {
        config(['plexus.hooks.path' => null]);

        $this->make(['name' => 'crm'])->assertCreated();

        $this->assertSame(1, HookToken::query()->count());
        Artisan::call('plexus:hook-token', ['flow' => 'decide']);
        $listed = Artisan::output();
        $this->assertStringContainsString('crm', $listed);
        $this->assertStringContainsString('ada@example.com', $listed);
    }

    public function test_a_token_is_deleted_by_its_id_and_the_hook_refuses_it_after(): void
    {
        $token = $this->make(['name' => 'crm'])->assertCreated()->json('token');
        $id = HookToken::query()->sole()->getKey();

        $this->deleteJson("/plexus/api/flows/decide/hook-tokens/{$id}")->assertOk()->assertExactJson(['deleted' => true]);

        $this->assertSame(0, HookToken::query()->count());
        $this->call('POST', '/hooks/decide', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(401);
        $this->deleteJson("/plexus/api/flows/decide/hook-tokens/{$id}")->assertNotFound();
    }

    public function test_the_id_of_another_flows_token_or_of_no_token_is_not_found_and_nothing_is_deleted(): void
    {
        $other = $this->hooked([], 'trigger.webhook', 'other');
        [$foreign] = $this->token('crm', $other);
        $this->hooked();
        $mine = $this->token('crm')[0];

        $this->deleteJson('/plexus/api/flows/decide/hook-tokens/'.$foreign->getKey())->assertNotFound();
        $this->assertSame(2, HookToken::query()->count());

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        foreach (['abc', '0', '01', str_repeat('1', 19), '1.5', '-1'] as $id) {
            $this->deleteJson("/plexus/api/flows/decide/hook-tokens/{$id}")->assertNotFound();
        }
        $this->assertSame(0, $queries, 'A malformed id is answered before anything is read.');
        $this->assertSame(2, HookToken::query()->count());
        $this->assertTrue(HookToken::query()->whereKey($mine->getKey())->exists());

        $this->call('DELETE', '/plexus/api/flows/decide/hook-tokens/'.$mine->getKey(), [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], 'bye')
            ->assertStatus(415);
        $this->call('DELETE', '/plexus/api/flows/decide/hook-tokens/abc', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], 'bye')
            ->assertStatus(415);
        $this->assertTrue(HookToken::query()->whereKey($mine->getKey())->exists());
    }

    // Fails without: a delete let past the check of the body's type when it sends no body.
    public function test_a_delete_with_no_body_deletes_the_token(): void
    {
        $id = $this->make(['name' => 'crm'])->json('made.id');

        $this->delete('/plexus/api/flows/decide/hook-tokens/'.$id)->assertOk()->assertExactJson(['deleted' => true]);
    }

    // Fails without: an id with a leading zero is no token's, and the token it would name is kept.
    public function test_an_id_with_a_leading_zero_deletes_nothing(): void
    {
        $id = $this->token('crm')[0]->getKey();

        $this->deleteJson("/plexus/api/flows/decide/hook-tokens/00{$id}")->assertNotFound();

        $this->assertTrue(HookToken::query()->whereKey($id)->exists());
    }

    public function test_a_resolver_that_throws_is_let_out_and_nothing_is_made(): void
    {
        $this->app->make(Plexus::class)->actor(fn () => throw new \RuntimeException('The directory of users is down.'));
        Exceptions::fake();

        $this->make(['name' => 'crm'])->assertStatus(500);

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The directory of users is down.');
        $this->assertSame(0, HookToken::query()->count());
    }
}
