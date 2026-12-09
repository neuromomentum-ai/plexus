<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;

class CompareEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WithoutForeignKeys;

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

    private function file(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
    }

    private function import(array $file): Version
    {
        return $this->app->make(Plexus::class)->import($file);
    }

    private function raw(Version $version, array $columns): void
    {
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update($columns);
    }

    /** @return array{0: Version, 1: Version} decide's version 1, and version 2 with another instruction and a node more */
    private function two(): array
    {
        $one = $this->import($this->file());
        $file = $this->file();
        $file['version']['graph']['nodes'][1]['config']['instructions'] = 'Decide, and be brief.';
        $file['version']['graph']['nodes'][2]['config']['cases'][] = ['port' => 'money', 'path' => 'nodes.decide.structured.kind', 'equals' => 'money'];
        $file['version']['graph']['nodes'][] = ['id' => 'money', 'type' => 'output', 'config' => ['text' => 'Money.']];
        $file['version']['graph']['edges'][] = ['from' => 'route', 'port' => 'money', 'to' => 'money'];

        return [$one, $this->import($file)];
    }

    /** @return array{0: Version, 1: Version} two versions of a flow of $count agents in a chain */
    private function chain(string $slug, int $count, string $instructions): array
    {
        $versions = [];
        foreach ([$instructions, $instructions.' And more.'] as $text) {
            $nodes = [['id' => 'start', 'type' => 'trigger.chat']];
            $edges = [];
            $previous = 'start';
            for ($i = 1; $i <= $count; $i++) {
                $nodes[] = ['id' => "n{$i}", 'type' => 'agent', 'config' => ['instructions' => $text]];
                $edges[] = ['from' => $previous, 'port' => 'out', 'to' => "n{$i}"];
                $previous = "n{$i}";
            }
            $versions[] = $this->import([
                'plexus' => 1,
                'flow' => ['slug' => $slug, 'name' => ucfirst($slug)],
                'version' => ['graph' => ['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], 'knowledge' => []],
            ]);
        }

        return $versions;
    }

    private function queries(string $path): int
    {
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count) {
            $count++;
        });
        $this->getJson($path)->assertOk();

        return $count;
    }

    public function test_the_comparison_is_answered_in_its_shape_from_the_other_to_this(): void
    {
        [$one, $two] = $this->two();

        $body = $this->getJson("/plexus/api/versions/{$two->getKey()}/compare/{$one->getKey()}")->assertOk()->assertHeader('Content-Type', 'application/json')->json('comparison');

        $this->assertSame(['from', 'to', 'flow', 'identical', 'same', 'nodes', 'edges', 'knowledge', 'components', 'skills'], array_keys($body));
        $this->assertSame(['id' => $one->getKey(), 'number' => 1, 'hash' => $one->hash], $body['from']);
        $this->assertSame(['id' => $two->getKey(), 'number' => 2, 'hash' => $two->hash], $body['to']);
        $this->assertSame(['slug' => 'decide', 'name' => 'Decide, then act'], $body['flow']);
        $this->assertFalse($body['same']);
        $this->assertSame([['id' => 'money', 'type' => 'output']], $body['nodes']['added']);
        $this->assertSame('decide', $body['nodes']['changed'][0]['id']);
        $this->assertSame(['instructions'], $body['nodes']['changed'][0]['settings'][0]['path']);
        $this->assertSame([['from' => 'route', 'port' => 'money', 'to' => 'money']], $body['edges']['added']);
    }

    public function test_the_order_of_the_two_decides_from_and_to(): void
    {
        [$one, $two] = $this->two();

        $back = $this->getJson("/plexus/api/versions/{$one->getKey()}/compare/{$two->getKey()}")->assertOk()->json('comparison');

        $this->assertSame(1, $back['to']['number']);
        $this->assertSame(2, $back['from']['number']);
        $this->assertSame([], $back['nodes']['added']);
        $this->assertSame([['id' => 'money', 'type' => 'output']], $back['nodes']['removed']);
        $this->assertSame([], $back['edges']['added']);
    }

    public function test_a_version_compared_with_itself_is_answered_as_the_same(): void
    {
        [$one] = $this->two();

        $body = $this->getJson("/plexus/api/versions/{$one->getKey()}/compare/{$one->getKey()}")->assertOk()->json('comparison');

        $this->assertTrue($body['same']);
        $this->assertTrue($body['identical']);
        $this->assertSame($body['from'], $body['to']);
        $this->assertSame(5, $body['nodes']['unchanged']);
    }

    public function test_identical_is_true_exactly_when_the_two_stored_hashes_are_one_string(): void
    {
        [$one, $two] = $this->two();
        $path = "/plexus/api/versions/{$two->getKey()}/compare/{$one->getKey()}";

        $this->assertFalse($this->getJson($path)->assertOk()->json('comparison.identical'));

        // Only knowledge of a key the comparison reads alike differs, and the hashes are told apart: not identical.
        $file = $this->file();
        $file['flow']['slug'] = 'apart';
        $a = $this->import($file);
        $file['version']['knowledge']['site']['documents'][0] += ['note' => 'kept beside the text'];
        $b = $this->import($file);
        $this->raw($b, ['knowledge' => json_encode($a->knowledge)]);
        $body = $this->getJson("/plexus/api/versions/{$b->getKey()}/compare/{$a->getKey()}")->assertOk()->json('comparison');
        $this->assertTrue($body['same']);
        $this->assertFalse($body['identical']);
    }

    public function test_versions_of_two_flows_are_refused(): void
    {
        [$one] = $this->two();
        $file = $this->file();
        $file['flow']['slug'] = 'other';
        $other = $this->import($file);

        $this->getJson("/plexus/api/versions/{$one->getKey()}/compare/{$other->getKey()}")
            ->assertStatus(422)->assertExactJson(['message' => 'The two versions are of different flows.']);
    }

    public function test_an_unknown_or_malformed_id_is_not_found(): void
    {
        [$one] = $this->two();
        $id = $one->getKey();

        foreach (["{$id}/compare/9999", "9999/compare/{$id}", "{$id}/compare/abc", "abc/compare/{$id}", "{$id}/compare/1x", "{$id}/compare/-1", "{$id}/compare/99999999999999999999"] as $path) {
            $this->getJson("/plexus/api/versions/{$path}")->assertNotFound();
        }
    }

    public function test_the_routes_do_not_swallow_each_other(): void
    {
        [$one, $two] = $this->two();

        $this->getJson("/plexus/api/versions/{$one->getKey()}")->assertOk()->assertJsonStructure(['version']);
        $this->assertSame('plexus.api.versions.show', Route::currentRouteName());
        $this->getJson("/plexus/api/versions/{$one->getKey()}/compare/{$two->getKey()}")->assertOk()->assertJsonStructure(['comparison']);
        $this->assertSame('plexus.api.versions.compare', Route::currentRouteName());
        $this->getJson("/plexus/api/versions/{$one->getKey()}/compare")->assertNotFound();
        $this->assertSame('plexus.api.missing', Route::currentRouteName());
        $this->getJson("/plexus/api/versions/{$one->getKey()}/compare/{$two->getKey()}/more")->assertNotFound();
        $this->assertSame('plexus.api.missing', Route::currentRouteName());
    }

    public function test_it_needs_the_ability_to_view(): void
    {
        [$one, $two] = $this->two();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson("/plexus/api/versions/{$two->getKey()}/compare/{$one->getKey()}")->assertForbidden();
    }

    public function test_versions_of_unregistered_node_types_are_compared(): void
    {
        [$one, $two] = $this->two();
        foreach ([$one, $two] as $version) {
            $graph = $version->graph;
            $graph['nodes'][1]['type'] = 'host.gone';
            $this->raw($version, ['graph' => json_encode($graph)]);
        }

        $body = $this->getJson("/plexus/api/versions/{$two->getKey()}/compare/{$one->getKey()}")->assertOk()->json('comparison');

        $this->assertSame('host.gone', $body['nodes']['changed'][0]['type']);
    }

    public function test_a_flow_that_is_gone_answers_with_no_slug_and_no_name(): void
    {
        [$one, $two] = $this->two();
        $this->withoutForeignKeys(function () use ($one, $two) {
            foreach ([$one, $two] as $version) {
                $this->raw($version, ['flow_id' => 9999]);
            }
        });

        $body = $this->getJson("/plexus/api/versions/{$two->getKey()}/compare/{$one->getKey()}")->assertOk()->json('comparison');

        $this->assertSame(['slug' => null, 'name' => null], $body['flow']);
    }

    public function test_the_queries_are_the_two_versions_and_the_flow_whatever_the_size(): void
    {
        $small = $this->chain('small', 3, 'Short.');
        $large = $this->chain('large', 60, str_repeat('Long instructions. ', 300));

        $a = $this->queries("/plexus/api/versions/{$small[1]->getKey()}/compare/{$small[0]->getKey()}");
        $b = $this->queries("/plexus/api/versions/{$large[1]->getKey()}/compare/{$large[0]->getKey()}");

        $this->assertSame(3, $a);
        $this->assertSame(3, $b);
    }

    public function test_the_answer_holds_no_document_text(): void
    {
        $one = $this->import($this->file());
        $file = $this->file();
        $file['version']['knowledge']['site']['documents'][0]['text'] = 'A recognisable sentence about Zanzibar pricing.';
        $two = $this->import($file);

        $response = $this->getJson("/plexus/api/versions/{$two->getKey()}/compare/{$one->getKey()}")->assertOk();

        $this->assertSame([['base' => 'site', 'document' => 'Services.txt']], $response->json('comparison.knowledge.changed'));
        $this->assertStringNotContainsString('Zanzibar', $response->getContent());
        $this->assertStringNotContainsString('We build agent flows', $response->getContent());
    }

    public function test_a_config_nested_as_deep_as_stored_json_goes_is_answered(): void
    {
        [$one, $two] = $this->two();
        $deep = 'x';
        for ($i = 0; $i < 507; $i++) {
            $deep = ['k' => $deep];
        }
        $graph = $two->graph;
        $graph['nodes'][1]['config']['deep'] = $deep;
        try {
            $this->raw($two, ['graph' => json_encode($graph, depth: 600)]);
        } catch (QueryException) {
            $this->markTestSkipped('This database refuses stored JSON nested this deep, so no row can hold it.');
        }

        $response = $this->getJson("/plexus/api/versions/{$two->getKey()}/compare/{$one->getKey()}")->assertOk();

        $setting = collect(json_decode($response->getContent(), true, 1024)['comparison']['nodes']['changed'][0]['settings'])->firstWhere('path', ['deep']);
        $depth = 0;
        for ($value = $setting['now']; is_array($value); $value = $value['k']) {
            $depth++;
        }
        $this->assertSame(507, $depth);
    }

    public function test_a_number_keeps_its_fraction_and_a_list_stays_a_list(): void
    {
        $one = $this->import($this->file());
        $file = $this->file();
        $file['version']['graph']['nodes'][1]['config']['instructions'] = 'Another.';
        $two = $this->import($file);
        $graph = $two->graph;
        $graph['nodes'][1]['config']['temperature'] = 1.0;
        $this->raw($two, ['graph' => json_encode($graph, JSON_PRESERVE_ZERO_FRACTION)]);

        $content = $this->getJson("/plexus/api/versions/{$two->getKey()}/compare/{$one->getKey()}")->assertOk()->getContent();

        $this->assertStringContainsString('"now":1.0', $content);
        $this->assertStringContainsString('"removed":[]', $content);
    }

    public function test_the_skills_two_versions_hold_are_compared_by_their_stored_copies_and_never_the_library(): void
    {
        [$one, $two] = $this->two();
        $copy = fn (string $instructions) => ['description' => 'Drafts a message.', 'instructions' => $instructions, 'tools' => []];
        $this->raw($one, ['skills' => json_encode(['draft-message' => $copy('Write it short.'), 'old-pricing' => $copy('Old prices.')])]);
        $this->raw($two, ['skills' => json_encode(['draft-message' => $copy('Write it shorter.')])]);
        DB::listen(function (QueryExecuted $query) {
            $this->assertDoesNotMatchRegularExpression('/plexus_skills/', $query->sql);
        });

        $body = $this->getJson("/plexus/api/versions/{$two->getKey()}/compare/{$one->getKey()}")->assertOk()->json('comparison');

        $this->assertSame([
            ['name' => 'draft-message', 'change' => 'changed', 'parts' => ['text'], 'before' => 'Write it short.', 'after' => 'Write it shorter.'],
            ['name' => 'old-pricing', 'change' => 'removed', 'parts' => [], 'before' => null, 'after' => null],
        ], $body['skills']);
    }

    public function test_two_versions_that_differ_only_in_their_skills_are_not_the_same(): void
    {
        [$a, $b] = $this->two();
        // Everything else of the second as the first's.
        $this->raw($b, [
            'graph' => json_encode($a->graph), 'knowledge' => json_encode($a->knowledge), 'host' => json_encode($a->host),
            'skills' => json_encode(['draft-message' => ['description' => 'D.', 'instructions' => 'I.', 'tools' => []]]),
        ]);
        $this->assertTrue($this->getJson("/plexus/api/versions/{$a->getKey()}/compare/{$a->getKey()}")->json('comparison.same'));

        $body = $this->getJson("/plexus/api/versions/{$b->getKey()}/compare/{$a->getKey()}")->assertOk()->json('comparison');

        $this->assertFalse($body['same']);
        $this->assertSame([['name' => 'draft-message', 'change' => 'added', 'parts' => [], 'before' => null, 'after' => null]], $body['skills']);
    }
}
