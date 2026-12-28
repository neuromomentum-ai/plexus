<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class LayoutEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /** Both gates open to everybody, a guest included. */
    private function open(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
    }

    private function decide(bool $open = true): Version
    {
        if ($open) {
            $this->open();
        }

        return $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
    }

    private function raw(Version $version, array $columns): void
    {
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update($columns);
    }

    /** The whole row, as the query builder reads it. */
    private function row(Version $version): array
    {
        return (array) $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->first();
    }

    private function save(Version|string $version, string $body)
    {
        $id = $version instanceof Version ? $version->getKey() : $version;

        return $this->call('PUT', "/plexus/api/versions/{$id}/layout", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    public function test_positions_are_stored_rounded_and_sorted_and_answered(): void
    {
        $version = $this->decide();

        $response = $this->save($version, '{"positions": {"start": {"x": 10.4, "y": -0.4}, "decide": {"x": 480.5, "y": -120.6}}}')->assertOk();

        $this->assertSame('{"positions":{"decide":{"x":481,"y":-121},"start":{"x":10,"y":0}}}', $response->getContent());
        $this->assertSameStored('{"decide":{"x":481,"y":-121},"start":{"x":10,"y":0}}', $this->row($version)['layout']);
    }

    public function test_a_second_save_leaves_only_what_it_gives(): void
    {
        $version = $this->decide();
        $this->save($version, '{"positions": {"start": {"x": 1, "y": 2}, "decide": {"x": 3, "y": 4}}}')->assertOk();

        $this->save($version, '{"positions": {"route": {"x": 5, "y": 6}}}')->assertOk()->assertExactJson(['positions' => ['route' => ['x' => 5, 'y' => 6]]]);

        $this->assertSame(['route' => ['x' => 5, 'y' => 6]], $version->fresh()->layout);
    }

    public function test_an_empty_object_clears_the_layout_and_is_answered_as_an_object(): void
    {
        $version = $this->decide();
        $this->save($version, '{"positions": {"start": {"x": 1, "y": 2}}}')->assertOk();

        $response = $this->save($version, '{"positions": {}}')->assertOk();

        $this->assertSame('{"positions":{}}', $response->getContent());
        $this->assertSame([], $version->fresh()->layout);
    }

    public function test_a_layout_of_only_zeros_is_answered_as_none_which_is_how_the_engine_tells_an_old_row(): void
    {
        $version = $this->decide();

        $response = $this->save($version, '{"positions": {"start": {"x": 0, "y": 0}, "decide": {"x": -0.4, "y": 0.2}}}')->assertOk();

        $this->assertSame('{"positions":{}}', $response->getContent());
        $this->assertSameStored(['decide' => ['x' => 0, 'y' => 0], 'start' => ['x' => 0, 'y' => 0]], $version->fresh()->layout);
    }

    public function test_the_bound_is_on_the_rounded_value_and_one_million_is_allowed(): void
    {
        $version = $this->decide();

        $this->save($version, '{"positions": {"start": {"x": 1000000.4, "y": -1000000}}}')->assertOk()
            ->assertExactJson(['positions' => ['start' => ['x' => 1000000, 'y' => -1000000]]]);
        $this->save($version, str_repeat(' ', 262145).'{"positions": {"start": {"x": 7, "y": 0}}}')->assertOk();
        $this->save($version, '{"positions": {"start": {"x": 1000000.5, "y": 0}}}')->assertStatus(422)
            ->assertExactJson(['message' => 'A position must be within 1,000,000 of the origin.']);
        $this->save($version, '{"positions": {"start": {"x": 0, "y": -1000001}}}')->assertStatus(422);
    }

    public static function refusals(): array
    {
        $shape = 'positions must be an object of node ids.';
        $two = fn (string $id) => "The position of {$id} must be two numbers.";
        $bound = 'A position must be within 1,000,000 of the origin.';

        return [
            'not json' => ['positions=1', $shape],
            'empty body' => ['', $shape],
            'a list at the top' => ['[]', $shape],
            'a string at the top' => ['"x"', $shape],
            'no positions' => ['{}', $shape],
            'positions null' => ['{"positions": null}', $shape],
            'positions an empty list' => ['{"positions": []}', $shape],
            'positions a list' => ['{"positions": [{"x": 1, "y": 2}]}', $shape],
            'positions a string' => ['{"positions": "start"}', $shape],
            'an unknown id' => ['{"positions": {"start": {"x": 1, "y": 2}, "nowhere": {"x": 1, "y": 2}}}', 'nowhere is not a node of this version.'],
            'the first unknown id by strcmp' => ['{"positions": {"zed": {"x": 1, "y": 2}, "Alpha": {"x": 1, "y": 2}, "beta": {"x": "no", "y": 2}}}', 'Alpha is not a node of this version.'],
            'a numeric id that is no node' => ['{"positions": {"7": {"x": 1, "y": 2}}}', '7 is not a node of this version.'],
            'x missing' => ['{"positions": {"start": {"y": 2}}}', $two('start')],
            'y missing' => ['{"positions": {"start": {"x": 2}}}', $two('start')],
            'a numeric string' => ['{"positions": {"start": {"x": "12", "y": 2}}}', $two('start')],
            'null' => ['{"positions": {"start": {"x": null, "y": 2}}}', $two('start')],
            'a bool' => ['{"positions": {"start": {"x": 1, "y": true}}}', $two('start')],
            'an array' => ['{"positions": {"start": {"x": [1], "y": 2}}}', $two('start')],
            'not finite' => ['{"positions": {"start": {"x": 1e999, "y": 2}}}', $two('start')],
            'a position that is a list' => ['{"positions": {"start": [1, 2]}}', $two('start')],
            'a position that is a number' => ['{"positions": {"start": 5}}', $two('start')],
            'a position that is null' => ['{"positions": {"start": null}}', $two('start')],
            'the first such id by strcmp' => ['{"positions": {"start": {"x": 1}, "decide": {"y": 1}}}', $two('decide')],
            'unknown before malformed' => ['{"positions": {"start": {"x": "a"}, "nowhere": {"x": 1, "y": 1}}}', 'nowhere is not a node of this version.'],
            'malformed before the bound' => ['{"positions": {"decide": {"x": 5000000, "y": 1}, "start": {"x": "a", "y": 1}}}', $two('start')],
            'beyond the bound' => ['{"positions": {"start": {"x": 1000001, "y": 0}}}', $bound],
            'far beyond the bound' => ['{"positions": {"start": {"x": 1e300, "y": 0}}}', $bound],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_is_a_422_with_one_sentence_and_the_row_as_it_was(string $body, string $message): void
    {
        $version = $this->decide();
        $this->save($version, '{"positions": {"route": {"x": 9, "y": 9}}}')->assertOk();
        $before = $this->row($version);

        $this->travel(1)->hours();
        $this->save($version, $body)->assertStatus(422)->assertExactJson(['message' => $message]);

        $this->assertSame($before, $this->row($version));
    }

    public function test_ten_thousand_entries_are_refused_by_the_first_unknown_id_without_a_query_an_entry(): void
    {
        $version = $this->decide();
        $positions = [];
        for ($i = 0; $i < 10000; $i++) {
            $positions["ghost{$i}"] = ['x' => $i, 'y' => $i];
        }
        $before = $this->row($version);
        $connection = $version->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->putJson('/plexus/api/versions/'.$version->getKey().'/layout', ['positions' => $positions])
            ->assertStatus(422)->assertExactJson(['message' => 'ghost0 is not a node of this version.']);

        $this->assertSame(1, count($connection->getQueryLog()), 'the version is read once');
        $this->assertSame($before, $this->row($version));
    }

    public function test_the_query_count_does_not_follow_the_number_of_positions(): void
    {
        $version = $this->decide();
        $connection = $version->getConnection();
        $counts = [];

        foreach ([3, 60] as $size) {
            $nodes = [];
            $positions = [];
            for ($i = 0; $i < $size; $i++) {
                $nodes[] = ['id' => "n{$i}", 'type' => 'output', 'config' => ['text' => 'x']];
                $positions["n{$i}"] = ['x' => $i + 1, 'y' => $i];
            }
            $this->raw($version, ['graph' => json_encode(['schema' => 1, 'nodes' => $nodes, 'edges' => []])]);

            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->putJson('/plexus/api/versions/'.$version->getKey().'/layout', ['positions' => $positions])->assertOk()->assertJsonCount($size, 'positions');
            $counts[] = count($connection->getQueryLog());
        }

        $this->assertSame($counts[0], $counts[1]);
    }

    public function test_a_key_that_looks_like_a_number_is_compared_and_stored_as_a_string(): void
    {
        $version = $this->decide();
        $graph = $version->graph;
        $graph['nodes'][] = ['id' => '7', 'type' => 'output', 'config' => ['text' => 'x']];
        $this->raw($version, ['graph' => json_encode($graph)]);

        $this->save($version, '{"positions": {"7": {"x": 1, "y": 2}, "decide": {"x": 3, "y": 4}}}')->assertOk()
            ->assertExactJson(['positions' => ['7' => ['x' => 1, 'y' => 2], 'decide' => ['x' => 3, 'y' => 4]]]);
        $this->assertSameStored('{"7":{"x":1,"y":2},"decide":{"x":3,"y":4}}', $this->row($version)['layout']);
    }

    public function test_only_the_layout_changes(): void
    {
        $version = $this->decide();
        $this->raw($version, ['state' => 'passed', 'passed_at' => '2026-01-02 03:04:05', 'evaluation' => json_encode(['a' => 1])]);
        $before = $this->row($version);

        $this->travel(1)->hours();
        $this->save($version, '{"positions": {"start": {"x": 1, "y": 2}}}')->assertOk();
        $after = $this->row($version);

        $this->assertNotSame($before['layout'], $after['layout']);
        // A layout is not a change of the version: its date is what it was, the clock having moved between.
        $this->assertSame($before['updated_at'], $after['updated_at']);
        unset($before['layout'], $after['layout']);
        $this->assertSame($before, $after);
        $this->assertSame('passed', $after['state']);
    }

    public function test_a_version_of_an_unregistered_node_type_is_placed(): void
    {
        $version = $this->decide();
        $graph = $version->graph;
        $graph['nodes'][1]['type'] = 'host.gone';
        $this->raw($version, ['graph' => json_encode($graph)]);

        $this->save($version, '{"positions": {"decide": {"x": 5, "y": 6}}}')->assertOk()
            ->assertExactJson(['positions' => ['decide' => ['x' => 5, 'y' => 6]]]);
    }

    public function test_a_read_of_the_version_answers_what_was_saved(): void
    {
        $version = $this->decide();
        $this->save($version, '{"positions": {"decide": {"x": 480, "y": 120}}}')->assertOk();

        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()
            ->assertJsonPath('version.positions', ['decide' => ['x' => 480, 'y' => 120]]);
    }

    public static function notJson(): array
    {
        return [
            'a form' => ['application/x-www-form-urlencoded', 'positions%5Bstart%5D%5Bx%5D=1&positions%5Bstart%5D%5By%5D=2'],
            'plain text holding JSON' => ['text/plain', '{"positions": {"start": {"x": 1, "y": 2}}}'],
            'no type' => ['', '{"positions": {"start": {"x": 1, "y": 2}}}'],
        ];
    }

    #[DataProvider('notJson')]
    public function test_a_body_that_is_not_sent_as_json_is_a_415_and_the_row_as_it_was(string $type, string $body): void
    {
        $version = $this->decide();
        $before = $this->row($version);

        $this->travel(1)->hours();
        $this->call('PUT', '/plexus/api/versions/'.$version->getKey().'/layout', [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);

        $this->assertSame($before, $this->row($version));
    }

    public function test_the_gates_and_a_missing_version_are_answered_before_the_type_of_the_body(): void
    {
        $version = $this->decide();
        $put = fn (string $id) => $this->call('PUT', "/plexus/api/versions/{$id}/layout", [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], '{}');

        $put('9999')->assertNotFound();

        Gate::define('changePlexus', fn (?Authenticatable $user) => false);
        $put((string) $version->getKey())->assertForbidden();
    }

    public function test_one_who_may_only_view_is_refused_a_version_that_does_not_exist_and_is_not_told_it_is_missing(): void
    {
        $this->decide();
        Gate::define('changePlexus', fn (?Authenticatable $user) => false);

        $this->save('9999', '{"positions": {}}')->assertForbidden();
    }

    public function test_a_layout_saved_here_is_carried_to_the_flows_next_version(): void
    {
        $version = $this->decide();
        $this->save($version, '{"positions": {"start": {"x": 10, "y": 20}, "decide": {"x": 480, "y": 120}}}')->assertOk();

        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][3]['config']['text'] = 'Not today.';
        $next = $this->app->make(Plexus::class)->import($file);

        $this->assertSame(2, $next->number);
        $this->assertSame(['decide' => ['x' => 480, 'y' => 120], 'start' => ['x' => 10, 'y' => 20]], $next->fresh()->positions());
    }

    public function test_an_unknown_id_and_one_that_is_not_digits_are_not_found(): void
    {
        $this->decide();

        foreach (['9999', 'abc', '1x', '-1', '1.5', str_repeat('9', 40)] as $id) {
            $this->save($id, '{"positions": {}}')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    public function test_a_guest_and_one_who_may_not_change_are_refused_and_the_row_is_as_it_was(): void
    {
        $version = $this->decide();
        Gate::define('changePlexus', fn (?Authenticatable $user) => $user !== null && $user->getAuthIdentifier() === 1);
        $before = $this->row($version);
        $body = '{"positions": {"start": {"x": 1, "y": 2}}}';

        $this->save($version, $body)->assertForbidden();
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->save($version, $body)->assertForbidden();
        $this->assertSame($before, $this->row($version));

        $this->actingAs(new GenericUser(['id' => 1]));
        $this->save($version, $body)->assertOk();
    }

    public function test_one_who_may_not_view_is_refused_even_when_he_may_change(): void
    {
        $version = $this->decide();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        $before = $this->row($version);

        $this->save($version, '{"positions": {"start": {"x": 1, "y": 2}}}')->assertForbidden();

        $this->assertSame($before, $this->row($version));
    }

    public function test_a_host_that_defined_only_viewplexus_refuses_a_save_outside_local(): void
    {
        $version = $this->decide(open: false);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->app['env'] = 'testing';
        $before = $this->row($version);

        $this->save($version, '{"positions": {"start": {"x": 1, "y": 2}}}')->assertForbidden();

        $this->assertSame($before, $this->row($version));
    }

    public function test_ids_that_are_digits_are_answered_as_an_object_as_the_read_does(): void
    {
        $version = $this->decide();
        $this->raw($version, ['graph' => json_encode(['schema' => 1, 'nodes' => [
            ['id' => '0', 'type' => 'trigger.chat'],
            ['id' => '1', 'type' => 'output', 'config' => ['text' => 'x']],
        ], 'edges' => []])]);

        $saved = $this->save($version, '{"positions": {"0": {"x": 1, "y": 2}, "1": {"x": 3, "y": 4}}}')->assertOk();
        $read = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk();

        $this->assertStringContainsString('"positions":{"0":{', $saved->getContent());
        $this->assertStringContainsString('"positions":{"0":{', $read->getContent());
        $this->assertSame($read->json('version.positions'), $saved->json('positions'));
        $this->assertSame(['0', '1'], array_map('strval', array_keys($version->fresh()->positions())));
    }

    public function test_with_no_gate_at_all_it_is_forbidden_outside_local_and_open_in_it(): void
    {
        $version = $this->decide(open: false);
        $before = $this->row($version);
        $body = '{"positions": {"start": {"x": 1, "y": 2}}}';

        $this->app['env'] = 'testing';
        $this->save($version, $body)->assertForbidden();
        $this->assertSame($before, $this->row($version));

        $this->app['env'] = 'local';
        // Laravel skips the CSRF check only in the testing environment.
        $this->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\ValidateCsrfToken', 'Illuminate\Foundation\Http\Middleware\PreventRequestForgery']);
        $this->save($version, $body)->assertOk();
    }

    public function test_another_way_to_change_a_version_has_no_route_and_is_a_405_not_the_shell_or_a_500(): void
    {
        $version = $this->decide();

        $this->putJson('/plexus/api/versions/'.$version->getKey(), ['x' => 1])->assertStatus(405);
        $this->postJson('/plexus/api/versions/'.$version->getKey().'/layout', [])->assertStatus(405);
        $this->deleteJson('/plexus/api/versions/'.$version->getKey())->assertStatus(405);
    }
}
