<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Exceptions\ImmutableVersion;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\ConditionNode;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * A version keeps its empty maps as objects (a node's `config` in the graph, the knowledge, the host, the layout and the
 * mark's `gate.groups`; the skills are stored only when the version holds one) and a whole float's fraction only in its
 * layout and its mark; the four columns its hash covers store a whole float as an integer, as they always did.
 */
class VersionKeepsJsonTest extends TestCase
{
    use RefreshDatabase;

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        $this->registry->node(new ConditionNode);
    }

    private function flow(string $slug = 'support'): Flow
    {
        return Flow::create(['slug' => $slug, 'name' => 'Support']);
    }

    /** A trigger with an empty config, then an agent holding $temperature in its options, and a position when given. */
    private function graph(int|float $temperature = 1, ?array $position = null): Graph
    {
        return Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'] + ($position === null ? [] : ['position' => $position]),
                ['id' => 'help', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'max_steps' => 3, 'options' => ['temperature' => $temperature]]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'help']],
        ], $this->registry);
    }

    private function knowledge(int|float $rank = 2): array
    {
        return ['faq' => ['driver' => 'in_context', 'source' => null, 'documents' => [['name' => 'a.md', 'text' => 'Opening hours.', 'rank' => $rank]]]];
    }

    /** The column as stored, decoded with objects as objects, so a type can be read. */
    private function stored(Version $version, string $column): mixed
    {
        return json_decode((string) DB::table('plexus_versions')->where('id', $version->getKey())->value($column), false);
    }

    /** A node of a stored graph, decoded with objects as objects: a version stores its nodes sorted by id. */
    private function node(Version $version, string $id): \stdClass
    {
        foreach ($this->stored($version, 'graph')->nodes as $node) {
            if ($node->id === $id) {
                return $node;
            }
        }
        $this->fail("The stored graph has no node {$id}.");
    }

    private function text(Version $version, string $column): string
    {
        return (string) DB::table('plexus_versions')->where('id', $version->getKey())->value($column);
    }

    /** @return list<string> the statements a step sends */
    private function statementsOf(callable $step): array
    {
        $sent = [];
        DB::listen(function ($query) use (&$sent) {
            $sent[] = $query->sql;
        });
        $step();

        return $sent;
    }

    /** @param  list<string>  $statements */
    private function writesVersions(array $statements): array
    {
        return array_values(array_filter($statements, fn (string $sql) => preg_match('/^\s*(insert into|update)\s+["`]?plexus_versions\b/i', $sql) === 1));
    }

    /**
     * The row as an earlier release wrote it, past the cast: each JSON column the row holds is decoded as arrays and
     * encoded again by plain json_encode with no flag, which is what Eloquent's `array` cast did (Json::encode() with the
     * flags getJsonCastFlags() gave: none). So every empty map becomes [] and a whole float loses its fraction, and a
     * column that holds content keeps its content (a string value holding "{}" is not touched, as a text replace would).
     */
    private function writeAsEarlier(Version $version): void
    {
        $id = $version->getKey();
        $columns = ['graph', 'knowledge', 'skills', 'host', 'layout', 'evaluation'];
        $earlier = [];
        foreach ($columns as $column) {
            $now = DB::table('plexus_versions')->where('id', $id)->value($column);
            if ($now !== null) {
                $text = json_encode(json_decode((string) $now, true));
                if ($text !== $now) {
                    $earlier[$column] = $text;
                }
            }
        }
        // Another value first, so that the earlier text is stored whatever the database compares as equal (MySQL compares a
        // number with the same number of the other type as equal, and an update that only differs so keeps the old type).
        $this->assertNotSame([], $earlier, 'The row holds nothing an earlier release wrote differently.');
        DB::table('plexus_versions')->where('id', $id)->update(array_map(fn () => '{"x":1}', $earlier));
        DB::table('plexus_versions')->where('id', $id)->update($earlier);
        $this->assertSame([], $this->node($version, 'start')->config, 'The earlier text took.');
    }

    private function mark(Version $version, array $groups): array
    {
        return ['hash' => $version->hash, 'passed' => true, 'evaluation' => 1, 'gate' => ['ok' => true, 'errors' => 0, 'failed' => 0, 'groups' => $groups]];
    }

    private function passedGroup(): array
    {
        return ['declining' => ['passed' => 1, 'total' => 1, 'rate' => 1.0, 'threshold' => 1.0, 'ok' => true]];
    }

    public function test_a_new_version_stores_its_empty_maps_as_objects()
    {
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hi']]], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]], $this->registry);

        $version = Version::draft($this->flow(), $graph);

        foreach (['knowledge', 'host', 'layout'] as $column) {
            $this->assertSame([], get_object_vars($this->stored($version, $column)), "The {$column} of this version is empty.");
        }
        $graphStored = $this->stored($version, 'graph');
        $this->assertInstanceOf(\stdClass::class, $this->node($version, 'start')->config);
        $this->assertIsArray($graphStored->nodes);
        $this->assertIsArray($graphStored->edges);
        foreach (['knowledge', 'host', 'layout'] as $column) {
            $this->assertInstanceOf(\stdClass::class, $this->stored($version, $column), $column);
        }
        $this->assertNull($this->stored($version, 'skills'));
    }

    public function test_a_number_in_what_the_hash_covers_is_stored_as_an_integer_as_before()
    {
        $version = Version::draft($this->flow(), $this->graph(1.0), $this->knowledge(2.0));

        $this->assertIsInt($this->node($version, 'help')->config->options->temperature);
        $this->assertIsInt($this->stored($version, 'knowledge')->faq->documents[0]->rank);
        $read = Version::find($version->getKey());
        $this->assertSame(1, $read->graph['nodes'][0]['config']['options']['temperature']);
        $this->assertSame(2, $read->knowledge['faq']['documents'][0]['rank']);
    }

    public function test_the_same_content_in_the_other_number_type_is_the_same_version_and_writes_nothing()
    {
        $flow = $this->flow();
        $first = Version::draft($flow, $this->graph(1), $this->knowledge(2));

        $second = null;
        $statements = $this->statementsOf(function () use ($flow, &$second) {
            $second = Version::draft($flow, $this->graph(1.0), $this->knowledge(2.0));
        });

        $this->assertSame($first->hash, $second->hash);
        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame([], $this->writesVersions($statements));
        $this->assertSame(1, Version::count());
    }

    public function test_a_condition_given_a_whole_float_compares_as_the_integer_it_is_stored_as()
    {
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'pick', 'type' => 'condition', 'config' => ['cases' => [['port' => 'one', 'path' => 'input.n', 'equals' => 1.0]]]],
                ['id' => 'a', 'type' => 'output', 'config' => ['text' => 'ONE']],
                ['id' => 'b', 'type' => 'output', 'config' => ['text' => 'ELSE']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'pick'],
                ['from' => 'pick', 'port' => 'one', 'to' => 'a'],
                ['from' => 'pick', 'port' => 'else', 'to' => 'b'],
            ],
        ], $this->registry);
        $version = Version::draft($this->flow(), $graph);
        $this->assertIsInt($this->node($version, 'pick')->config->cases[0]->equals);
        $version = Version::find($version->getKey());

        $interpreter = $this->app->make(Interpreter::class);

        $this->assertSame('ONE', $interpreter->run($version, ['n' => 1])->output['text']);
        $this->assertSame('ELSE', $interpreter->run($version, ['n' => 1.0])->output['text']);
    }

    public function test_a_layout_keeps_a_whole_floats_fraction()
    {
        $version = Version::draft($this->flow(), $this->graph(1, ['x' => 100.0, 'y' => 50.5]));

        $layout = $this->stored($version, 'layout');
        $this->assertIsFloat($layout->start->x);
        $this->assertSame(100.0, $layout->start->x);
        $this->assertIsFloat($layout->start->y);
        $this->assertSame(50.5, Version::find($version->getKey())->layout['start']['y']);
    }

    public function test_a_layout_saved_with_whole_numbers_over_a_stored_fraction_is_stored_whole_and_a_second_identical_save_sends_nothing()
    {
        if ($this->databaseComparesNumbersByValue()) {
            $this->markTestSkipped('MySQL compares 100 and 100.0 as equal: see the MySQL test below.');
        }
        $version = Version::draft($this->flow(), $this->graph(1, ['x' => 100.0, 'y' => 50.5]));
        $positions = ['start' => ['x' => 100, 'y' => 50.5]];

        Version::find($version->getKey())->update(['layout' => $positions]);

        $this->assertIsInt($this->stored($version, 'layout')->start->x);
        $this->assertIsFloat($this->stored($version, 'layout')->start->y);
        $again = Version::find($version->getKey());
        $statements = $this->statementsOf(fn () => $again->update(['layout' => $positions]));
        $this->assertSame([], $statements);
    }

    /**
     * Measured on MySQL 8.4: its JSON type compares 100 and 100.0 as equal, and it writes a row only when a value in it
     * changes. A save of a layout whose only difference is a number's type is sent (the model sees it as dirty); in the
     * second of the version's last write it changes no row, the stored number keeps its old type, and every such save
     * from a freshly read model is sent again. A save that changes another value of the layout, or one that writes a new
     * `updated_at` (a save from code in a later second; the dashboard's saves of a layout keep the version's date), writes
     * the row, and the numbers in it take the type given. The clock stands still here.
     */
    public function test_on_real_mysql_a_layout_saved_with_a_change_of_type_alone_takes_only_when_the_row_changes_otherwise()
    {
        if (! $this->databaseComparesNumbersByValue()) {
            $this->markTestSkipped('Only real MySQL compares numbers by value in its JSON type.');
        }
        $this->freezeTime();
        $version = Version::draft($this->flow(), $this->graph(1, ['x' => 100.0, 'y' => 50.5]));
        $positions = ['start' => ['x' => 100, 'y' => 50.5]];

        foreach ([1, 2] as $time) {
            $statements = $this->statementsOf(fn () => Version::find($version->getKey())->update(['layout' => $positions]));

            $this->assertCount(1, $this->writesVersions($statements), "Save {$time} is sent.");
            $this->assertSame(100.0, $this->stored($version, 'layout')->start->x, "After save {$time} the stored x keeps its type.");
            $this->assertSame(100.0, Version::find($version->getKey())->layout['start']['x'], "After save {$time}.");
        }

        Version::find($version->getKey())->update(['layout' => ['start' => ['x' => 100, 'y' => 60.5]]]);

        $this->assertSame(100, $this->stored($version, 'layout')->start->x);
        $this->assertSame(60.5, $this->stored($version, 'layout')->start->y);

        // The type alone again, first in the same second and then in a later one.
        Version::find($version->getKey())->update(['layout' => ['start' => ['x' => 100.0, 'y' => 60.5]]]);
        $this->assertSame(100, $this->stored($version, 'layout')->start->x);

        $this->travel(2)->seconds();
        // As the dashboard saves a layout, the version's date stays: nothing else in the row changes, in any second.
        $quiet = Version::find($version->getKey());
        $quiet->timestamps = false;
        $quiet->update(['layout' => ['start' => ['x' => 100.0, 'y' => 60.5]]]);
        $this->assertSame(100, $this->stored($version, 'layout')->start->x);

        Version::find($version->getKey())->update(['layout' => ['start' => ['x' => 100.0, 'y' => 60.5]]]);
        $this->assertSame(100.0, $this->stored($version, 'layout')->start->x);
    }

    public function test_a_version_of_an_earlier_release_is_not_rewritten_by_a_layout_or_a_mark()
    {
        $version = Version::draft($this->flow(), $this->graph(1, ['x' => 100.0, 'y' => 50.5]), $this->knowledge());
        $this->writeAsEarlier($version);
        $frozen = fn () => array_map(fn (string $column) => $this->text($version, $column), ['graph', 'knowledge', 'skills', 'host']);
        $before = $frozen();
        $this->assertSame('faq', array_key_first((array) $this->stored($version, 'knowledge')), 'The knowledge is not empty.');

        $read = Version::find($version->getKey());
        $read->update(['layout' => ['start' => ['x' => 1, 'y' => 2], 'help' => ['x' => 3, 'y' => 4.5]]]);
        try {
            Version::find($version->getKey())->markPassed($this->mark($version, $this->passedGroup()));
        } catch (ImmutableVersion $error) {
            $this->fail('A layout or a mark was refused as a change of what is frozen: '.$error->getMessage());
        }

        $this->assertSame($before, $frozen());
        $this->assertSame('faq', array_key_first((array) $this->stored($version, 'knowledge')));
        $this->assertSame([], $this->node($version, 'start')->config);
        $rate = $this->stored($version, 'evaluation')->gate->groups->declining->rate;
        $this->assertIsFloat($rate);
        $this->assertSame(1.0, $rate);
        $fresh = $version->fresh();
        $statements = $this->statementsOf(fn () => $fresh->save());
        $this->assertSame([], $statements);
    }

    /** The fixture's file with a position on each node: a whole number, a fraction, and the rest given as $x. */
    private function placedFile(int|float $x): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        foreach ($file['version']['graph']['nodes'] as $index => $node) {
            $file['version']['graph']['nodes'][$index]['position'] = ['x' => $index === 1 ? 50.5 : $x, 'y' => 862 + $index];
        }

        return $file;
    }

    /**
     * What the site's start does: import each flow's file, over a version it holds, with a position on every node as the
     * production files have them (whole numbers, and one true fraction). The layout is compared loosely and nothing is sent.
     */
    public function test_an_import_of_a_held_file_twice_over_writes_nothing_to_the_versions()
    {
        $portable = $this->app->make(Portable::class);
        $file = $this->placedFile(4160);
        $version = $portable->import($file);
        $this->writeAsEarlier($version);
        $this->assertSame('site', array_key_first((array) $this->stored($version, 'knowledge')), 'The row holds the fixture\'s knowledge.');
        $this->assertSame(50.5, $this->stored($version, 'layout')->decide->x);
        $this->assertSame(4160, $this->stored($version, 'layout')->start->x);
        $hash = $version->hash;
        $layout = $this->text($version, 'layout');
        $stamp = (string) DB::table('plexus_versions')->where('id', $version->getKey())->value('updated_at');
        $this->travel(5)->minutes();

        foreach ([1, 2] as $pass) {
            $statements = $this->statementsOf(fn () => $portable->import($file));

            $this->assertSame([], $this->writesVersions($statements), "Pass {$pass}.");
            $this->assertSame($stamp, (string) DB::table('plexus_versions')->where('id', $version->getKey())->value('updated_at'), "Pass {$pass}.");
            $this->assertSame($hash, Version::find($version->getKey())->hash);
            $this->assertSame($layout, $this->text($version, 'layout'), "Pass {$pass}.");
            $this->assertSame('site', array_key_first((array) $this->stored($version, 'knowledge')), "Pass {$pass}.");
        }
        $this->assertSame(1, Version::count());
    }

    /** A file whose text says 100.0 over a stored 100 is no change either: the compare is loose, on every database. */
    public function test_an_import_whose_file_gives_a_whole_float_over_a_stored_integer_writes_nothing()
    {
        $portable = $this->app->make(Portable::class);
        $version = $portable->import($this->placedFile(4160));
        $this->writeAsEarlier($version);
        $layout = $this->text($version, 'layout');
        $this->assertSame(4160, $this->stored($version, 'layout')->start->x);
        $file = json_decode(str_replace('"x": 4160', '"x": 4160.0', json_encode($this->placedFile(4160), JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT)), true);
        $this->assertSame(4160.0, $file['version']['graph']['nodes'][0]['position']['x'], 'The file gives a float.');
        $stamp = (string) DB::table('plexus_versions')->where('id', $version->getKey())->value('updated_at');
        $this->travel(5)->minutes();

        $statements = $this->statementsOf(fn () => $portable->import($file));

        $this->assertSame([], $this->writesVersions($statements));
        $this->assertSame($layout, $this->text($version, 'layout'));
        $this->assertSame(4160, $this->stored($version, 'layout')->start->x);
        $this->assertSame($stamp, (string) DB::table('plexus_versions')->where('id', $version->getKey())->value('updated_at'));
    }

    public function test_a_real_change_of_a_frozen_column_is_still_refused_and_a_change_of_type_is_none()
    {
        $version = Version::draft($this->flow(), $this->graph(1));
        $text = $this->text($version, 'graph');

        try {
            Version::find($version->getKey())->update(['graph' => $this->graph(2)->toArray()]);
            $this->fail('A change of the graph was accepted.');
        } catch (ImmutableVersion) {
            $this->assertSame($text, $this->text($version, 'graph'));
        }

        // And over a row an earlier release wrote (an empty config stored [] where it is now {}): the same graph is no change.
        $this->writeAsEarlier($version);
        $text = $this->text($version, 'graph');

        // The stored graph as it is read back (a server may give an object's keys in its own order), with the one number given as a float.
        $same = Version::find($version->getKey());
        $given = $same->graph;
        foreach ($given['nodes'] as $index => $node) {
            if ($node['id'] === 'help') {
                $given['nodes'][$index]['config']['options']['temperature'] = 1.0;
            }
        }
        $statements = $this->statementsOf(function () use ($same, $given) {
            $same->update(['graph' => $given]);
        });
        $this->assertSame([], $statements);
        $this->assertSame($text, $this->text($version, 'graph'));
    }

    public function test_the_mark_with_no_group_stores_its_groups_as_an_object()
    {
        $version = Version::draft($this->flow(), $this->graph());

        $version->markPassed($this->mark($version, []));

        $this->assertInstanceOf(\stdClass::class, $this->stored($version, 'evaluation')->gate->groups);
        $this->assertSame([], $version->fresh()->evaluation['gate']['groups']);
    }

    public function test_the_export_and_the_row_write_the_same_maps()
    {
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'help', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'max_steps' => 3, 'options' => ['temperature' => 1.0]]]], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'help']]], $this->registry);
        $version = Version::draft($this->flow(), $graph);
        $exported = app(Portable::class)->export($version->fresh());

        $file = json_decode(json_encode($exported), false);

        $this->assertInstanceOf(\stdClass::class, $file->version->graph->nodes[1]->config);
        $this->assertInstanceOf(\stdClass::class, $this->node($version, 'start')->config);
        $this->assertInstanceOf(\stdClass::class, $file->version->knowledge);
        $this->assertInstanceOf(\stdClass::class, $this->stored($version, 'knowledge'));
        $this->assertIsInt($this->node($version, 'help')->config->options->temperature);
        $this->assertIsInt($file->version->graph->nodes[0]->config->options->temperature);
        $given = null;
        foreach ($exported['version']['graph']['nodes'] as $node) {
            if ($node['id'] === 'help') {
                $given = $node;
            }
        }
        $this->assertSame(1, $given['config']['options']['temperature']);
    }
}
