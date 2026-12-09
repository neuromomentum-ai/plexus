<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Dashboard\Difference;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class DifferenceTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function flowFile(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
    }

    /** The fixture imported, then changed by $change and imported again as the flow's next version. */
    private function twoVersions(callable $change): array
    {
        $plexus = $this->app->make(Plexus::class);
        $first = $plexus->import($this->flowFile());
        $file = $this->flowFile();
        $change($file);
        $second = $plexus->import($file);

        return [$first->fresh(), $second->fresh()];
    }

    /** A version held in memory as its JSON columns would be read, whatever their shape (1.0 keeps its fraction). */
    private function stored(mixed $graph = null, mixed $knowledge = null, mixed $host = null): Version
    {
        $json = fn ($value) => json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        return (new Version)->setRawAttributes(['graph' => $json($graph), 'knowledge' => $json($knowledge), 'host' => $json($host)]);
    }

    private function graph(array $nodes, array $edges = []): array
    {
        return ['schema' => 1, 'nodes' => $nodes, 'edges' => $edges];
    }

    private function node(string $id, string $type = 'agent', mixed $config = null): array
    {
        return $config === null ? ['id' => $id, 'type' => $type] : ['id' => $id, 'type' => $type, 'config' => $config];
    }

    /** One node's config on each side, the settings of the one changed node. */
    private function settings(mixed $was, mixed $now): array
    {
        $answer = Difference::between(
            $this->stored($this->graph([$this->node('n', 'agent', $was)])),
            $this->stored($this->graph([$this->node('n', 'agent', $now)])),
        );
        $this->assertJson(json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['nodes']['changed'][0]['settings'] ?? [];
    }

    public function test_a_version_against_itself_is_the_same()
    {
        $version = $this->app->make(Plexus::class)->import($this->flowFile());
        $count = count($version->graph['nodes']);
        $edges = count($version->graph['edges']);

        $answer = Difference::between($version, $version);

        $this->assertSame(['same', 'nodes', 'edges', 'knowledge', 'components', 'skills'], array_keys($answer));
        $this->assertTrue($answer['same']);
        $this->assertSame(['added' => [], 'removed' => [], 'changed' => [], 'unchanged' => $count], $answer['nodes']);
        $this->assertSame(['added' => [], 'removed' => [], 'unchanged' => $edges], $answer['edges']);
        $this->assertSame(['added' => [], 'removed' => [], 'changed' => [], 'unchanged' => 2], $answer['knowledge']);
        $this->assertSame([], $answer['components']);
    }

    public function test_one_changed_setting_is_told_with_both_values()
    {
        [$from, $to] = $this->twoVersions(function (&$file) {
            $file['version']['graph']['nodes'][1]['config']['instructions'] = 'Decide carefully.';
        });

        $answer = Difference::between($from, $to);

        $this->assertFalse($answer['same']);
        $this->assertSame([[
            'id' => 'decide', 'type' => 'agent', 'type_was' => null,
            'settings' => [[
                'path' => ['instructions'],
                'was' => 'Decide whether to answer, using only the documents.', 'was_set' => true,
                'now' => 'Decide carefully.', 'now_set' => true,
            ]],
        ]], $answer['nodes']['changed']);
        $this->assertSame(4, $answer['nodes']['unchanged']);
    }

    public function test_a_nested_setting_has_a_path_and_a_key_with_a_dot_is_one_segment()
    {
        $settings = $this->settings(
            ['options' => ['effort' => 'medium'], 'a.b' => 1],
            ['options' => ['effort' => 'high'], 'a.b' => 2],
        );

        $this->assertSame(['a.b'], $settings[0]['path']);
        $this->assertSame(['options', 'effort'], $settings[1]['path']);
        $this->assertSame(['medium', 'high'], [$settings[1]['was'], $settings[1]['now']]);
    }

    public function test_a_key_added_and_a_key_removed_are_told_apart_from_null()
    {
        $settings = $this->settings(['gone' => 'x', 'nulled' => 'x'], ['new' => 'y', 'nulled' => null]);

        $this->assertSame([
            ['path' => ['gone'], 'was' => 'x', 'was_set' => true, 'now' => null, 'now_set' => false],
            ['path' => ['new'], 'was' => null, 'was_set' => false, 'now' => 'y', 'now_set' => true],
            ['path' => ['nulled'], 'was' => 'x', 'was_set' => true, 'now' => null, 'now_set' => true],
        ], $settings);

        // null set against the key absent is a change; null against null is not.
        $this->assertCount(1, $this->settings(['k' => null], []));
        $this->assertSame([], $this->settings(['k' => null], ['k' => null]));
    }

    public function test_one_and_one_point_zero_and_the_string_one_are_three_values()
    {
        $this->assertCount(1, $this->settings(['k' => 1], ['k' => 1.0]));
        $this->assertCount(1, $this->settings(['k' => 1], ['k' => '1']));
        $this->assertCount(1, $this->settings(['k' => 1.0], ['k' => '1']));
        $this->assertCount(1, $this->settings(['k' => 0], ['k' => false]));
        $this->assertSame([], $this->settings(['k' => 1.5], ['k' => 1.5]));
    }

    public function test_an_objects_key_order_is_no_change_and_a_lists_order_is()
    {
        $this->assertSame([], $this->settings(
            ['o' => ['b' => ['y' => 1, 'x' => 2], 'a' => 1]],
            ['o' => ['a' => 1, 'b' => ['x' => 2, 'y' => 1]]],
        ));
        $this->assertSame([], $this->settings(['l' => [['b' => 1, 'a' => 2]]], ['l' => [['a' => 2, 'b' => 1]]]));

        $settings = $this->settings(['l' => ['a', 'b']], ['l' => ['b', 'a']]);
        $this->assertSame([['path' => ['l'], 'was' => ['a', 'b'], 'was_set' => true, 'now' => ['b', 'a'], 'now_set' => true]], $settings);
    }

    public function test_an_object_against_a_scalar_a_list_or_nothing_is_one_setting()
    {
        $settings = $this->settings(['k' => ['a' => 1]], ['k' => 'text']);
        $this->assertSame([['path' => ['k'], 'was' => ['a' => 1], 'was_set' => true, 'now' => 'text', 'now_set' => true]], $settings);

        $settings = $this->settings(['k' => ['a' => 1]], ['k' => [1, 2]]);
        $this->assertSame(['a' => 1], $settings[0]['was']);
        $this->assertSame([1, 2], $settings[0]['now']);

        $settings = $this->settings([], ['k' => ['a' => 1]]);
        $this->assertSame([['path' => ['k'], 'was' => null, 'was_set' => false, 'now' => ['a' => 1], 'now_set' => true]], $settings);
    }

    public function test_an_empty_array_is_an_empty_object_beside_an_object_and_equal_to_another_empty_array()
    {
        // Empty on both sides: equal.
        $this->assertSame([], $this->settings(['k' => []], ['k' => []]));

        // Empty against an object: descended, so each key of the object is one added setting.
        $settings = $this->settings(['k' => []], ['k' => ['a' => 1]]);
        $this->assertSame([['path' => ['k', 'a'], 'was' => null, 'was_set' => false, 'now' => 1, 'now_set' => true]], $settings);
        $settings = $this->settings(['k' => ['a' => 1]], ['k' => []]);
        $this->assertSame([['path' => ['k', 'a'], 'was' => 1, 'was_set' => true, 'now' => null, 'now_set' => false]], $settings);

        // Empty against nothing: the key itself was added or removed.
        $settings = $this->settings([], ['k' => []]);
        $this->assertSame([['path' => ['k'], 'was' => null, 'was_set' => false, 'now' => [], 'now_set' => true]], $settings);

        // Empty against a list with items, a scalar or null: one setting, whole.
        $this->assertCount(1, $this->settings(['k' => []], ['k' => [1]]));
        $this->assertCount(1, $this->settings(['k' => []], ['k' => 'x']));
        $this->assertCount(1, $this->settings(['k' => []], ['k' => null]));
    }

    public function test_a_node_whose_type_changed_keeps_its_id_and_its_settings_are_compared()
    {
        $from = $this->stored($this->graph([$this->node('n', 'agent', ['a' => 1]), $this->node('m', 'agent', ['a' => 1])]));
        $to = $this->stored($this->graph([$this->node('n', 'guard', ['a' => 2]), $this->node('m', 'guard', ['a' => 1])]));

        $changed = Difference::between($from, $to)['nodes']['changed'];

        // A type changed and the config not: changed, with no settings.
        $this->assertSame(['id' => 'm', 'type' => 'guard', 'type_was' => 'agent', 'settings' => []], $changed[0]);
        $this->assertSame('guard', $changed[1]['type']);
        $this->assertSame('agent', $changed[1]['type_was']);
        $this->assertSame(['a'], $changed[1]['settings'][0]['path']);
    }

    public function test_nodes_added_and_removed_with_the_edges_that_came_and_went()
    {
        [$from, $to] = $this->twoVersions(function (&$file) {
            $graph = &$file['version']['graph'];
            $graph['nodes'][] = ['id' => 'thanks', 'type' => 'output', 'config' => ['text' => 'Thanks.']];
            $graph['nodes'] = array_values(array_filter($graph['nodes'], fn ($n) => $n['id'] !== 'declined'));
            $graph['edges'] = array_values(array_filter($graph['edges'], fn ($e) => $e['to'] !== 'declined'));
            $graph['edges'][] = ['from' => 'route', 'port' => 'declined', 'to' => 'thanks'];
        });

        $answer = Difference::between($from, $to);

        $this->assertSame([['id' => 'thanks', 'type' => 'output']], $answer['nodes']['added']);
        $this->assertSame([['id' => 'declined', 'type' => 'output']], $answer['nodes']['removed']);
        $this->assertSame([['from' => 'route', 'port' => 'declined', 'to' => 'thanks']], $answer['edges']['added']);
        $this->assertSame([['from' => 'route', 'port' => 'declined', 'to' => 'declined']], $answer['edges']['removed']);
        $this->assertSame(3, $answer['edges']['unchanged']);
        $this->assertFalse($answer['same']);
    }

    public function test_edges_are_compared_as_triples_and_a_renamed_port_is_one_removed_and_one_added()
    {
        $from = $this->stored($this->graph([], [
            ['from' => 'a', 'port' => 'out', 'to' => 'b'],
            ['from' => 'a', 'port' => 'out', 'to' => 'b'],
            ['from' => 'a', 'port' => 'x', 'to' => 'b'],
            ['from' => 'a', 'port' => 'only'],
            ['from' => 'a', 'port' => 1, 'to' => 'b'],
        ]));
        $to = $this->stored($this->graph([], [
            ['from' => 'a', 'port' => 'out', 'to' => 'b'],
            ['from' => 'a', 'port' => 'y', 'to' => 'b'],
            ['from' => 'a', 'port' => 'out', 'to' => 'b'],
        ]));

        $answer = Difference::between($from, $to)['edges'];

        $this->assertSame([['from' => 'a', 'port' => 'y', 'to' => 'b']], $answer['added']);
        $this->assertSame([['from' => 'a', 'port' => 'x', 'to' => 'b']], $answer['removed']);
        $this->assertSame(1, $answer['unchanged']);
    }

    public function test_a_documents_text_changed_one_added_and_a_base_removed_and_no_text_is_in_the_answer()
    {
        $from = $this->stored(null, [
            'site' => ['driver' => 'in_context', 'documents' => [
                ['name' => 'Services.txt', 'text' => 'The secret sentence of the old text.'],
                ['name' => 'Same.txt', 'text' => 'Kept.'],
            ]],
            'old' => ['driver' => 'in_context', 'documents' => [['name' => 'Gone.txt', 'text' => 'Removed text']]],
        ]);
        $to = $this->stored(null, [
            'site' => ['driver' => 'in_context', 'documents' => [
                ['name' => 'Services.txt', 'text' => 'The secret sentence of the new text.'],
                ['name' => 'Same.txt', 'text' => 'Kept.'],
                ['name' => 'Prices.txt', 'text' => 'Added text'],
            ]],
        ]);

        $answer = Difference::between($from, $to);

        $this->assertSame([['base' => 'site', 'document' => 'Prices.txt']], $answer['knowledge']['added']);
        $this->assertSame([['base' => 'site', 'document' => 'Services.txt']], $answer['knowledge']['changed']);
        $this->assertSame([['base' => 'old', 'document' => null], ['base' => 'old', 'document' => 'Gone.txt']], $answer['knowledge']['removed']);
        $this->assertSame(1, $answer['knowledge']['unchanged']);
        $encoded = json_encode($answer, JSON_THROW_ON_ERROR);
        foreach (['secret sentence', 'old text', 'new text', 'Removed text', 'Added text'] as $text) {
            $this->assertStringNotContainsString($text, $encoded);
        }
    }

    public function test_a_base_present_on_one_side_is_an_entry_with_no_document_before_its_documents()
    {
        $base = ['driver' => 'in_context', 'documents' => [['name' => 'B.txt', 'text' => 't'], ['name' => 'A.txt', 'text' => 't']]];

        $answer = Difference::between($this->stored(null, ['z' => $base]), $this->stored(null, ['y' => $base, 'z' => $base]));

        $this->assertSame([
            ['base' => 'y', 'document' => null],
            ['base' => 'y', 'document' => 'A.txt'],
            ['base' => 'y', 'document' => 'B.txt'],
        ], $answer['knowledge']['added']);
        $this->assertSame(2, $answer['knowledge']['unchanged']);
    }

    public function test_a_version_that_took_a_library_base_lists_the_base_and_each_document_as_added_and_the_key_is_not_a_text()
    {
        $site = ['driver' => 'in_context', 'documents' => [['name' => 'S.txt', 'text' => 't']]];
        $faq = ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'B.txt', 'text' => 'secret'], ['name' => 'A.txt', 'text' => 'secret']]];

        $answer = Difference::between($this->stored(null, ['site' => $site]), $this->stored(null, ['faq' => $faq, 'site' => $site]));

        $this->assertSame([
            ['base' => 'faq', 'document' => null],
            ['base' => 'faq', 'document' => 'A.txt'],
            ['base' => 'faq', 'document' => 'B.txt'],
        ], $answer['knowledge']['added']);
        $this->assertSame([], $answer['knowledge']['changed']);
        $this->assertSame(1, $answer['knowledge']['unchanged']);
        $this->assertStringNotContainsString('secret', json_encode($answer));
    }

    public function test_a_changed_driver_is_a_change_of_the_base_and_not_of_its_documents()
    {
        $documents = [['name' => 'A.txt', 'text' => 't'], ['name' => 'B.txt', 'text' => 't']];

        $answer = Difference::between(
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => $documents]]),
            $this->stored(null, ['site' => ['driver' => 'vector', 'documents' => $documents]]),
        );

        $this->assertSame([['base' => 'site', 'document' => null]], $answer['knowledge']['changed']);
        $this->assertSame(2, $answer['knowledge']['unchanged']);
    }

    public function test_a_changed_driver_of_a_base_that_holds_no_documents_is_a_change()
    {
        $answer = Difference::between(
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => []]]),
            $this->stored(null, ['site' => ['driver' => 'vector', 'documents' => []]]),
        );

        $this->assertSame([['base' => 'site', 'document' => null]], $answer['knowledge']['changed']);
        $this->assertSame(0, $answer['knowledge']['unchanged']);
        $this->assertFalse($answer['same']);
    }

    public function test_a_bases_documents_in_another_order_are_a_change_of_the_base()
    {
        $a = ['name' => 'A.txt', 'text' => 'a'];
        $b = ['name' => 'B.txt', 'text' => 'b'];

        $answer = Difference::between(
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => [$a, $b]]]),
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => [$b, $a]]]),
        );

        $this->assertSame([['base' => 'site', 'document' => null]], $answer['knowledge']['changed']);
        $this->assertSame([], $answer['knowledge']['added']);
        $this->assertSame([], $answer['knowledge']['removed']);
        $this->assertSame(2, $answer['knowledge']['unchanged']);
        $this->assertFalse($answer['same']);
    }

    public function test_documents_of_a_repeated_name_are_paired_by_occurrence()
    {
        $answer = Difference::between(
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => [
                ['name' => 'A.txt', 'text' => 'first'], ['name' => 'A.txt', 'text' => 'second'],
            ]]]),
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => [
                ['name' => 'A.txt', 'text' => 'first'], ['name' => 'A.txt', 'text' => 'second, changed'], ['name' => 'A.txt', 'text' => 'third'],
            ]]]),
        );

        $this->assertSame([['base' => 'site', 'document' => 'A.txt']], $answer['knowledge']['changed']);
        $this->assertSame([['base' => 'site', 'document' => 'A.txt']], $answer['knowledge']['added']);
        $this->assertSame([], $answer['knowledge']['removed']);
        $this->assertSame(1, $answer['knowledge']['unchanged']);
    }

    public function test_any_other_key_of_a_base_changed_is_a_change_of_the_base_and_its_value_is_not_in_the_answer()
    {
        $documents = [['name' => 'A.txt', 'text' => 't']];

        $answer = Difference::between(
            $this->stored(null, ['site' => ['driver' => 'in_context', 'source' => 'secret-source-one', 'documents' => $documents]]),
            $this->stored(null, ['site' => ['driver' => 'in_context', 'source' => 'secret-source-two', 'owner' => ['secret' => 'secret-owner'], 'documents' => $documents]]),
        );

        $this->assertSame([['base' => 'site', 'document' => null]], $answer['knowledge']['changed']);
        $this->assertSame(1, $answer['knowledge']['unchanged']);
        $encoded = json_encode($answer, JSON_THROW_ON_ERROR);
        foreach (['secret-source', 'secret-owner', 'in_context'] as $value) {
            $this->assertStringNotContainsString($value, $encoded);
        }
        // A base's keys in another order are no change.
        $same = Difference::between(
            $this->stored(null, ['site' => ['source' => 's', 'driver' => 'in_context', 'documents' => $documents]]),
            $this->stored(null, ['site' => ['documents' => $documents, 'driver' => 'in_context', 'source' => 's']]),
        );
        $this->assertTrue($same['same']);
    }

    public function test_any_other_key_of_a_document_changed_is_a_change_of_the_document_and_its_value_is_not_in_the_answer()
    {
        $answer = Difference::between(
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => [
                ['name' => 'A.txt', 'text' => 't', 'language' => 'secret-english'], ['name' => 'B.txt', 'text' => 't'],
            ]]]),
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => [
                ['name' => 'A.txt', 'text' => 't', 'language' => 'secret-lithuanian'], ['text' => 't', 'name' => 'B.txt'],
            ]]]),
        );

        $this->assertSame([['base' => 'site', 'document' => 'A.txt']], $answer['knowledge']['changed']);
        // A document's keys in another order are no change.
        $this->assertSame(1, $answer['knowledge']['unchanged']);
        $this->assertStringNotContainsString('secret-', json_encode($answer, JSON_THROW_ON_ERROR));
    }

    public function test_the_documents_counted_add_up_on_each_side()
    {
        $was = [['name' => 'A.txt', 'text' => '1'], ['name' => 'B.txt', 'text' => '2'], ['name' => 'A.txt', 'text' => '3'], ['name' => 'C.txt', 'text' => '4']];
        $now = [['name' => 'B.txt', 'text' => '2'], ['name' => 'A.txt', 'text' => '1'], ['name' => 'D.txt', 'text' => '5'], ['name' => 'C.txt', 'text' => 'changed']];

        $knowledge = Difference::between(
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => $was]]),
            $this->stored(null, ['site' => ['driver' => 'in_context', 'documents' => $now]]),
        )['knowledge'];

        $named = fn (array $entries) => count(array_filter($entries, fn ($entry) => $entry['document'] !== null));
        $this->assertSame(count($was), $named($knowledge['removed']) + $named($knowledge['changed']) + $knowledge['unchanged']);
        $this->assertSame(count($now), $named($knowledge['added']) + $named($knowledge['changed']) + $knowledge['unchanged']);
        $this->assertSame([['base' => 'site', 'document' => null], ['base' => 'site', 'document' => 'C.txt']], $knowledge['changed']);
        $this->assertSame([['base' => 'site', 'document' => 'D.txt']], $knowledge['added']);
        $this->assertSame([['base' => 'site', 'document' => 'A.txt']], $knowledge['removed']);
        $this->assertSame(2, $knowledge['unchanged']);
    }

    public function test_odd_knowledge_is_read_as_what_can_be_read()
    {
        $odd = [
            'str' => 'text',
            'nodocs' => ['driver' => 'in_context'],
            'badlist' => ['driver' => 'in_context', 'documents' => 'nope'],
            'site' => ['driver' => 'in_context', 'documents' => [
                'string', ['text' => 'no name'], ['name' => 5, 'text' => 'x'],
                ['name' => 'A.txt', 'text' => ['not', 'a string']],
                ['name' => 'A.txt', 'text' => 'repeated: a document of its own'],
            ]],
            'object' => ['driver' => 'in_context', 'documents' => ['a' => ['name' => 'A.txt', 'text' => 'x']]],
        ];

        $answer = Difference::between($this->stored(null, 'string'), $this->stored(null, $odd));

        $this->assertSame([
            ['base' => 'badlist', 'document' => null],
            ['base' => 'nodocs', 'document' => null],
            ['base' => 'object', 'document' => null],
            ['base' => 'site', 'document' => null],
            ['base' => 'site', 'document' => 'A.txt'],
            ['base' => 'site', 'document' => 'A.txt'],
        ], $answer['knowledge']['added']);
        // Two documents of one name are two, and one whose text is not a string is a document still.
        $same = Difference::between($this->stored(null, $odd), $this->stored(null, $odd));
        $this->assertSame(2, $same['knowledge']['unchanged']);
        $this->assertTrue($same['same']);
        $this->assertJson(json_encode($answer, JSON_THROW_ON_ERROR));

        // What cannot be read as a document is still part of its base: a change of it is a change of the base.
        $changed = $odd;
        $changed['site']['documents'][1] = ['text' => 'no name, changed'];
        $changed['badlist']['documents'] = 'nope, changed';
        $changed['object']['documents']['a']['text'] = 'y';
        $answer = Difference::between($this->stored(null, $odd), $this->stored(null, $changed));
        $this->assertSame([
            ['base' => 'badlist', 'document' => null],
            ['base' => 'object', 'document' => null],
            ['base' => 'site', 'document' => null],
        ], $answer['knowledge']['changed']);
        $this->assertSame(2, $answer['knowledge']['unchanged']);
        $encoded = json_encode($answer, JSON_THROW_ON_ERROR);
        foreach (['no name', 'nope'] as $value) {
            $this->assertStringNotContainsString($value, $encoded);
        }
    }

    public function test_components_changed_added_and_removed_are_told_by_name()
    {
        $answer = Difference::between(
            $this->stored(null, null, ['node:classify' => '2', 'same' => '1', 'gone' => 'v1', 'int' => 3, 'array' => ['x']]),
            $this->stored(null, null, ['node:classify' => '3', 'same' => 1, 'new' => '1.0', 'int' => '3', 'array' => ['y']]),
        );

        $this->assertSame([
            ['name' => 'gone', 'was' => 'v1', 'now' => null],
            ['name' => 'new', 'was' => null, 'now' => '1.0'],
            ['name' => 'node:classify', 'was' => '2', 'now' => '3'],
        ], $answer['components']);
        $this->assertFalse($answer['same']);
    }

    public function test_same_is_true_only_when_every_list_is_empty()
    {
        $base = fn () => $this->stored($this->graph([$this->node('n')], [['from' => 'n', 'port' => 'out', 'to' => 'n']]), ['s' => ['driver' => 'd', 'documents' => []]], ['c' => '1']);

        $this->assertTrue(Difference::between($base(), $base())['same']);
        $this->assertFalse(Difference::between($base(), $this->stored($this->graph([$this->node('n')], []), ['s' => ['driver' => 'd', 'documents' => []]], ['c' => '1']))['same']);
        $this->assertFalse(Difference::between($base(), $this->stored($this->graph([$this->node('n')], [['from' => 'n', 'port' => 'out', 'to' => 'n']]), ['s' => ['driver' => 'd', 'documents' => []]], ['c' => '2']))['same']);
        $this->assertFalse(Difference::between($base(), $this->stored($this->graph([$this->node('n', 'other')], [['from' => 'n', 'port' => 'out', 'to' => 'n']]), ['s' => ['driver' => 'd', 'documents' => []]], ['c' => '1']))['same']);
    }

    public function test_every_odd_shape_of_a_stored_graph_is_compared_without_an_exception()
    {
        $good = $this->stored($this->graph([$this->node('a', 'agent', ['k' => 1])], [['from' => 'a', 'port' => 'out', 'to' => 'a']]));
        $odd = [
            'not an array' => null,
            'a string' => 'text',
            'nodes not a list' => ['nodes' => ['a' => ['id' => 'a', 'type' => 'agent']], 'edges' => 'x'],
            'nodes a scalar' => ['nodes' => 5, 'edges' => 5],
            'node a string' => ['nodes' => ['a', 5, null]],
            'node without an id' => ['nodes' => [['type' => 'agent'], ['id' => 7, 'type' => 'agent']]],
            'config a list' => ['nodes' => [['id' => 'a', 'type' => 'agent', 'config' => [1, 2]]]],
            'config a string' => ['nodes' => [['id' => 'a', 'type' => 'agent', 'config' => 'text']]],
            'config null' => ['nodes' => [['id' => 'a', 'type' => 'agent', 'config' => null]]],
            'type not a string' => ['nodes' => [['id' => 'a', 'type' => ['x'], 'config' => ['k' => 1]]]],
            'edges not triples' => ['nodes' => [], 'edges' => [['from' => 'a'], 'x', ['from' => 1, 'port' => 'p', 'to' => 't']]],
        ];

        foreach ($odd as $name => $graph) {
            foreach ([[$good, $this->stored($graph)], [$this->stored($graph), $good], [$this->stored($graph), $this->stored($graph)]] as [$from, $to]) {
                $answer = Difference::between($from, $to);
                $this->assertJson(json_encode($answer, JSON_THROW_ON_ERROR), $name);
            }
        }

        // A config that is not an object is taken as empty: against an empty config nothing differs.
        foreach (['config a list', 'config a string', 'config null'] as $name) {
            $answer = Difference::between($this->stored($odd[$name]), $this->stored($this->graph([$this->node('a')])));
            $this->assertSame([], $answer['nodes']['changed'], $name);
            $this->assertSame(1, $answer['nodes']['unchanged'], $name);
        }
        // A type that is not a string reads as ''.
        $answer = Difference::between($this->stored($odd['type not a string']), $this->stored($this->graph([$this->node('a', 'agent', ['k' => 1])])));
        $this->assertSame('', $answer['nodes']['changed'][0]['type_was']);
        $this->assertSame('agent', $answer['nodes']['changed'][0]['type']);
        // A graph that is not an array has no nodes.
        $answer = Difference::between($this->stored($odd['a string']), $good);
        $this->assertSame([['id' => 'a', 'type' => 'agent']], $answer['nodes']['added']);
        // A node of a repeated id: the first wins.
        $twice = $this->stored($this->graph([$this->node('a', 'agent', ['k' => 1]), $this->node('a', 'guard', ['k' => 2])]));
        $this->assertTrue(Difference::between($twice, $good)['nodes']['changed'] === []);
        // Odd knowledge and host.
        $answer = Difference::between($this->stored(null, 5, 'text'), $this->stored(null, null, null));
        $this->assertTrue($answer['same']);
    }

    public function test_two_versions_of_node_types_this_application_does_not_register_are_compared()
    {
        $from = $this->stored($this->graph([$this->node('a', 'vendor.unknown', ['x' => 1])]));
        $to = $this->stored($this->graph([$this->node('a', 'vendor.unknown', ['x' => 2]), $this->node('b', 'vendor.other')]));

        $answer = Difference::between($from, $to);

        $this->assertSame([['id' => 'b', 'type' => 'vendor.other']], $answer['nodes']['added']);
        $this->assertSame('vendor.unknown', $answer['nodes']['changed'][0]['type']);
    }

    public function test_ids_and_paths_are_sorted_by_strcmp_so_ten_comes_before_nine()
    {
        $from = $this->stored($this->graph([]));
        $to = $this->stored($this->graph([$this->node('9'), $this->node('10'), $this->node('b'), $this->node('B')]));

        $this->assertSame(['10', '9', 'B', 'b'], array_column(Difference::between($from, $to)['nodes']['added'], 'id'));

        $settings = $this->settings(['a' => ['z' => 0], '10' => 0, '9' => 0, 'a.b' => 0], ['a' => ['z' => 1], '10' => 1, '9' => 1, 'a.b' => 1]);
        $this->assertSame([['10'], ['9'], ['a', 'z'], ['a.b']], array_column($settings, 'path'));

        // A shorter path comes before a longer one it prefixes.
        $settings = $this->settings(['a' => 1], ['a' => ['b' => 1]]);
        $this->assertSame([['a']], array_column($settings, 'path'));
        $settings = $this->settings(['a' => ['b' => 1], 'c' => 1], ['a' => ['b' => 2, 'd' => 1], 'c' => 2]);
        $this->assertSame([['a', 'b'], ['a', 'd'], ['c']], array_column($settings, 'path'));
    }

    public function test_numeric_keys_of_a_config_are_strings_in_a_path()
    {
        $settings = $this->settings(['5' => 'a', 'o' => ['7' => 'a']], ['5' => 'b', 'o' => ['7' => 'b']]);

        $this->assertSame([['5'], ['o', '7']], array_column($settings, 'path'));
    }

    public function test_the_comparison_runs_no_query_when_both_models_are_loaded()
    {
        [$from, $to] = $this->twoVersions(function (&$file) {
            $file['version']['graph']['nodes'][1]['config']['instructions'] = 'Changed.';
        });

        DB::flushQueryLog();
        DB::enableQueryLog();
        Difference::between($from, $to);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $queries);
    }

    /** A version held in memory whose stored skills are these, as their JSON column would be read; nothing else in it. */
    private function holding(mixed $skills): Version
    {
        return (new Version)->setRawAttributes(['skills' => is_string($skills) ? $skills : json_encode($skills, JSON_THROW_ON_ERROR)]);
    }

    /** @return array{description: mixed, instructions: mixed, tools: mixed} */
    private function skill(mixed $instructions = 'Write it short.', mixed $tools = [], mixed $description = 'Drafts a message.'): array
    {
        return ['description' => $description, 'instructions' => $instructions, 'tools' => $tools];
    }

    public function test_two_versions_holding_no_skill_differ_in_none(): void
    {
        foreach ([null, 'null', '[]', '{}', json_encode(['a', 'b']), '"a"'] as $stored) {
            $answer = Difference::between($this->holding($stored), $this->holding(null));

            $this->assertSame([], $answer['skills']);
            $this->assertTrue($answer['same']);
        }
    }

    public function test_skills_added_removed_and_changed_are_listed_by_name_with_the_parts_that_changed(): void
    {
        $answer = Difference::between(
            $this->holding([
                'zeta' => $this->skill(),
                'text' => $this->skill('Old.'),
                'tools' => $this->skill(tools: ['a', 'b']),
                'line' => $this->skill(description: 'Old line.'),
                'all' => $this->skill('Old.', ['a'], 'Old line.'),
                'kept' => $this->skill(tools: ['a']),
                'removed' => $this->skill(),
            ]),
            $this->holding([
                'added' => $this->skill(),
                // Keys in another order are the same copy.
                'kept' => ['tools' => ['a'], 'instructions' => 'Write it short.', 'description' => 'Drafts a message.'],
                'all' => $this->skill('New.', ['b'], 'New line.'),
                'line' => $this->skill(description: 'New line.'),
                'tools' => $this->skill(tools: ['b', 'a']),
                'text' => $this->skill('New.'),
                'zeta' => $this->skill(),
            ]),
        );

        $this->assertFalse($answer['same']);
        $this->assertSame([
            ['name' => 'added', 'change' => 'added', 'parts' => [], 'before' => null, 'after' => null],
            ['name' => 'all', 'change' => 'changed', 'parts' => ['text', 'tools', 'description'], 'before' => 'Old.', 'after' => 'New.'],
            ['name' => 'line', 'change' => 'changed', 'parts' => ['description'], 'before' => null, 'after' => null],
            ['name' => 'removed', 'change' => 'removed', 'parts' => [], 'before' => null, 'after' => null],
            ['name' => 'text', 'change' => 'changed', 'parts' => ['text'], 'before' => 'Old.', 'after' => 'New.'],
            ['name' => 'tools', 'change' => 'changed', 'parts' => ['tools'], 'before' => null, 'after' => null],
        ], $answer['skills']);
    }

    public function test_an_odd_copy_is_compared_by_the_parts_it_has_and_never_throws(): void
    {
        $answer = Difference::between(
            $this->holding(['odd' => 'not a copy', 'odder' => 5, 'half' => ['instructions' => ['a list'], 'tools' => 'x']]),
            $this->holding(['odd' => $this->skill(), 'odder' => 'still not one', 'half' => ['instructions' => 'Text.', 'tools' => 'x']]),
        );
        $this->assertJson(json_encode($answer, JSON_THROW_ON_ERROR));

        $this->assertSame([
            ['name' => 'half', 'change' => 'changed', 'parts' => ['text'], 'before' => null, 'after' => 'Text.'],
            ['name' => 'odd', 'change' => 'changed', 'parts' => ['text', 'tools', 'description'], 'before' => null, 'after' => 'Write it short.'],
        ], $answer['skills']);
    }

    public function test_a_skill_named_by_digits_is_named_as_text(): void
    {
        $answer = Difference::between($this->holding(null), $this->holding(['12' => $this->skill()]));

        $this->assertSame('12', $answer['skills'][0]['name']);
    }
}
