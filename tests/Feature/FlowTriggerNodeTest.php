<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The node that starts a flow when a run of another flow ends. */
class FlowTriggerNodeTest extends TestCase
{
    use RefreshDatabase;

    private const NEEDS = 'a flow trigger needs a flow and at least one ending';

    private const BAD_FIELDS = 'fields must list at most 20 paths of the output, each once, such as order.id';

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function trigger(array $config = []): array
    {
        return ['id' => 'start', 'type' => 'trigger.flow', 'config' => $config + ['flow' => 'orders', 'on' => ['done']]];
    }

    private function graphOf(array $trigger, string $text = 'Run {{ input.run }}'): array
    {
        return [
            'schema' => 1,
            'nodes' => [$trigger, ['id' => 'end', 'type' => 'output', 'config' => ['text' => $text]]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ];
    }

    /** @return list<string> */
    private function problemsOf(array $graph): array
    {
        try {
            Graph::fromArray($graph, $this->registry());
        } catch (InvalidGraph $error) {
            return $error->problems();
        }

        return [];
    }

    private function draft(array $trigger, string $slug = 'follow-up'): Version
    {
        return Version::draft(Flow::create(['slug' => $slug, 'name' => 'Follow up']), Graph::fromArray($this->graphOf($trigger), $this->registry()));
    }

    // Fails without: the type trigger.flow being registered as a trigger that asks nothing about the flow it names.
    public function test_a_graph_that_starts_at_a_flows_end_is_sound(): void
    {
        foreach (['orders', 'no-flow-has-this-slug', 'follow-up'] as $slug) {
            $this->assertSame([], $this->problemsOf($this->graphOf($this->trigger(['flow' => $slug]))), $slug);
        }
        $this->assertSame('trigger.flow', Graph::fromArray($this->graphOf($this->trigger(['on' => ['refused', 'done', 'failed']])), $this->registry())->trigger()['type']);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function withoutAFlowOrAnEnding(): array
    {
        return [
            'no flow' => [['on' => ['done']]],
            'a flow that is no slug' => [['flow' => 'Not A Slug', 'on' => ['done']]],
            'a flow that is no text' => [['flow' => 7, 'on' => ['done']]],
            'a slug of 65 characters' => [['flow' => str_repeat('a', 65), 'on' => ['done']]],
            'no endings' => [['flow' => 'orders']],
            'an empty list' => [['flow' => 'orders', 'on' => []]],
            'an ending there is not' => [['flow' => 'orders', 'on' => ['ended']]],
            'one twice' => [['flow' => 'orders', 'on' => ['done', 'done']]],
            'a string' => [['flow' => 'orders', 'on' => 'done']],
            'four entries' => [['flow' => 'orders', 'on' => ['done', 'failed', 'refused', 'done']]],
        ];
    }

    // Fails without: problems() asking for a flow and one to three endings, each once.
    #[DataProvider('withoutAFlowOrAnEnding')]
    public function test_a_flow_and_an_ending_are_needed(array $config): void
    {
        $graph = $this->graphOf(['id' => 'start', 'type' => 'trigger.flow', 'config' => $config]);

        $this->assertSame(['start: '.self::NEEDS], $this->problemsOf($graph));
    }

    /** @return array<string, array{0: mixed}> */
    public static function badFields(): array
    {
        return [
            'a string' => ['summary'],
            'null' => [null],
            '21 paths' => [array_map(fn (int $at) => "f{$at}", range(1, 21))],
            'one twice' => [['summary', 'summary']],
            'a space' => [['order total']],
            'two dots' => [['order..id']],
            'a leading dot' => [['.id']],
            'a star' => [['items.*.id']],
            'an empty string' => [['']],
            'a new line' => [["summary\n"]],
            'no text' => [[7]],
            '191 characters' => [[str_repeat('a', 191)]],
        ];
    }

    // Fails without: problems() holding `fields` to a list of at most 20 paths, each once.
    #[DataProvider('badFields')]
    public function test_fields_are_paths_each_once(mixed $fields): void
    {
        $this->assertSame(['start: '.self::BAD_FIELDS], $this->problemsOf($this->graphOf($this->trigger(['fields' => $fields]))));
    }

    // Fails without: PATH, PATH_LENGTH and MOST_FIELDS taking what they allow.
    public function test_sound_fields_are_no_problem(): void
    {
        $sound = [
            [], ['fields' => []], ['fields' => ['summary', 'order.id', 'order']],
            ['fields' => array_map(fn (int $at) => "f{$at}", range(1, 20))], ['fields' => [str_repeat('a', 190)]],
        ];

        foreach ($sound as $config) {
            $this->assertSame([], $this->problemsOf($this->graphOf($this->trigger($config))));
        }
    }

    // Fails without: problems() taking a condition on a named field.
    public function test_conditions_on_the_named_fields_are_sound(): void
    {
        foreach (['summary', 'order.id'] as $field) {
            foreach ([['equals' => 'a'], ['not_equals' => null], ['in' => [1, 2]]] as $operator) {
                $config = ['fields' => ['summary', 'order.id'], 'when' => [['field' => $field] + $operator]];

                $this->assertSame([], $this->problemsOf($this->graphOf($this->trigger($config))));
            }
        }
    }

    // Fails without: a condition on a field that may not go being the node's problem, counted from 1.
    public function test_a_condition_on_a_field_the_trigger_does_not_name_is_the_nodes_problem(): void
    {
        $when = [['field' => 'summary', 'equals' => 'a'], ['field' => 'total', 'equals' => 1]];

        $this->assertSame(
            ['start: condition 2: "total" is not among the fields that may go'],
            $this->problemsOf($this->graphOf($this->trigger(['fields' => ['summary'], 'when' => $when]))),
        );
        $this->assertSame([
            'start: condition 1: "summary" is not among the fields that may go',
            'start: condition 2: "total" is not among the fields that may go',
        ], $this->problemsOf($this->graphOf($this->trigger(['when' => $when]))));
    }

    // Fails without: a list that is too long being one fault, with no sentence for each of its conditions.
    public function test_eleven_conditions_give_one_sentence(): void
    {
        $config = ['fields' => ['summary'], 'when' => array_fill(0, 11, ['field' => 'total', 'equals' => 1])];

        $this->assertSame(['start: when must list one to ten conditions, or be left out'], $this->problemsOf($this->graphOf($this->trigger($config))));
    }

    // Fails without: no condition being judged against `fields` that cannot be read.
    public function test_unsound_fields_are_the_one_fault_of_a_condition_on_a_listed_name(): void
    {
        $config = ['fields' => ['summary', 'order total'], 'when' => [['field' => 'summary', 'equals' => 1]]];

        $this->assertSame(['start: '.self::BAD_FIELDS], $this->problemsOf($this->graphOf($this->trigger($config))));
    }

    // Fails without: a condition with no field to name getting that sentence alone.
    public function test_an_empty_field_gives_one_sentence(): void
    {
        $config = ['fields' => ['summary'], 'when' => [['field' => '', 'equals' => 1]]];

        $this->assertSame(['start: condition 1 needs a field'], $this->problemsOf($this->graphOf($this->trigger($config))));
    }

    // Fails without: the conditions judged as an event trigger's are, with no events that `changed` could ask.
    public function test_changed_and_an_unsound_condition_have_the_sentences_an_event_trigger_gives(): void
    {
        $when = [['field' => 'summary', 'changed' => true], ['field' => 'summary'], 'no object'];

        $this->assertSame([
            'start: condition 1: changed needs a record whose events list updated',
            'start: condition 2 needs exactly one of changed, equals, not_equals, in, contains and not_contains',
            'start: condition 3 must be an object',
        ], $this->problemsOf($this->graphOf($this->trigger(['fields' => ['summary'], 'when' => $when]))));
    }

    // Fails without: `when` being judged wherever the config holds the key.
    public function test_an_empty_list_of_conditions_is_refused(): void
    {
        foreach ([[], null, 'summary', ['field' => 'summary', 'equals' => 1]] as $when) {
            $this->assertSame(
                ['start: when must list one to ten conditions, or be left out'],
                $this->problemsOf($this->graphOf($this->trigger(['when' => $when]))),
            );
        }
    }

    // Fails without: a path longer than a condition's field can be staying refused as a condition's field.
    public function test_a_condition_on_a_path_longer_than_64_characters_is_refused(): void
    {
        $path = str_repeat('a', 65);
        $config = ['fields' => [$path], 'when' => [['field' => $path, 'equals' => 1]]];

        $this->assertSame(['start: condition 1 needs a field'], $this->problemsOf($this->graphOf($this->trigger($config))));
    }

    // Fails without: problems() refusing the window a record's and an event's trigger may have.
    public function test_a_window_is_refused(): void
    {
        foreach ([30, null] as $seconds) {
            $this->assertSame(
                ['start: a flow trigger gathers nothing: leave coalesce_seconds out'],
                $this->problemsOf($this->graphOf($this->trigger(['coalesce_seconds' => $seconds]))),
            );
        }
    }

    // Fails without: gives() naming the five keys of the started run's input and a row for each named path and the group above it.
    public function test_it_gives_the_ended_runs_keys_and_each_named_path(): void
    {
        $node = $this->registry()->nodeType('trigger.flow');
        $keys = [
            ['path' => 'flow', 'type' => 'string'],
            ['path' => 'run', 'type' => 'integer'],
            ['path' => 'status', 'type' => 'string'],
            ['path' => 'failure', 'type' => 'string'],
            ['path' => 'fields', 'type' => 'group'],
        ];

        $this->assertSame(
            [...$keys, ['path' => 'fields.summary', 'type' => 'any'], ['path' => 'fields.order', 'type' => 'group'], ['path' => 'fields.order.id', 'type' => 'any']],
            $node->gives(['fields' => ['summary', 'order.id']]),
        );
        $this->assertSame($keys, $node->gives([]));
        $this->assertSame($keys, $node->gives(['fields' => ['summary', 'order total']]));
    }

    // Fails without: uses() answering nothing and callsModel() answering no: a version that calls a model is evaluated first.
    public function test_it_uses_no_component_and_a_flow_of_it_and_a_tool_needs_no_evaluation(): void
    {
        $this->registry()->tool('notify', fn () => null);
        $graph = [
            'schema' => 1,
            'nodes' => [$this->trigger(), ['id' => 'act', 'type' => 'tool', 'config' => ['tool' => 'notify']]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'act']],
        ];
        $version = Version::draft(Flow::create(['slug' => 'follow-up', 'name' => 'Follow up']), Graph::fromArray($graph, $this->registry()));

        $this->assertSame([], $this->registry()->nodeType('trigger.flow')->uses($this->trigger()['config']));
        $this->assertNull($version->whyNotActivatable());
    }

    // Fails without: run() putting out the run's input.
    public function test_the_trigger_puts_out_the_runs_input(): void
    {
        $version = $this->draft($this->trigger());

        $run = $this->app->make(Interpreter::class)->run($version, ['flow' => 'orders', 'run' => 41, 'status' => 'done', 'failure' => null, 'fields' => []]);

        $this->assertSame('Run 41', $run->output['text']);
    }

    // Fails without: trigger() being true for the type, so a second trigger is counted.
    public function test_a_graph_still_takes_one_trigger(): void
    {
        $graph = $this->graphOf($this->trigger());
        $graph['nodes'][] = ['id' => 'other', 'type' => 'trigger.manual'];
        $graph['edges'][] = ['from' => 'other', 'port' => 'out', 'to' => 'end'];

        $this->assertContains('a graph needs exactly one trigger, found 2', $this->problemsOf($graph));
    }
}
