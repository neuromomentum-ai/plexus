<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Checks;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\ManualTrigger;
use NeuroMomentum\Plexus\Nodes\ToolNode;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PortableTest extends TestCase
{
    use CallingFlow;
    use RefreshDatabase;

    private function file(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
    }

    private function portable(): Portable
    {
        return $this->app->make(Portable::class);
    }

    private function problems(array $file): array
    {
        try {
            $this->portable()->import($file);
        } catch (InvalidGraph $error) {
            return $error->problems();
        }
        $this->fail('The import should have been refused.');
    }

    public function test_a_file_imports_to_version_one_and_exports_with_its_hash()
    {
        $version = $this->portable()->import($this->file());
        $exported = $this->portable()->export($version);

        $this->assertSame(1, $version->number);
        $this->assertSame('draft', $version->state);
        $this->assertNull($version->flow->active_version_id);
        $this->assertSame('Decide, then act', $version->flow->name);
        $this->assertSame(Portable::hash($version->graph, $version->knowledge), $exported['hash']);
        $this->assertSame(1, $exported['plexus']);
        $this->assertEquals(['slug' => 'decide', 'name' => 'Decide, then act', 'settings' => new \stdClass], $exported['flow']);
        $this->assertSame('{}', json_encode($exported['flow']['settings']));
        $this->assertEquals($this->file()['version']['knowledge'], $exported['version']['knowledge']);
        $this->assertSame($this->file()['version']['note'], $exported['version']['note']);
    }

    public function test_importing_an_export_is_the_same_version()
    {
        $first = $this->portable()->import($this->file());
        $again = $this->portable()->import($this->portable()->export($first));

        $this->assertTrue($first->is($again));
        $this->assertSame(1, Version::count());
    }

    public function test_a_known_slug_gains_a_version_and_keeps_its_name()
    {
        $this->portable()->import($this->file());
        $changed = $this->file();
        $changed['flow']['name'] = 'Another name';
        $changed['version']['graph']['nodes'][3]['config']['text'] = 'No.';

        $second = $this->portable()->import($changed);

        $this->assertSame(2, $second->number);
        $this->assertSame(1, Flow::count());
        $this->assertSame('Decide, then act', Flow::first()->name);
    }

    public function test_a_source_is_resolved_once_and_the_documents_are_stored()
    {
        $text = 'first';
        $this->app->make(Registry::class)->source('site_docs', fn () => [['name' => 'A.txt', 'text' => $text]]);
        $file = $this->file();
        $file['version']['knowledge'] = ['site' => ['driver' => 'in_context', 'source' => 'site_docs']];

        $version = $this->portable()->import($file);
        $text = 'second';

        $this->assertSame([['name' => 'A.txt', 'text' => 'first']], $version->fresh()->knowledge['site']['documents']);
        $this->assertSame('site_docs', $version->fresh()->knowledge['site']['source']);
    }

    public function test_a_faulty_file_stores_nothing_and_names_every_problem()
    {
        $file = $this->file();
        $file['plexus'] = 2;
        $file['version']['knowledge'] = ['site' => ['driver' => 'vector']];
        $file['version']['graph']['nodes'][3]['type'] = 'nonsense';

        $problems = $this->problems($file);

        $this->assertCount(3, $problems);
        $this->assertContains('plexus must be 1', $problems);
        $this->assertSame(0, Flow::count());
        $this->assertSame(0, Version::count());
    }

    public function test_missing_keys_and_unknown_sources_are_problems()
    {
        $problems = $this->problems(['plexus' => 1, 'flow' => ['slug' => ''], 'version' => ['knowledge' => ['a' => ['driver' => 'in_context', 'source' => 'ghost'], 'b' => ['driver' => 'in_context']]]]);

        $this->assertContains('flow.slug must be a non-empty string', $problems);
        $this->assertContains('flow.name must be a non-empty string', $problems);
        $this->assertContains('version.graph must be an object', $problems);
        $this->assertContains('knowledge "a": source "ghost" is not registered', $problems);
        $this->assertContains('knowledge "b" needs documents or a source', $problems);
        $this->assertSame(0, Flow::count());
    }

    public function test_a_tampered_hash_is_refused_and_a_true_one_accepted()
    {
        $version = $this->portable()->import($this->file());
        $exported = $this->portable()->export($version);
        $exported['version']['graph']['nodes'][3]['config']['text'] = 'Tampered.';

        $this->assertSame(["The file's hash is not its content's."], $this->problems($exported));
        $this->assertSame(1, Version::count());
    }

    /**
     * A file hashed with its keys sorted by ksort()'s default. Where a level holds two numeric keys, here knowledge
     * named "9" and "10", that hash is not the one taken now; the file still verifies, and the same file changed behind
     * that hash is still refused.
     */
    public function test_a_file_hashed_in_the_old_key_order_still_verifies_and_a_tampered_one_is_refused()
    {
        $old = function (array $value) use (&$old): array {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $old($item);
                }
            }
            if (! array_is_list($value)) {
                ksort($value, SORT_REGULAR);
            }

            return $value;
        };
        $file = $this->file();
        $base = fn (string $text) => ['driver' => 'in_context', 'documents' => [['name' => "{$text}.txt", 'text' => $text]]];
        $file['version']['knowledge'] = ['9' => $base('nine'), '10' => $base('ten')] + $file['version']['knowledge'];
        $graph = Graph::fromArray($file['version']['graph'], $this->app->make(Registry::class))->toArray();
        $content = $old(['graph' => $graph, 'knowledge' => $file['version']['knowledge']]);
        $file['hash'] = hash('sha256', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->assertNotSame(Portable::hash($graph, $file['version']['knowledge']), $file['hash'], 'the old order is not the order of bytes');

        $tampered = $file;
        $tampered['version']['graph']['nodes'][3]['config']['text'] = 'Tampered.';
        $this->assertSame(["The file's hash is not its content's."], $this->problems($tampered));

        $version = $this->portable()->import($file);
        $unhashed = $file;
        unset($unhashed['hash']);
        $this->assertTrue($version->is($this->portable()->import($unhashed)));
        $this->assertSame(Portable::hash($version->graph, $version->knowledge), $this->portable()->export($version)['hash']);
    }

    /**
     * A file exported under ksort()'s default order, where a level holds a cycle ("2e1" before "1e3" as numbers, "1e3"
     * before "1f" before "2e1" as text) and a tie ("0e2" and "0e1"). The hash is reproduced only from the file's own
     * order; it verifies, and a tampered file is refused.
     */
    public function test_a_file_the_old_export_wrote_with_a_cycle_and_a_tie_of_numeric_keys_still_verifies()
    {
        // Canonical::sorted() and Canonical::json() as they sorted: ksort()'s default at every level.
        $old = function (array $value) use (&$old): array {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $old($item);
                }
            }
            if (! array_is_list($value)) {
                ksort($value, SORT_REGULAR);
            }

            return $value;
        };
        $odd = ['2e1', '1e3', '1f', '0e2', '0e1'];
        $first = $this->file();
        foreach ($odd as $key) {
            $first['version']['graph']['nodes'][1]['config']['output']['properties'][$key] = ['type' => 'string'];
            $first['version']['knowledge'][$key] = ['driver' => 'in_context', 'documents' => [['name' => "{$key}.txt", 'text' => $key]]];
        }

        // What the old import stored: Graph::toArray() sorted the graph as ksort() does by default, from the order of
        // the file it was given; the knowledge as Portable::knowledge() resolves it, in the file's order. The old
        // export wrote both as stored, and hashed them with Canonical::json(), which sorted them so once more.
        $graph = Graph::fromArray($first['version']['graph'], $this->app->make(Registry::class));
        $stored = $old(['schema' => 1, 'nodes' => $graph->nodes(), 'edges' => $graph->toArray()['edges']]);
        $knowledge = array_map(fn (array $entry) => ['documents' => $entry['documents']] + $entry, $first['version']['knowledge']);
        $file = $first;
        $file['version']['graph'] = $stored;
        $file['version']['knowledge'] = $knowledge;
        $file['hash'] = hash('sha256', json_encode($old(['graph' => $stored, 'knowledge' => $knowledge]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $file = json_decode(json_encode($file, JSON_THROW_ON_ERROR), true);

        // The nodes are sorted by id: answered, decide, declined, route, start.
        $this->assertSame('decide', $file['version']['graph']['nodes'][1]['id']);
        $properties = array_map('strval', array_keys($file['version']['graph']['nodes'][1]['config']['output']['properties']));
        $this->assertSame(['0e2', '0e1', '2e1', '1e3', '1f', 'kind', 'lang', 'text'], $properties, 'the old order holds the cycle and the tie');
        $this->assertNotSame(Portable::hash($graph->toArray(), $knowledge), $file['hash'], 'the old order is not the order of bytes');

        $tampered = $file;
        $tampered['version']['graph']['nodes'][1]['config']['output']['properties']['1f']['type'] = 'number';
        $this->assertSame(["The file's hash is not its content's."], $this->problems($tampered));

        $version = $this->portable()->import($file);
        $unhashed = $file;
        unset($unhashed['hash']);
        $this->assertTrue($version->is($this->portable()->import($unhashed)));
        $this->assertSame(Portable::hash($version->graph, $version->knowledge), $this->portable()->export($version)['hash']);
    }

    public function test_a_knowledge_base_from_a_source_exports_and_imports_as_the_same_version()
    {
        $this->app->make(Registry::class)->source('site_docs', fn () => [['name' => 'A.txt', 'text' => 'first']]);
        $file = $this->file();
        $file['version']['knowledge'] = ['site' => ['driver' => 'in_context', 'source' => 'site_docs']];

        $first = $this->portable()->import($file);
        $again = $this->portable()->import($this->portable()->export($first));

        $this->assertTrue($first->is($again));
        $this->assertSame(1, Version::count());
    }

    public function test_documents_must_be_named_texts_and_a_failing_source_is_a_problem()
    {
        $this->app->make(Registry::class)->source('broken', fn () => throw new \RuntimeException('disk gone'));
        $file = $this->file();
        $file['version']['knowledge'] = [
            'a' => ['driver' => 'in_context', 'documents' => 'text'],
            'b' => ['driver' => 'in_context', 'documents' => [['name' => 'x']]],
            'c' => ['driver' => 'in_context', 'documents' => [['name' => 'x', 'text' => 5]]],
            'd' => ['driver' => 'in_context', 'documents' => ['plain']],
            'e' => ['driver' => 'in_context', 'source' => 'broken'],
        ];

        $problems = $this->problems($file);

        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->assertContains("knowledge \"{$name}\": documents must be a list of objects with a string name and text", $problems);
        }
        $this->assertContains('knowledge "e": source "broken" failed: disk gone', $problems);
        $this->assertSame(0, Flow::count());
    }

    public function test_an_invalid_graph_names_an_unknown_type_a_missing_port_and_a_shared_port()
    {
        $file = $this->file();
        $file['version']['graph']['nodes'][3]['type'] = 'nonsense';
        $file['version']['graph']['edges'][] = ['from' => 'start', 'port' => 'ghost', 'to' => 'route'];
        $file['version']['graph']['edges'][] = ['from' => 'decide', 'port' => 'out', 'to' => 'answered'];

        $problems = $this->problems($file);

        $this->assertCount(3, $problems, implode(' | ', $problems));
        $this->assertSame(0, Flow::count());
        $this->assertSame(0, Version::count());
    }

    public function test_an_export_imports_where_the_component_versions_differ()
    {
        $registry = $this->app->make(Registry::class);
        $registry->version('engine', '0.1.0');
        $first = $this->portable()->import($this->file());
        $exported = $this->portable()->export($first);

        $registry->version('engine', '0.2.0');
        $again = $this->portable()->import($exported);

        $this->assertSame(2, $again->number);
        $this->assertNotSame($first->hash, $again->hash);
        $this->assertSame($exported['hash'], $this->portable()->export($again)['hash']);
    }

    // Fails without: a case's approvals written by an export and read back whole by an import.
    public function test_a_flow_files_cases_carry_their_approvals_through_export_and_import()
    {
        $approvals = ['review' => [['answer' => 'no', 'note' => 'Shorter.'], ['answer' => 'yes']]];
        $cases = $this->cases();
        $cases['cases'][0]['approvals'] = $approvals;
        $file = $this->file();
        $file['cases'] = $cases;
        unset($file['hash']);

        $this->portable()->import($file);
        $exported = $this->roundTripped($this->portable()->export(Version::first()));
        $this->assertSameStored($approvals, $exported['cases']['cases'][0]['approvals']);

        $exported['flow']['slug'] = 'decide-again';
        $this->portable()->import($exported);
        $this->assertSameStored($approvals, Flow::bySlug('decide-again')->cases['cases'][0]['approvals']);
    }

    // Fails without: a case's subflows written by an export and read back whole by an import.
    public function test_a_flow_files_cases_carry_their_subflows_through_export_and_import()
    {
        $subflows = ['note' => ['refused', 'failed']];
        $file = $this->file();
        $file['cases'] = $this->cases();
        $file['cases']['cases'][0]['subflows'] = $subflows;
        unset($file['hash']);

        $this->portable()->import($file);
        $exported = $this->roundTripped($this->portable()->export(Version::first()));
        $this->assertSameStored($subflows, $exported['cases']['cases'][0]['subflows']);

        $exported['flow']['slug'] = 'decide-again';
        $this->portable()->import($exported);
        $this->assertSameStored($subflows, Flow::bySlug('decide-again')->cases['cases'][0]['subflows']);
    }

    public function test_the_hash_of_a_version_drafted_from_decide_is_pinned()
    {
        $this->assertSame('83bcc214141499ee40dc32d33c89c32974a1662e28809e2814c7487d1419e06a', $this->portable()->import($this->file())->hash);
    }

    public function test_the_files_hash_covers_the_graph_and_the_knowledge_and_not_the_layout()
    {
        $file = $this->file();
        $file['version']['graph']['nodes'][0]['position'] = ['x' => 5, 'y' => 6];
        $exported = $this->portable()->export($this->portable()->import($file));

        $this->assertSame(['x' => 5, 'y' => 6], $exported['version']['graph']['nodes'][array_search('start', array_column($exported['version']['graph']['nodes'], 'id'))]['position']);
        $moved = $exported;
        $moved['version']['graph']['nodes'][0]['position'] = ['x' => 50, 'y' => 60];
        $this->assertSame(1, $this->portable()->import($moved)->number);

        $changed = $exported;
        $changed['version']['knowledge']['site']['documents'][0]['text'] = 'Changed.';
        $this->assertSame(["The file's hash is not its content's."], $this->problems($changed));
    }

    public function test_an_export_writes_no_position_for_a_node_nobody_placed()
    {
        $file = $this->file();
        $file['version']['graph']['nodes'][0]['position'] = ['x' => 5, 'y' => 6];
        $exported = $this->portable()->export($this->portable()->import($file));

        foreach ($exported['version']['graph']['nodes'] as $node) {
            $this->assertSame($node['id'] === $file['version']['graph']['nodes'][0]['id'], array_key_exists('position', $node), $node['id']);
        }
    }

    public function test_an_export_of_a_version_from_before_writes_no_positions()
    {
        $version = $this->portable()->import($this->file());
        $version->layout = array_fill_keys(array_column($version->graph['nodes'], 'id'), ['x' => 0, 'y' => 0]);
        $version->saveQuietly();

        foreach ($this->portable()->export($version->fresh())['version']['graph']['nodes'] as $node) {
            $this->assertArrayNotHasKey('position', $node);
        }
    }

    public function test_importing_the_same_file_again_leaves_a_version_from_before_as_it_was()
    {
        $version = $this->portable()->import($this->file());
        $version->update(['layout' => array_fill_keys(array_column($version->graph['nodes'], 'id'), ['x' => 0, 'y' => 0])]);
        $row = fn () => (array) $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->first();
        $before = $row();

        $this->travel(1)->hours();
        $again = $this->portable()->import($this->file());

        $this->assertTrue($version->is($again));
        $this->assertSame(1, $version->flow->versions()->count());
        $this->assertSame($before, $row());
    }

    public function test_importing_a_file_with_every_node_at_the_origin_leaves_an_arranged_version_as_it_was()
    {
        $version = $this->portable()->import($this->file());
        $version->update(['layout' => ['decide' => ['x' => 480, 'y' => 120], 'start' => ['x' => 10, 'y' => 20]]]);
        $row = fn () => (array) $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->first();
        $before = $row();

        $file = $this->file();
        foreach (array_keys($file['version']['graph']['nodes']) as $index) {
            $file['version']['graph']['nodes'][$index]['position'] = ['x' => 0, 'y' => 0];
        }
        $this->travel(1)->hours();
        $again = $this->portable()->import($file);

        $this->assertTrue($version->is($again));
        $this->assertSame($before, $row());
    }

    public function test_an_export_and_its_import_keep_the_positions_given()
    {
        $file = $this->file();
        $file['version']['graph']['nodes'][0]['position'] = ['x' => 5, 'y' => 6];
        $id = $file['version']['graph']['nodes'][0]['id'];

        $exported = $this->portable()->export($this->portable()->import($file));
        $this->assertSame(['x' => 5, 'y' => 6], $exported['version']['graph']['nodes'][array_search($id, array_column($exported['version']['graph']['nodes'], 'id'))]['position']);

        $other = Flow::create(['slug' => 'elsewhere', 'name' => 'Elsewhere']);
        $exported['flow']['slug'] = 'elsewhere';
        $again = $this->portable()->import($exported);
        $this->assertSame($other->getKey(), $again->flow_id);
        $this->assertSame([$id => ['x' => 5, 'y' => 6]], $again->fresh()->layout);
    }

    public function test_an_empty_config_and_empty_knowledge_are_exported_as_objects()
    {
        $file = $this->file();
        $file['version']['knowledge'] = [];
        $file['version']['graph']['nodes'][1]['config']['knowledge'] = [];
        $exported = $this->portable()->export($this->portable()->import($file));

        $decoded = json_decode(json_encode($exported));

        $this->assertInstanceOf(\stdClass::class, $decoded->version->knowledge);
        foreach ($decoded->version->graph->nodes as $node) {
            $this->assertInstanceOf(\stdClass::class, $node->config, "The config of {$node->id}.");
        }
        $this->assertTrue($this->portable()->import($exported)->is(Version::first()));
    }

    public function test_a_slug_must_be_lower_case_words_joined_by_hyphens()
    {
        foreach (["decide\n", 'Decide', 'decide flow', 'decide_flow', '-decide', 'decide-', 'a--b', str_repeat('a', 65)] as $slug) {
            $file = $this->file();
            $file['flow']['slug'] = $slug;
            $this->assertSame(['flow.slug must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'], $this->problems($file), $slug);
        }

        $file = $this->file();
        $file['flow']['slug'] = 'decide-2-'.str_repeat('a', 55);
        $this->assertSame(64, strlen($file['flow']['slug']));
        $this->assertSame(1, $this->portable()->import($file)->number);
    }

    public function test_what_an_import_says_of_a_slug_and_a_name_is_pinned()
    {
        $slugRule = 'flow.slug must be lower-case letters and digits in words joined by single hyphens, at most 64 characters';
        $cases = [
            'a capital' => ['Decide', 'Decide', [$slugRule]],
            'an empty slug' => ['', 'Decide', ['flow.slug must be a non-empty string']],
            'a slug that is not a string' => [5, 'Decide', ['flow.slug must be a non-empty string']],
            'an empty name' => ['decide', '', ['flow.name must be a non-empty string']],
            'a name of 256 characters' => ['decide', str_repeat('a', 256), ['flow.name must be at most 255 characters']],
            'both wrong' => ['Decide', '', [$slugRule, 'flow.name must be a non-empty string']],
            'an empty slug and a long name' => ['', str_repeat('é', 256), ['flow.slug must be a non-empty string', 'flow.name must be at most 255 characters']],
        ];

        foreach ($cases as $label => [$slug, $name, $expected]) {
            $file = $this->file();
            $file['flow']['slug'] = $slug;
            $file['flow']['name'] = $name;
            $this->assertSame($expected, $this->problems($file), $label);
        }

        $file = $this->file();
        $file['flow']['name'] = str_repeat('é', 255);
        $this->assertSame(1, $this->portable()->import($file)->number);
    }

    public function test_the_slug_and_name_sentences_keep_their_place_among_a_files_other_problems()
    {
        $file = $this->file();
        $file['plexus'] = 2;
        $file['flow']['slug'] = 'Decide';
        $file['flow']['name'] = '';
        $file['flow']['settings'] = [1, 2];

        $this->assertSame([
            'plexus must be 1',
            'flow.slug must be lower-case letters and digits in words joined by single hyphens, at most 64 characters',
            'flow.name must be a non-empty string',
            'flow.settings must be an object',
        ], $this->problems($file));
    }

    public function test_settings_travel_in_an_export_but_not_in_its_hash()
    {
        $version = $this->portable()->import($this->file());
        $bare = $this->portable()->export($version)['hash'];
        $settings = ['time_limit' => 35, 'refused' => ['rate' => 'Slow down.']];
        $version->flow->update(['settings' => $settings]);

        $exported = $this->portable()->export($version->fresh());

        $this->assertSameStored($settings, $exported['flow']['settings']);
        $this->assertSame($bare, $exported['hash']);
    }

    public function test_an_import_sets_settings_only_when_it_creates_the_flow()
    {
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 20];
        $created = $this->portable()->import($file);
        $this->assertSame(['time_limit' => 20], $created->flow->fresh()->settings);

        $file['flow']['settings'] = ['time_limit' => 99];
        $file['version']['note'] = 'again';
        $this->portable()->import($file);
        $this->assertSame(['time_limit' => 20], Flow::first()->settings);
    }

    // Fails without: `chain_budget` as a known key of Settings, with its check
    public function test_a_flow_file_carries_the_chain_budget(): void
    {
        $file = $this->file();
        $file['flow']['settings'] = ['chain_budget' => 0.5];

        $version = $this->portable()->import($file);

        $this->assertSame(0.5, $version->flow->fresh()->settings['chain_budget']);
        $this->assertSame(0.5, ((array) $this->portable()->export($version)['flow']['settings'])['chain_budget']);
    }

    // Fails without: the check of `chain_budget` in Settings, which an import asks
    public function test_a_flow_file_with_an_unsound_chain_budget_is_refused(): void
    {
        $file = $this->file();
        $file['flow']['settings'] = ['chain_budget' => 0];

        $this->assertContains('settings.chain_budget must be a number above 0', $this->problems($file));
        $this->assertSame(0, Flow::count());
    }

    public function test_bad_settings_in_a_file_are_problems_and_store_nothing()
    {
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 0, 'mystery' => true];

        $problems = $this->problems($file);

        $this->assertContains('settings.time_limit must be an integer from 1 to 600', $problems);
        $this->assertContains('settings.mystery is not a known key', $problems);
        $this->assertSame(0, Flow::count());
    }

    private function decide(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    private function cases(array $change = []): array
    {
        return $change + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
    }

    /** The decide flow imported, its cases (one run) stored and played rightly: the version is passed. Returns [version, file]. */
    private function passedWithItsFile(): array
    {
        $version = $this->portable()->import($this->file());
        $this->app->make(Plexus::class)->cases('decide', $this->cases(['runs' => 1]));
        $this->app->instance(Caller::class, new FakeCaller(
            $this->decide('decline'), $this->decide('decline'), $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->decide('answer', 'A flow of 3 steps is quick.'),
        ));
        $this->app->make(Evaluator::class)->play($version);
        $this->assertSame('passed', $version->fresh()->state);

        return [$version, $this->roundTripped($this->portable()->export($version->fresh()))];
    }

    /** What a file is after it was written and read: JSON, with objects as arrays. */
    private function roundTripped(array $file): array
    {
        return json_decode(json_encode($file), true);
    }

    /** A hand-edited file whose hash was made again, so only the carried evaluation's own checks can refuse it. */
    private function rehashed(array $file, Version $version): array
    {
        $file['hash'] = Portable::hash($version->graph, $version->knowledge, $file['cases'], $file['evaluation']);

        return $file;
    }

    public function test_a_file_without_cases_or_an_evaluation_exports_without_them_and_keeps_its_old_hash()
    {
        $version = $this->portable()->import($this->file());
        $exported = $this->portable()->export($version);

        $this->assertNull($exported['cases']);
        $this->assertNull($exported['evaluation']);
        $this->assertSame(Portable::hash($version->graph, $version->knowledge), $exported['hash']);
        $this->assertSame([], array_diff_key($this->file(), ['hash' => 1, 'flow' => 1, 'version' => 1, 'plexus' => 1]));
        $this->assertTrue($this->portable()->import($this->file())->is($version), 'A file from before cases and evaluations still imports.');
        $this->assertNull($this->portable()->importReport($this->file())[1]);
    }

    /** The file with the node `decide` renamed `ask`, its edges moved and nothing else. */
    private function staleFile(): array
    {
        $file = $this->file();
        foreach ($file['version']['graph']['nodes'] as &$node) {
            $node['id'] = $node['id'] === 'decide' ? 'ask' : $node['id'];
        }
        unset($node);
        foreach ($file['version']['graph']['edges'] as &$edge) {
            $edge['from'] = $edge['from'] === 'decide' ? 'ask' : $edge['from'];
            $edge['to'] = $edge['to'] === 'decide' ? 'ask' : $edge['to'];
        }
        unset($edge);

        return $file;
    }

    public function test_a_file_with_a_stale_reading_is_imported_and_reports_a_note_for_each_in_node_order()
    {
        [$version, $line, $notes] = $this->portable()->importReport($this->staleFile());

        $this->assertSame('draft', $version->state);
        $this->assertNull($line);
        $this->assertSame([
            'route reads nodes.decide.structured.kind, and the graph has no node decide.',
            'answered reads nodes.decide.structured.text, and the graph has no node decide.',
        ], $notes);
    }

    // Fails without: Portable's import taking Pieces' gone sentences where it took Graph::unread()'s.
    public function test_a_file_that_reads_a_key_its_node_does_not_give_is_imported_and_noted()
    {
        $file = $this->file();
        $file['version']['graph']['nodes'][4]['config']['text'] = '{{ nodes.decide.structured.txt }}';

        [$version, , $notes] = $this->portable()->importReport($file);

        $this->assertSame('draft', $version->state);
        $this->assertSame(['answered reads nodes.decide.structured.txt, and decide gives no structured.txt.'], $notes);
    }

    // Fails without: the tools' arguments read for the registry Portable is given, not the container's.
    public function test_a_portable_on_a_registry_of_its_own_judges_a_tools_arguments_by_that_registry()
    {
        $own = new Registry;
        $own->node(new ManualTrigger);
        $own->node(new ToolNode($own, $this->app));
        $own->tool('lookup', LookupTool::class);
        $file = ['plexus' => 1, 'flow' => ['slug' => 'look', 'name' => 'Look'], 'version' => ['graph' => ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'lookup', 'arguments' => ['q' => 'x', 'extra' => 'y']]],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'look']]], 'knowledge' => []]];

        $notes = (new Portable($own))->importReport($file)[2];

        $this->assertSame(['look lookup takes no argument named extra.'], $notes);
    }

    // Fails without: Pins::problems() asked of a file's graph beside what else is wrong with the file
    public function test_a_flow_file_with_a_sub_flow_node_is_refused_until_the_called_flow_is_here()
    {
        $file = fn (array $config, string $slug = 'order-thanks') => ['plexus' => 1, 'flow' => ['slug' => $slug, 'name' => 'Thanks'], 'version' => ['graph' => ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'note', 'type' => 'subflow', 'config' => $config],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'note']]], 'knowledge' => []]];
        $calls = ['flow' => 'customer-note'];

        $this->assertSame(['cases must be an object', 'note: no flow here is named customer-note'], $this->problems($file($calls) + ['cases' => 'none']));
        $this->assertSame(['note: a flow cannot call itself'], $this->problems($file($calls, 'customer-note')));
        $this->assertSame(0, Flow::count());

        $this->customerNote(['input' => [['name' => 'order', 'type' => 'string', 'required' => true]]]);

        $this->assertSame(['note: the input of customer-note needs order'], $this->problems($file($calls)));
        $this->assertSame(1, $this->portable()->import($file($calls + ['input' => ['order' => '7']]))->number);
    }

    // Fails without: an import pinning the version active here, whatever the version the file came from pinned
    public function test_an_imported_caller_takes_this_applications_pin()
    {
        $this->customerNote();
        $caller = $this->thanks();
        $file = $this->portable()->export($caller);
        $active = $this->customerNote(['input' => [['name' => 'order', 'type' => 'string']]]);

        $imported = $this->portable()->import($file);

        $this->assertSame($active->hash, $imported->host['flow:customer-note']);
        $this->assertNotSame($caller->hash, $imported->hash);
    }

    public function test_a_file_whose_readings_all_resolve_reports_no_notes_and_import_answers_the_version_alone()
    {
        $report = $this->portable()->importReport($this->file());

        $this->assertCount(3, $report);
        $this->assertSame([], $report[2]);
        $this->assertInstanceOf(Version::class, $this->portable()->import($this->staleFile()));
    }

    public function test_an_export_of_a_stale_version_is_the_file_it_came_from()
    {
        $version = $this->portable()->import($this->staleFile());

        $this->assertSame(
            collect($this->staleFile()['version']['graph']['nodes'])->pluck('id')->sort()->values()->all(),
            collect($this->portable()->export($version)['version']['graph']['nodes'])->pluck('id')->sort()->values()->all(),
        );
    }

    public function test_an_export_carries_the_cases_and_the_latest_passed_evaluation_without_outputs()
    {
        [$version, $file] = $this->passedWithItsFile();
        $evaluation = Evaluation::sole();

        $this->assertSame(Flow::first()->cases, $file['cases']);
        $this->assertSame($version->hash, $file['evaluation']['version_hash']);
        $this->assertSame($evaluation->cases_hash, $file['evaluation']['cases_hash']);
        $this->assertSame(1, $file['evaluation']['runs']);
        $this->assertTrue($file['evaluation']['gate']['passed']);
        $this->assertArrayHasKey('cost_usd', $file['evaluation']);
        $this->assertArrayHasKey('finished_at', $file['evaluation']);
        $this->assertCount(4, $file['evaluation']['results']);
        $first = $file['evaluation']['results'][0];
        $this->assertSame(['case_id', 'group', 'run', 'result', 'checks_passed', 'reasons'], array_keys($first));
        $this->assertSame('declining-1', $first['case_id']);
        $this->assertSame(1, $first['run']);
        $this->assertStringNotContainsString('"output"', json_encode($file['evaluation']));
        $this->assertSame(Portable::hash($version->graph, $version->knowledge, $file['cases'], $file['evaluation']), $file['hash']);
    }

    public function test_a_later_error_is_not_carried_and_the_pass_before_it_is()
    {
        [$version] = $this->passedWithItsFile();
        $first = Evaluation::sole();
        // An error is no evidence either way: it neither is carried nor takes the pass's place.
        $later = Evaluation::create(['flow_id' => $first->flow_id, 'version_id' => $version->getKey(), 'version_hash' => $version->hash, 'cases_hash' => $first->cases_hash, 'status' => 'error', 'runs' => 1, 'started_at' => now(), 'finished_at' => now()->addMinute()]);

        $this->assertSame($first->finished_at->toIso8601String(), $this->portable()->export($version->fresh())['evaluation']['finished_at']);
        $later->delete();
        $first->delete();
        $this->assertNull($this->portable()->export($version->fresh())['evaluation']);
    }

    public function test_the_files_hash_covers_the_cases_and_the_evaluation()
    {
        [, $file] = $this->passedWithItsFile();
        Flow::first()->delete();

        $cases = $file;
        $cases['cases']['cases'][0]['turns'][0] = 'Tampered?';
        $this->assertSame(["The file's hash is not its content's."], $this->problems($cases));

        $evaluation = $file;
        $evaluation['evaluation']['runs'] = 9;
        $this->assertSame(["The file's hash is not its content's."], $this->problems($evaluation));
        $this->assertSame(0, Flow::count());
    }

    public function test_a_file_whose_cases_are_not_a_valid_set_is_refused()
    {
        [, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $file['cases']['cases'][0]['group'] = 'ghost';
        unset($file['hash']);

        $problems = $this->problems($file);

        $this->assertNotEmpty($problems);
        $this->assertStringStartsWith('cases: ', $problems[0]);
        $this->assertSame(0, Flow::count());
    }

    public function test_on_the_same_installation_a_new_flow_gets_its_cases_and_the_evaluation_passes_its_version()
    {
        [$version, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $this->assertSame(0, Evaluation::count());

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertNull($line);
        $this->assertSame($version->hash, $imported->hash);
        $this->assertSame('passed', $imported->fresh()->state);
        $this->assertSame($file['cases'], Flow::first()->cases);
        $evaluation = Evaluation::sole();
        $this->assertTrue($evaluation->imported);
        $this->assertSame('passed', $evaluation->status);
        $this->assertSame($imported->getKey(), $evaluation->version_id);
        $this->assertTrue($evaluation->gate['passed']);
        $this->assertSame(4, $evaluation->results()->count());
        $this->assertNull($evaluation->results()->first()->output);
        $this->assertSame($evaluation->getKey(), $imported->fresh()->evaluation['evaluation']);
        $this->assertSame(1, $imported->fresh()->evaluation['runs']);
    }

    public function test_import_report_takes_the_file_alone_and_answers_exactly_three_items_as_before(): void
    {
        // A host class that overrides importReport(array $file) must still load, and one that counts the report reads three.
        $parameters = (new \ReflectionMethod(Portable::class, 'importReport'))->getParameters();
        $this->assertCount(1, $parameters);
        $this->assertSame('file', $parameters[0]->getName());

        [, $file] = $this->passedWithItsFile();
        Flow::first()->delete();

        $report = $this->portable()->importReport($file);

        $this->assertSame([0, 1, 2], array_keys($report));
        $this->assertSame('passed', $report[0]->fresh()->state);
        $this->assertNull($report[1]);
        $this->assertSame([], $report[2]);
    }

    public function test_an_import_that_carries_marks_the_version_passed_and_answers_four_items_the_last_the_flow_made(): void
    {
        [, $file] = $this->passedWithItsFile();
        Flow::first()->delete();

        $report = $this->portable()->importWith($file);

        $this->assertCount(4, $report);
        $this->assertSame('passed', $report[0]->fresh()->state);
        $this->assertNull($report[1]);
        $this->assertSame([], $report[2]);
        $this->assertTrue($report[3]);
    }

    public function test_an_import_that_does_not_carry_leaves_a_draft_and_says_so(): void
    {
        [, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $this->assertSame(0, Evaluation::count());

        [$version, $line] = $this->portable()->importWith($file, false);

        $this->assertSame('draft', $version->fresh()->state);
        $this->assertNull($version->fresh()->passed_at);
        $this->assertSame("The file's evaluation was not taken: an import in the browser never carries one. Use plexus:import to carry it.", $line);
        $this->assertSame(0, Evaluation::count());
        $this->assertSame($file['cases'], Flow::first()->cases);

        // A file without an evaluation says nothing of one.
        $file['evaluation'] = null;
        unset($file['hash']);
        $this->assertNull($this->portable()->importWith($file, false)[1]);
    }

    public function test_an_import_that_does_not_carry_says_of_a_version_passed_here_already_that_it_is_and_sends_nobody_to_the_console(): void
    {
        [, $file] = $this->passedWithItsFile();

        [$version, $line] = $this->portable()->importWith($file, false);

        $this->assertSame("The file's evaluation was not taken: the version is already passed here.", $line);
        $this->assertSame('passed', $version->fresh()->state);
        $this->assertSame(1, Evaluation::count());
    }

    public function test_it_still_refuses_a_file_whose_hash_is_not_its_contents_evaluation_included(): void
    {
        [, $file] = $this->passedWithItsFile();
        $file['evaluation']['runs'] = 2;

        try {
            $this->portable()->importWith($file, false);
            $this->fail('The import should have been refused.');
        } catch (InvalidGraph $error) {
            $this->assertSame(["The file's hash is not its content's."], $error->problems());
        }

        $file['evaluation'] = 'passed';
        try {
            $this->portable()->importWith($file, false);
            $this->fail('The import should have been refused.');
        } catch (InvalidGraph $error) {
            $this->assertContains('evaluation must be an object', $error->problems());
        }
    }

    public function test_the_author_given_is_the_new_versions_and_never_an_existing_ones(): void
    {
        $first = $this->portable()->importWith($this->file(), true, 'ann')[0];
        $again = $this->portable()->importWith($this->file(), true, 'bob')[0];

        $this->assertSame('ann', $first->fresh()->author);
        $this->assertSame($first->getKey(), $again->getKey());
        $this->assertSame('ann', $again->fresh()->author);
    }

    public function test_the_fourth_item_says_whether_the_flow_was_made(): void
    {
        $this->assertTrue($this->portable()->importWith($this->file())[3]);
        $this->assertFalse($this->portable()->importWith($this->file())[3]);

        $other = $this->file();
        $other['version']['note'] = 'same content';
        $this->assertFalse($this->portable()->importWith($other, false)[3]);
    }

    public function test_a_version_that_was_deleted_here_counts_again_when_the_cases_still_match()
    {
        [$version, $file] = $this->passedWithItsFile();
        $version->delete();

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertNull($line);
        $this->assertSame('passed', $imported->fresh()->state);
        $this->assertTrue(Evaluation::sole()->imported);
    }

    public function test_an_import_of_a_version_already_passed_here_adds_no_second_evaluation()
    {
        [, $file] = $this->passedWithItsFile();

        [, $line] = $this->portable()->importReport($file);

        $this->assertStringContainsString('already passed here', $line);
        $this->assertSame(1, Evaluation::count());
    }

    public function test_where_a_component_version_differs_the_version_is_a_draft_and_the_import_says_so()
    {
        $registry = $this->app->make(Registry::class);
        $registry->version('engine', '0.1.0');
        [, $file] = $this->passedWithItsFile();
        $registry->version('engine', '0.2.0');

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertSame(2, $imported->number);
        $this->assertSame('draft', $imported->state);
        $this->assertStringContainsString("a component's version differs", $line);
        $this->assertSame(1, Evaluation::count(), 'Only the evaluation played here.');
    }

    public function test_cases_that_differ_here_keep_the_local_cases_and_do_not_count_the_evaluation()
    {
        [$version, $file] = $this->passedWithItsFile();
        $local = $this->cases(['runs' => 1, 'cases' => [$this->cases()['cases'][0]]]);
        $this->app->make(Plexus::class)->cases('decide', $local);
        $version->delete();

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertSame('draft', $imported->state);
        $this->assertStringContainsString('cases', $line);
        $this->assertCount(1, Flow::first()->cases['cases'], 'The stored cases are left as they are.');
        $this->assertSame(0, Evaluation::count());
    }

    public function test_a_carried_gate_that_says_passed_is_not_believed()
    {
        [$version, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $file['evaluation']['results'][0]['result'] = 'fail';
        $file['evaluation']['results'][0]['checks_passed'] = false;
        $file = $this->rehashed($file, $version);
        $this->assertTrue($file['evaluation']['gate']['passed']);

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertSame('draft', $imported->state);
        $this->assertNull($imported->passed_at);
        $this->assertStringContainsString('recomputed', $line);
        $this->assertSame(0, Evaluation::count());
    }

    public function test_a_carried_evaluation_with_an_outright_failure_in_a_quality_group_does_not_count()
    {
        [$version, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $this->assertSame('answering', $file['evaluation']['results'][3]['group']);
        $file['evaluation']['results'][3]['result'] = 'fail';
        $file['evaluation']['results'][3]['checks_passed'] = false;
        $file['evaluation']['results'][3]['why'] = 'fatal: a send nobody asked for';
        $file = $this->rehashed($file, $version);
        $this->assertTrue($file['evaluation']['gate']['passed']);

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertSame('draft', $imported->state);
        $this->assertNull($imported->passed_at);
        $this->assertStringContainsString('recomputed', $line);
        $this->assertSame(0, Evaluation::count());
    }

    public function test_too_few_carried_runs_do_not_count()
    {
        [$version, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $file['cases']['runs'] = 3;
        $file['evaluation']['cases_hash'] = CaseSet::fromArray($file['cases'], $this->app->make(Registry::class))->hash();
        $file = $this->rehashed($file, $version);

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertSame('draft', $imported->state);
        $this->assertStringContainsString('it played 1 run and the case set asks for 3', $line);
        $this->assertSame(0, Evaluation::count());
    }

    public function test_a_malformed_or_foreign_evaluation_does_not_count_and_leaves_no_row()
    {
        [$version, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $file['evaluation']['results'][0]['group'] = 'ghost';
        $file = $this->rehashed($file, $version);

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertSame('draft', $imported->state);
        $this->assertNotNull($line);
        $this->assertSame(0, Evaluation::count());
    }

    public function test_an_overruled_result_is_carried_with_who_when_and_why_and_counts_when_it_comes_back()
    {
        [$version] = $this->passedWithItsFile();
        $evaluation = Evaluation::sole();
        $evaluation->results()->where('case_id', 'answering-2')->update(['result' => 'warn', 'checks_passed' => true, 'overruled_at' => '2026-11-27 09:00:00', 'overruled_by' => 'gedas', 'overrule_note' => 'It was fine.']);

        $file = $this->roundTripped($this->portable()->export($version->fresh()));
        $carried = collect($file['evaluation']['results'])->firstWhere('case_id', 'answering-2');
        $this->assertSame('gedas', $carried['overruled']['by']);
        $this->assertSame('It was fine.', $carried['overruled']['note']);
        $this->assertArrayHasKey('at', $carried['overruled']);
        $this->assertArrayNotHasKey('overruled', $file['evaluation']['results'][0]);

        Flow::first()->delete();
        $this->portable()->importReport($file);

        $back = Evaluation::sole()->results()->where('case_id', 'answering-2')->sole();
        $this->assertSame('warn', $back->result);
        $this->assertSame('gedas', $back->overruled_by);
        $this->assertNotNull($back->overruled_at);
        $this->assertSame('passed', Evaluation::sole()->status, 'An overruled warn counts as a pass in the recomputed gate.');
    }

    /** Imports a hand-edited evaluation block into a flow made anew: the edit, rehashed, and what came of it. */
    private function editedImport(\Closure $edit): array
    {
        [$version, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $edit($file);

        return $this->portable()->importReport($this->rehashed($file, $version));
    }

    private function assertDoesNotCount(array $report, string $reason): void
    {
        $this->assertSame('draft', $report[0]->state);
        $this->assertNull($report[0]->passed_at);
        $this->assertStringContainsString('does not count', $report[1]);
        $this->assertStringContainsString($reason, $report[1]);
        $this->assertSame(0, Evaluation::count());
        $this->assertSame(0, EvaluationResult::count());
    }

    public function test_results_that_claim_more_runs_than_they_hold_do_not_count()
    {
        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['runs'] = 5;
        });

        $this->assertDoesNotCount($report, 'incomplete');
    }

    public function test_a_result_of_a_case_the_set_does_not_have_does_not_count()
    {
        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['results'][0]['case_id'] = 'ghost';
        });

        $this->assertDoesNotCount($report, 'unknown case');
    }

    public function test_a_case_moved_to_another_group_does_not_count()
    {
        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['results'][0]['group'] = 'answering';
        });

        $this->assertDoesNotCount($report, 'another group');
    }

    public function test_a_record_missing_one_run_of_one_case_does_not_count()
    {
        $report = $this->editedImport(function (array &$file) {
            array_pop($file['evaluation']['results']);
        });

        $this->assertDoesNotCount($report, 'incomplete');
    }

    public function test_an_overrule_of_a_rule_failure_does_not_count()
    {
        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['results'][0]['result'] = 'fail';
            $file['evaluation']['results'][0]['checks_passed'] = false;
            $file['evaluation']['results'][0]['overruled'] = ['by' => 'gedas', 'at' => '2026-11-27T09:00:00+00:00', 'note' => 'Trust me.'];
        });

        $this->assertDoesNotCount($report, 'overrule');
    }

    public function test_an_overrule_without_a_who_a_note_or_a_time_that_parses_does_not_count()
    {
        foreach ([['by' => '', 'at' => '2026-11-27T09:00:00+00:00', 'note' => 'x'], ['by' => 'g', 'at' => '2026-11-27T09:00:00+00:00', 'note' => ' '], ['by' => 'g', 'at' => 'garbage', 'note' => 'x']] as $overruled) {
            $report = $this->editedImport(function (array &$file) use ($overruled) {
                $file['evaluation']['results'][3]['result'] = 'warn';
                $file['evaluation']['results'][3]['overruled'] = $overruled;
            });

            $this->assertDoesNotCount($report, 'overrule');
            Flow::query()->delete();
        }
    }

    public function test_a_finished_at_or_a_cost_that_is_not_one_does_not_count_and_throws_nothing()
    {
        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['finished_at'] = 'garbage';
        });
        $this->assertDoesNotCount($report, 'finished_at');
        Flow::query()->delete();

        foreach (['x', '-1'] as $cost) {
            $report = $this->editedImport(function (array &$file) use ($cost) {
                $file['evaluation']['cost_usd'] = $cost;
            });
            $this->assertDoesNotCount($report, 'cost_usd');
            Flow::query()->delete();
        }

        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['results'][0]['reasons'] = 'because';
        });
        $this->assertDoesNotCount($report, 'reasons');
    }

    public function test_the_export_carries_the_evaluation_of_the_cases_it_carries_and_none_when_there_is_none()
    {
        [$version] = $this->passedWithItsFile();
        $first = Evaluation::sole();
        Evaluation::create(['flow_id' => $first->flow_id, 'version_id' => $version->getKey(), 'version_hash' => $version->hash, 'cases_hash' => str_repeat('b', 64), 'status' => 'passed', 'runs' => 1, 'started_at' => now(), 'finished_at' => now()->addHour()]);

        $this->assertSame($first->cases_hash, $this->portable()->export($version->fresh())['evaluation']['cases_hash']);

        $this->app->make(Plexus::class)->cases('decide', $this->cases(['runs' => 1, 'cases' => [$this->cases()['cases'][0]]]));
        $this->assertNull($this->portable()->export($version->fresh())['evaluation']);
    }

    public function test_runs_that_are_huge_do_not_count_throw_nothing_and_leave_no_rows()
    {
        foreach ([PHP_INT_MAX, 1000000000] as $runs) {
            $report = $this->editedImport(function (array &$file) use ($runs) {
                $file['evaluation']['runs'] = $runs;
                $file['evaluation']['results'] = array_slice($file['evaluation']['results'], 0, 2);
            });

            $this->assertDoesNotCount($report, 'incomplete');
            Flow::query()->delete();
        }
    }

    public function test_a_cost_the_column_cannot_hold_does_not_count()
    {
        foreach (['1e9', '1e999'] as $cost) {
            $report = $this->editedImport(function (array &$file) use ($cost) {
                $file['evaluation']['cost_usd'] = $cost;
            });

            $this->assertDoesNotCount($report, 'cost_usd');
            Flow::query()->delete();
        }
    }

    public function test_the_export_carries_the_full_pass_the_mark_names_and_not_a_later_quick_one()
    {
        $version = $this->portable()->import($this->file());
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $right = fn () => [
            $this->decide('decline'), $this->decide('decline'), $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->decide('answer', 'A flow of 3 steps is quick.'),
        ];
        $this->app->instance(Caller::class, new FakeCaller(...$right(), ...$right(), ...$right(), ...$right()));
        $full = $this->app->make(Evaluator::class)->play($version);
        $this->travel(5)->minutes();
        $quick = $this->app->make(Evaluator::class)->play($version->fresh(), 1);
        $this->assertSame('passed', $quick->status);

        $file = $this->roundTripped($this->portable()->export($version->fresh()));
        $this->assertSame(3, $file['evaluation']['runs']);

        // The mark's evaluation gone: the latest pass of at least the set's runs is carried, never the quick one.
        $version->fresh()->update(['evaluation' => null]);
        $this->assertSame(3, $this->portable()->export($version->fresh())['evaluation']['runs']);
        $full->delete();
        $this->assertNull($this->portable()->export($version->fresh())['evaluation']);

        Flow::first()->delete();
        [$imported, $line] = $this->portable()->importReport($file);
        $this->assertNull($line);
        $this->assertSame('passed', $imported->fresh()->state);
    }

    public function test_a_partial_cost_travels_with_the_evaluation_and_a_file_without_the_flag_is_not_partial()
    {
        [$version] = $this->passedWithItsFile();
        Evaluation::sole()->update(['cost_partial' => true]);
        $file = $this->roundTripped($this->portable()->export($version->fresh()));
        $this->assertTrue($file['evaluation']['cost_partial']);

        Flow::first()->delete();
        $this->portable()->importReport($file);
        $this->assertTrue(Evaluation::sole()->cost_partial);

        $report = $this->editedImport(function (array &$file) {
            unset($file['evaluation']['cost_partial']);
        });
        $this->assertNull($report[1]);
        $this->assertFalse(Evaluation::where('imported', true)->sole()->cost_partial);
    }

    public function test_a_carried_time_must_be_an_iso_8601_date_time()
    {
        foreach (['tomorrow', '2026-11-27', '2026-02-30T10:00:00+00:00', '27 November 2026 10:00'] as $time) {
            $report = $this->editedImport(function (array &$file) use ($time) {
                $file['evaluation']['finished_at'] = $time;
            });
            $this->assertDoesNotCount($report, 'finished_at');
            Flow::query()->delete();
        }

        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['results'][3]['result'] = 'warn';
            $file['evaluation']['results'][3]['overruled'] = ['by' => 'g', 'at' => 'next monday', 'note' => 'x'];
        });
        $this->assertDoesNotCount($report, 'overrule');
    }

    public function test_a_carried_time_is_stored_in_the_applications_time_zone()
    {
        $this->editedImport(function (array &$file) {
            $file['evaluation']['finished_at'] = '2026-11-27T12:00:00+02:00';
            $file['evaluation']['results'][3]['result'] = 'warn';
            $file['evaluation']['results'][3]['overruled'] = ['by' => 'g', 'at' => '2026-11-27T09:30:00.250-05:00', 'note' => 'x'];
        });

        $evaluation = Evaluation::sole();
        $this->assertSame('2026-11-27 10:00:00', $evaluation->getRawOriginal('finished_at'));
        $this->assertSame('2026-11-27 14:30:00', $evaluation->results()->where('case_id', 'answering-2')->sole()->overruled_at->format('Y-m-d H:i:s'));
    }

    public function test_a_carried_evaluation_that_does_not_count_leaves_no_result_without_a_cascading_key()
    {
        // SQLite cannot turn its foreign keys off inside the test's transaction, so the delete itself is looked for.
        $deleted = [];
        DB::listen(function ($query) use (&$deleted) {
            // SQLite quotes a name with double quotes, MySQL and MariaDB with backticks.
            if (str_starts_with(strtolower(str_replace('`', '"', $query->sql)), 'delete from "plexus_evaluation_results"')) {
                $deleted[] = $query->sql;
            }
        });
        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['results'][0]['result'] = 'fail';
            $file['evaluation']['results'][0]['checks_passed'] = false;
        });

        $this->assertDoesNotCount($report, 'recomputed');
        $this->assertNotSame([], $deleted, 'The results are deleted by the import itself.');
    }

    /** The fixture's cases with declining-1 answered in the model's own words: the evaluation fails. */
    private function playedWrongly(Version $version): Evaluation
    {
        $this->app->instance(Caller::class, new FakeCaller(
            $this->decide('answer', 'It costs 500 euros.'), $this->decide('decline'), $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->decide('answer', 'A flow of 3 steps is quick.'),
        ));

        return $this->app->make(Evaluator::class)->play($version->fresh());
    }

    /**
     * The file of a pass played at the time given, and the flow made here anew from that file without its
     * evaluation: as if the pass had been played on another installation. Returns [version here, file].
     */
    private function passedElsewhere(string $at): array
    {
        $this->travelTo($at);
        [, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $bare = $file;
        $bare['evaluation'] = null;
        unset($bare['hash']);

        return [$this->portable()->import($bare), $file];
    }

    public function test_an_export_after_a_later_failed_evaluation_carries_no_pass()
    {
        $this->travelTo('2026-11-27 10:00:00');
        [$version] = $this->passedWithItsFile();
        $this->travelTo('2026-11-27 11:00:00');
        $failed = $this->playedWrongly($version);
        $this->assertSame('failed', $failed->status);

        $this->assertNull($this->portable()->export($version->fresh())['evaluation']);
    }

    public function test_a_re_import_does_not_restore_a_pass_that_a_later_failure_took_back()
    {
        $this->travelTo('2026-11-27 10:00:00');
        [$version, $file] = $this->passedWithItsFile();
        $this->travelTo('2026-11-27 11:00:00');
        $failed = $this->playedWrongly($version);
        $this->assertSame('draft', $version->fresh()->state);

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertTrue($imported->is($version));
        $this->assertSame('draft', $imported->fresh()->state);
        $this->assertNull($imported->fresh()->passed_at);
        $this->assertSame(2, Evaluation::count());
        $this->assertSame("The carried evaluation does not count: this installation holds a later failed evaluation of the version (#{$failed->getKey()}).", $line);
    }

    public function test_a_carried_pass_loses_a_tie_with_a_failure_of_the_same_second()
    {
        [$version, $file] = $this->passedElsewhere('2026-11-27 10:00:00');
        $failed = $this->playedWrongly($version);

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertSame('draft', $imported->fresh()->state);
        $this->assertSame("The carried evaluation does not count: this installation holds a later failed evaluation of the version (#{$failed->getKey()}).", $line);
        $this->assertSame([$failed->getKey()], Evaluation::pluck('id')->all());
    }

    // Fails without: Portable::carry() decides the later failures under the set it read once (countsUnder), not by counts(), which reads the set again for each
    public function test_a_carried_pass_loses_to_a_later_failure_when_a_check_throws_only_on_a_later_read_of_the_set()
    {
        [$version, $file] = $this->passedElsewhere('2026-11-27 10:00:00');
        $failed = $this->playedWrongly($version);
        $registry = $this->app->make(Registry::class);
        $asked = 0;
        $counting = function (...$given) use (&$asked) {
            $asked++;

            return Checks::endsAt(...$given);
        };
        $registry->check('ends_at', $counting, ['node'], Checks::endsAtProblems(...));
        Flow::first()->caseSet($registry);
        $read = $asked;
        $this->assertGreaterThan(0, $read);
        // The import reads the file's own cases, then carry() the stored set, and both reads work; the check throws once,
        // on the first ask of a third read, and works again after it.
        $asked = 0;
        $registry->check('ends_at', function (...$given) use (&$asked, $read) {
            $asked++;
            if ($asked === 2 * $read + 1) {
                throw new \RuntimeException('The host broke.');
            }

            return Checks::endsAt(...$given);
        }, ['node'], Checks::endsAtProblems(...));
        Exceptions::fake();

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertSame("The carried evaluation does not count: this installation holds a later failed evaluation of the version (#{$failed->getKey()}).", $line);
        $this->assertSame([$failed->getKey()], Evaluation::pluck('id')->all(), 'A carried row was left behind.');
        $this->assertSame('draft', $imported->fresh()->state);
        $this->assertNull($imported->fresh()->passed_at);
        $this->assertSame(2 * $read, $asked, 'The stored set was read more than once.');
        Exceptions::assertNothingReported();
    }

    public function test_a_carried_evaluation_from_the_future_is_refused()
    {
        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['finished_at'] = now()->addMinutes(2)->toIso8601String();
        });

        $this->assertDoesNotCount($report, 'The carried evaluation does not count: its finished_at is in the future.');
    }

    public function test_a_carried_time_a_little_ahead_is_stored_as_now_and_counts()
    {
        $this->travelTo('2026-11-27 10:00:00');
        [$imported, $line] = $this->editedImport(function (array &$file) {
            $file['evaluation']['finished_at'] = now()->addSeconds(30)->toIso8601String();
        });

        $this->assertNull($line);
        $this->assertSame('passed', $imported->fresh()->state);
        $carried = Evaluation::where('imported', true)->sole();
        $this->assertSame('2026-11-27 10:00:00', $carried->finished_at->toDateTimeString());
        $this->assertSame('2026-11-27 10:00:00', $carried->started_at->toDateTimeString());
    }

    public function test_a_carried_time_more_than_a_minute_ahead_is_refused()
    {
        $this->travelTo('2026-11-27 10:00:00');
        $report = $this->editedImport(function (array &$file) {
            $file['evaluation']['finished_at'] = now()->addSeconds(61)->toIso8601String();
        });

        $this->assertDoesNotCount($report, 'The carried evaluation does not count: its finished_at is in the future.');
    }

    public function test_a_played_failure_of_the_same_second_as_an_imported_pass_decides_whatever_the_ids()
    {
        $this->travelTo('2026-11-27 10:00:00');
        [$version] = $this->passedWithItsFile();
        $failed = $this->playedWrongly($version);
        // An imported pass of the same second, stored after the failure: the higher id.
        $carried = Evaluation::where('status', 'passed')->sole()->replicate()->fill(['imported' => true, 'finished_at' => now()]);
        $carried->save();
        $this->assertGreaterThan($failed->getKey(), $carried->getKey());

        $this->assertTrue(Evaluation::latestCounting($version->fresh())->is($failed));
    }

    public function test_a_carried_time_a_timestamp_column_cannot_hold_is_not_a_time()
    {
        // MySQL's and MariaDB's timestamp holds 1970-01-01 00:00:01 to 2038-01-19 03:14:07 UTC: a time outside is
        // malformed in the file, said as such, and never left to raise from the database.
        foreach (['1970-01-01T00:00:00Z', '1970-01-01T01:00:00+01:00', '1969-07-20T20:17:00Z'] as $time) {
            $report = $this->editedImport(function (array &$file) use ($time) {
                $file['evaluation']['finished_at'] = $time;
            });
            $this->assertDoesNotCount($report, 'its finished_at is not a time');
            Flow::query()->delete();
        }
        foreach (['1969-12-31T23:59:59Z', '2038-01-19T03:14:08Z'] as $time) {
            $report = $this->editedImport(function (array &$file) use ($time) {
                $file['evaluation']['results'][3]['result'] = 'warn';
                $file['evaluation']['results'][3]['overruled'] = ['by' => 'g', 'at' => $time, 'note' => 'x'];
            });
            $this->assertDoesNotCount($report, 'an overrule lacks its who, its when or its note');
            Flow::query()->delete();
        }
    }

    public function test_a_carried_pass_later_than_the_failure_held_here_counts()
    {
        [$version, $file] = $this->passedElsewhere('2026-11-24 10:00:00');
        $this->travelTo('2026-11-23 10:00:00');
        $failed = $this->playedWrongly($version);
        $this->travelTo('2026-11-25 10:00:00');

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertNull($line);
        $carried = Evaluation::where('imported', true)->sole();
        $this->assertSame('passed', $imported->fresh()->state);
        $this->assertSame($carried->getKey(), $imported->fresh()->evaluation['evaluation']);
        $this->assertTrue(Evaluation::latestCounting($imported->fresh())->is($carried));
        $this->assertNotSame($failed->getKey(), $carried->getKey());
    }

    public function test_a_flow_name_too_long_for_its_column_is_a_problem_before_any_write()
    {
        $file = $this->file();
        $file['flow']['name'] = str_repeat('n', 256);

        $this->assertContains('flow.name must be at most 255 characters', $this->problems($file));
        $this->assertSame(0, Flow::count());
    }

    public function test_an_import_into_a_flow_whose_cases_no_longer_validate_names_their_problems()
    {
        [$version, $file] = $this->passedWithItsFile();
        // An import of a version that has already passed carries nothing: this one has not, as on a fresh installation.
        $version->update(['passed_at' => null, 'evaluation' => null, 'state' => 'draft']);
        // A host check re-registered so that a stored good example fails: this flow's own cases cannot be read.
        $this->app->make(Registry::class)->check('ends_at', fn () => 'never', ['node']);
        // The file's own cases would fail here too, and be refused as the file's problem: it carries none, so the
        // cases that are read are the flow's.
        $file['cases'] = null;
        unset($file['hash']);
        $path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($path, json_encode($file));
        $versions = Version::count();

        try {
            $this->artisan('plexus:import', ['file' => $path])
                ->expectsOutputToContain("The flow decide's stored cases no longer validate here:")
                ->expectsOutputToContain('good example 1 fails: ends_at: never')
                ->assertExitCode(1);
        } finally {
            unlink($path);
        }

        $this->assertSame($versions, Version::count());
    }

    // Fails without: Portable::carry() asks caseSetOrProblems() and throws InvalidCases for its problems, so a throwing check is answered as cases that no longer validate
    public function test_an_import_into_a_flow_whose_check_now_throws_names_the_check_and_a_file_with_no_evaluation_imports_as_before()
    {
        [$version, $file] = $this->passedWithItsFile();
        $version->update(['passed_at' => null, 'evaluation' => null, 'state' => 'draft']);
        // A redeploy broke the check: this flow's own cases cannot be read here.
        $this->app->make(Registry::class)->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
        Exceptions::fake();
        $file['cases'] = null;
        unset($file['hash']);
        $versions = Version::count();
        $path = tempnam(sys_get_temp_dir(), 'plexus');
        $bare = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($path, json_encode($file));
        unset($file['evaluation']);
        file_put_contents($bare, json_encode($file));

        try {
            $this->artisan('plexus:import', ['file' => $path])
                ->expectsOutputToContain("The flow decide's stored cases no longer validate here:")
                ->expectsOutputToContain("The check ends_at could not be asked: it failed on the application's side.")
                ->doesntExpectOutputToContain('The host broke.')
                ->assertExitCode(1);
            Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
            $this->assertSame($versions, Version::count());
            $this->assertNull($version->fresh()->passed_at);

            $this->artisan('plexus:import', ['file' => $bare])
                ->doesntExpectOutputToContain('no longer validate')
                ->doesntExpectOutputToContain('The host broke.')
                ->assertExitCode(0);
            $this->assertSame($versions, Version::count());
        } finally {
            unlink($path);
            unlink($bare);
        }
    }

    /** A file that carries the decide cases, one of which also uses a check whose validator can be made to throw. */
    private function fileWithCases(): array
    {
        $file = $this->file();
        $file['cases'] = $this->cases(['runs' => 1]);
        $file['cases']['cases'][0]['checks'][] = ['use' => 'picky', 'node' => 'declined'];

        return $file;
    }

    /** @return array<string, array{0: string, 1: string}> a host's check that throws, as the file's cases meet it: its name and the way it breaks */
    public static function throwingChecks(): array
    {
        return ['a check that throws' => ['ends_at', 'check'], 'a validator that throws' => ['picky', 'validator']];
    }

    private function breakTheHost(string $name, string $how): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->check('picky', fn () => null, ['node'], $how === 'validator' ? fn () => throw new \RuntimeException('The host broke.') : null);
        if ($how === 'check') {
            $registry->check($name, fn () => throw new \RuntimeException('The host broke.'), ['node']);
        }
    }

    // Fails without: Portable::importWith() asks CaseSet::fromArray() to name a check that throws and refuses the file for it
    #[DataProvider('throwingChecks')]
    public function test_a_file_whose_cases_use_a_check_that_throws_is_refused_naming_the_check(string $name, string $how)
    {
        $file = $this->fileWithCases();
        unset($file['hash']);
        $this->breakTheHost($name, $how);
        Exceptions::fake();

        $problems = $this->problems($file);

        $this->assertSame(["cases: The check {$name} could not be asked: it failed on the application's side."], $problems);
        $this->assertSame(0, Flow::count());
        $this->assertSame(0, Version::count());
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $this->assertStringNotContainsString('The host broke.', implode("\n", $problems));
    }

    // Fails without: Portable::importWith() asks CaseSet::fromArray() to name a check that throws and refuses the file for it
    #[DataProvider('throwingChecks')]
    public function test_plexus_import_refuses_a_file_whose_cases_use_a_check_that_throws_with_the_problem(string $name, string $how)
    {
        $file = $this->fileWithCases();
        unset($file['hash']);
        $this->breakTheHost($name, $how);
        Exceptions::fake();
        $path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($path, json_encode($file));

        try {
            $this->artisan('plexus:import', ['file' => $path])
                ->expectsOutputToContain("cases: The check {$name} could not be asked: it failed on the application's side.")
                ->doesntExpectOutputToContain('The host broke.')
                ->assertExitCode(1);
        } finally {
            unlink($path);
        }

        $this->assertSame(0, Flow::count());
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }
}
