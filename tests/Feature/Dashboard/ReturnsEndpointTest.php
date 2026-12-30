<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

/** What a flow returns, as the dashboard reads it. */
class ReturnsEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    /**
     * Drafts the flow's next version: a manual trigger and outputs in a row, each with its data, or a flow trigger that
     * names the flow itself.
     *
     * @param  list<list<string>>  $outputs  the names of each output's data
     */
    private function drafted(string $slug, array $outputs, array $trigger = ['type' => 'trigger.manual']): Version
    {
        $nodes = [['id' => 'start'] + $trigger];
        $edges = [];
        $from = ['start', 'out'];
        foreach ($outputs as $index => $names) {
            // Every output but the last is passed through by a condition, which leaves it an ending of its own.
            $id = "out{$index}";
            $nodes[] = ['id' => "if{$index}", 'type' => 'condition', 'config' => ['cases' => [['port' => 'yes', 'path' => 'input.a', 'exists' => true]]]];
            $nodes[] = ['id' => $id, 'type' => 'output', 'config' => ['data' => array_fill_keys($names, 'x')]];
            $edges[] = ['from' => $from[0], 'port' => $from[1], 'to' => "if{$index}"];
            $edges[] = ['from' => "if{$index}", 'port' => 'yes', 'to' => $id];
            $from = ["if{$index}", 'else'];
        }
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $this->app->make(Registry::class));

        return Version::draft(Flow::bySlug($slug) ?? Flow::create(['slug' => $slug, 'name' => ucfirst($slug)]), $graph);
    }

    /** @return list<string> the paths the flow's read answers */
    private function paths(string $slug): array
    {
        return array_column($this->getJson("/plexus/api/flows/{$slug}/returns")->assertOk()->json('rows'), 'path');
    }

    // Fails without: the read's answer carrying the fields of a list of groups on its row.
    public function test_a_list_of_groups_is_answered_with_the_fields_of_one_item(): void
    {
        $items = ['type' => 'object', 'properties' => ['url' => ['type' => 'string']]];
        $output = ['type' => 'object', 'properties' => ['links' => ['type' => 'array', 'items' => $items]]];
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'sort', 'type' => 'agent', 'config' => ['instructions' => 'Sort it.', 'output' => $output]],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'sort']]], $this->app->make(Registry::class));
        Version::draft(Flow::create(['slug' => 'lister', 'name' => 'Lister']), $graph);

        $rows = collect($this->getJson('/plexus/api/flows/lister/returns')->assertOk()->json('rows'))->keyBy('path');

        $this->assertSame([['path' => 'url', 'type' => 'string']], $rows['structured.links']['fields']);
    }

    // Fails without: the read of the newest version, not of the active one, with both numbers and the keys in this order.
    public function test_the_newest_version_speaks_while_another_is_active(): void
    {
        $this->drafted('news', [['old']])->activate();
        $this->drafted('news', [['new']]);

        $body = $this->get('/plexus/api/flows/news/returns')->assertOk()->getContent();

        $this->assertSame(
            '{"version":2,"active":1,"endings":[{"node":"if0","type":"condition","says":true},{"node":"out0","type":"output","says":true}],"rows":['
            .'{"path":"text","type":"string","list":false,"ends":["out0"],"refused":null},'
            .'{"path":"fixed","type":"boolean","list":false,"ends":["out0"],"refused":null},'
            .'{"path":"new","type":"string","list":false,"ends":["out0"],"refused":null}]}',
            $body,
        );
    }

    // Fails without: a flow with no version answering no version, no active one and two empty lists.
    public function test_a_flow_with_no_version_answers_empty_lists(): void
    {
        Flow::create(['slug' => 'empty', 'name' => 'Empty']);

        $this->assertSame('{"version":null,"active":null,"endings":[],"rows":[]}', $this->get('/plexus/api/flows/empty/returns')->assertOk()->getContent());
    }

    // Fails without: a flow that starts at its own end reading its newest saved version, activated or not.
    public function test_a_flow_that_names_itself_reads_its_newest_saved_version(): void
    {
        $trigger = ['type' => 'trigger.flow', 'config' => ['flow' => 'loop', 'on' => ['done']]];
        $this->drafted('loop', [['first']], $trigger)->activate();
        $this->drafted('loop', [['second']], $trigger);

        $this->assertSame(['text', 'fixed', 'second'], $this->paths('loop'));
    }

    // Fails without: 404 with `Not found.` for a slug no flow has, one that differs by case among them.
    public function test_a_slug_no_flow_has_is_not_found(): void
    {
        $this->drafted('news', [['a']]);

        foreach (['missing', 'News'] as $slug) {
            $this->getJson("/plexus/api/flows/{$slug}/returns")->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    // Fails without: the route standing under viewPlexus alone.
    public function test_a_reader_may_read_it_and_one_without_view_plexus_may_not(): void
    {
        $this->drafted('news', [['a']]);

        $this->getJson('/plexus/api/flows/news/returns')->assertOk();

        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        $this->getJson('/plexus/api/flows/news/returns')->assertForbidden();
    }

    // Fails without: the graph being read from the version's one row, however many nodes it has.
    public function test_the_statements_are_the_same_for_a_small_graph_and_a_large_one(): void
    {
        $this->drafted('small', [])->activate();
        $this->drafted('large', array_fill(0, 9, ['a']))->activate();
        $this->drafted('small', []);
        $this->drafted('large', array_fill(0, 9, ['b']));

        $made = [];
        DB::listen(function (QueryExecuted $query) use (&$made) {
            $made[] = $query->sql;
        });
        $this->getJson('/plexus/api/flows/small/returns')->assertOk();
        $small = $made;
        $made = [];
        $this->getJson('/plexus/api/flows/large/returns')->assertOk();

        $this->assertCount(3, $small);
        $this->assertSame($small, $made);
    }
}
