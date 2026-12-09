<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class NewFlowEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WithoutSkillsMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function open(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
    }

    private function submit(string $body, string $type = 'application/json')
    {
        return $this->call('POST', '/plexus/api/flows', [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function make(string $slug = 'demo', string $name = 'Demo')
    {
        return $this->submit(json_encode(['slug' => $slug, 'name' => $name]));
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table */
    private function rows(): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_'))->sort()->values();

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    public function test_a_new_flow_is_a_draft_of_one_chat_trigger_with_its_author(): void
    {
        $this->open();
        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'ann@example.test']));

        $response = $this->make('demo', 'Demo flow')->assertCreated();

        $response->assertExactJson([
            'flow' => ['slug' => 'demo', 'name' => 'Demo flow'],
            'version' => ['id' => $response->json('version.id'), 'number' => 1, 'state' => 'draft'],
        ]);
        $flow = Flow::query()->where('slug', 'demo')->firstOrFail();
        $this->assertSame('Demo flow', $flow->name);
        $this->assertSame((new Flow)->settings, $flow->settings);
        $this->assertNull($flow->cases);
        $this->assertSame(1, Flow::query()->count());
        $this->assertSame(1, Version::query()->count());

        $version = Version::query()->findOrFail($response->json('version.id'));
        $this->assertSame($flow->getKey(), $version->flow_id);
        $this->assertSame('ann@example.test', $version->author);
        $this->assertNull($version->note);
        $this->assertSame('draft', $version->state);
        $this->assertSame([], $version->knowledge);
        // Stored with its keys sorted, so the comparison is by content.
        $this->assertEquals(['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.chat', 'config' => []]], 'edges' => []], $version->graph);

        // The hash is that of the graph without a position, as an import of a file without one would make it.
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.chat']], 'edges' => []], $this->app->make(Registry::class));
        $this->assertSame($this->app->make(Plexus::class)->import([
            'plexus' => 1,
            'flow' => ['slug' => 'twin', 'name' => 'Twin'],
            'version' => ['graph' => $graph->toArray()],
        ])->hash, $version->hash);
    }

    public function test_its_first_version_has_a_layout_that_reads_as_one(): void
    {
        $this->open();
        $id = $this->make()->assertCreated()->json('version.id');
        $before = $this->rows();

        $this->getJson("/plexus/api/versions/{$id}")->assertOk()->assertJsonPath('version.positions', ['start' => ['x' => 0, 'y' => 80]]);

        $this->assertSame($before, $this->rows());
        $this->assertSame(['start' => ['x' => 0, 'y' => 80]], Version::query()->findOrFail($id)->positions());
    }

    public function test_it_can_be_saved_to_as_any_flow(): void
    {
        $this->open();
        $id = $this->make()->assertCreated()->json('version.id');

        $graph = [
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat', 'config' => []],
                ['id' => 'reply', 'type' => 'output', 'config' => ['text' => 'Hello.']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'reply']],
        ];
        $this->call('POST', '/plexus/api/flows/demo/versions', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(['graph' => $graph, 'from' => $id]))
            ->assertCreated()->assertJsonPath('version.number', 2);
    }

    public static function refusals(): array
    {
        $slug = 'Slug must be lower-case letters and digits in words joined by single hyphens, at most 64 characters.';
        $noSlug = 'Slug must be a non-empty string.';
        $noName = 'Name must be a non-empty string.';
        $longName = 'Name must be at most 255 characters.';

        return [
            'a slug with a capital' => [['slug' => 'Demo', 'name' => 'Demo'], $slug, ['slug' => $slug, 'name' => null]],
            'a slug with two hyphens together' => [['slug' => 'a--b', 'name' => 'Demo'], $slug, ['slug' => $slug, 'name' => null]],
            'a slug of 65 characters' => [['slug' => str_repeat('a', 65), 'name' => 'Demo'], $slug, ['slug' => $slug, 'name' => null]],
            'a slug with a final newline' => [['slug' => "demo\n", 'name' => 'Demo'], $slug, ['slug' => $slug, 'name' => null]],
            'an empty slug' => [['slug' => '', 'name' => 'Demo'], $noSlug, ['slug' => $noSlug, 'name' => null]],
            'no slug' => [['name' => 'Demo'], $noSlug, ['slug' => $noSlug, 'name' => null]],
            'a slug that is a number' => [['slug' => 5, 'name' => 'Demo'], $noSlug, ['slug' => $noSlug, 'name' => null]],
            'a slug that is a list' => [['slug' => ['demo'], 'name' => 'Demo'], $noSlug, ['slug' => $noSlug, 'name' => null]],
            'an empty name' => [['slug' => 'demo', 'name' => ''], $noName, ['slug' => null, 'name' => $noName]],
            'no name' => [['slug' => 'demo'], $noName, ['slug' => null, 'name' => $noName]],
            'a name that is a number' => [['slug' => 'demo', 'name' => 5], $noName, ['slug' => null, 'name' => $noName]],
            'a name of 256 characters' => [['slug' => 'demo', 'name' => str_repeat('é', 256)], $longName, ['slug' => null, 'name' => $longName]],
            'both wrong' => [['slug' => 'Demo', 'name' => ''], $slug, ['slug' => $slug, 'name' => $noName]],
            'both missing' => [[], $noSlug, ['slug' => $noSlug, 'name' => $noName]],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_is_a_422_with_its_sentence_by_field_and_stores_nothing(array $body, string $message, array $fields): void
    {
        $this->open();
        $before = $this->rows();

        $this->submit(json_encode($body === [] ? new \stdClass : $body))->assertStatus(422)
            ->assertExactJson(['message' => $message, 'fields' => $fields]);

        $this->assertSame($before, $this->rows());
    }

    public static function notObjects(): array
    {
        return [
            'a list' => ['[]'],
            'a string' => ['"demo"'],
            'a number' => ['5'],
            'null' => ['null'],
            'nothing' => [''],
            'broken JSON' => ['{"slug": '],
        ];
    }

    #[DataProvider('notObjects')]
    public function test_a_body_that_is_not_an_object_is_a_422_and_stores_nothing(string $body): void
    {
        $this->open();
        $before = $this->rows();

        $this->submit($body)->assertStatus(422)->assertExactJson(['message' => 'The body must be an object with a name and a slug.']);

        $this->assertSame($before, $this->rows());
    }

    public static function notJson(): array
    {
        return [
            'a form' => ['application/x-www-form-urlencoded', 'slug=demo&name=Demo'],
            'plain text holding JSON' => ['text/plain', '{"slug": "demo", "name": "Demo"}'],
            'no type' => ['', '{"slug": "demo", "name": "Demo"}'],
        ];
    }

    #[DataProvider('notJson')]
    public function test_a_body_that_is_not_sent_as_json_is_a_415(string $type, string $body): void
    {
        $this->open();

        $this->submit($body, $type)->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);

        $this->assertSame(0, Flow::query()->count());
    }

    public function test_a_slug_that_exists_is_refused_and_nothing_is_written(): void
    {
        $this->open();
        $this->make('demo', 'First')->assertCreated();
        $before = $this->rows();

        $this->make('demo', 'Second')->assertStatus(422)->assertExactJson([
            'message' => 'A flow with the slug demo already exists.',
            'fields' => ['slug' => 'A flow with the slug demo already exists.', 'name' => null],
        ]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_slug_that_the_database_holds_as_the_same_under_its_collation_is_one_flow(): void
    {
        $this->open();
        // A rule refuses a capital, so such a flow can only have been stored by other means.
        DB::table('plexus_flows')->insert(['slug' => 'Demo', 'name' => 'Capital', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->make('demo', 'Small');

        if (in_array(DB::connection(config('plexus.connection'))->getDriverName(), ['sqlite', 'pgsql'], true)) {
            // A binary comparison, as SQLite's and PostgreSQL's default collation: two slugs.
            $response->assertCreated();
            $this->assertSame(2, Flow::query()->count());
            $this->assertSame(1, Version::query()->count());
        } else {
            // The collation makes them one, and the answer says so, not that someone else was making it.
            $response->assertStatus(422)->assertExactJson([
                'message' => 'A flow with the slug demo already exists.',
                'fields' => ['slug' => 'A flow with the slug demo already exists.', 'name' => null],
            ]);
            $this->assertSame(1, Flow::query()->count());
            $this->assertSame(0, Version::query()->count());
        }
    }

    public function test_the_loser_of_two_at_once_is_told_to_try_again(): void
    {
        $this->open();
        $done = false;
        // Another request makes the same slug between this one's check and its insert.
        Flow::creating(function (Flow $flow) use (&$done) {
            if ($done) {
                return;
            }
            $done = true;
            DB::table('plexus_flows')->insert(['slug' => $flow->slug, 'name' => 'The winner', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->make('demo', 'The loser')->assertStatus(409)
            ->assertExactJson(['message' => 'Another flow was made at the same moment: try again.']);

        // Nothing of the loser's is left: no version, and no flow of its name.
        $this->assertSame(0, Version::query()->count());
        $this->assertSame(0, Flow::query()->where('name', 'The loser')->count());
    }

    public function test_the_loser_leaves_nothing_when_it_fails_after_its_flow_was_written(): void
    {
        $this->open();
        // The flow's row is written; the version's insert then meets a competing one.
        Version::creating(function () {
            throw new UniqueConstraintViolationException('sqlite', 'insert into plexus_versions', [], new \Exception('duplicate'));
        });

        $this->make('demo', 'The loser')->assertStatus(409)
            ->assertExactJson(['message' => 'Another flow was made at the same moment: try again.']);

        $this->assertSame(0, Flow::query()->where('slug', 'demo')->count());
        $this->assertSame(0, Flow::query()->count());
        $this->assertSame(0, Version::query()->count());
    }

    public function test_its_settings_read_as_those_of_a_flow_with_none_set(): void
    {
        $this->open();
        $this->make('demo', 'Demo')->assertCreated();
        $this->app->make(Plexus::class)->import([
            'plexus' => 1,
            'flow' => ['slug' => 'twin', 'name' => 'Demo'],
            'version' => ['graph' => ['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.chat']], 'edges' => []]],
        ]);

        $made = $this->getJson('/plexus/api/flows/demo')->assertOk()->json('flow');
        $imported = $this->getJson('/plexus/api/flows/twin')->assertOk()->json('flow');

        $this->assertNull($made['time_limit']);
        $this->assertNull($made['budget']);
        $this->assertSame($imported['time_limit'], $made['time_limit']);
        $this->assertSame($imported['budget'], $made['budget']);
        $this->assertSame($imported['cases'], $made['cases']);
    }

    public function test_it_needs_the_ability_to_edit(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => $user !== null && $user->getAuthIdentifier() === 1);

        $this->make()->assertForbidden();
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->make()->assertForbidden();
        $this->assertSame(0, Flow::query()->count());
        $this->actingAs(new GenericUser(['id' => 1]));
        $this->make()->assertCreated();
    }

    public function test_the_gates_are_asked_before_the_body(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);

        $this->submit('graph=1', 'text/plain')->assertForbidden();

        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);

        $this->submit('graph=1', 'text/plain')->assertForbidden();
        $this->assertSame(0, Flow::query()->count());
    }

    public function test_a_new_flow_holds_no_skill_and_never_reads_the_library(): void
    {
        $this->open();
        // Only what the request asks of the table, not the helper's dropping and putting back.
        $listening = false;
        $queries = [];
        DB::listen(function ($query) use (&$queries, &$listening) {
            if ($listening && str_contains($query->sql, 'plexus_skills')) {
                $queries[] = $query->sql;
            }
        });

        $saved = $this->withoutSkillsTable(function () use (&$listening) {
            $listening = true;
            $id = $this->make()->assertCreated()->json('version.id');
            $listening = false;

            return Version::query()->findOrFail($id)->skills;
        });

        $this->assertSame([], $queries);
        $this->assertNull($saved);
    }

    public function test_a_name_is_stored_as_given(): void
    {
        $this->open();

        $this->make('spaces', '   ')->assertCreated();

        $this->assertSame('   ', Flow::query()->where('slug', 'spaces')->firstOrFail()->name);
    }
}
