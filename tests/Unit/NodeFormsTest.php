<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Nodes\ModelFields;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class NodeFormsTest extends TestCase
{
    private const KINDS = ['text', 'long_text', 'number', 'choice', 'names', 'toggle', 'json', 'schema'];

    private const SOURCES = ['models', 'tools', 'skills', 'guards', 'histories', 'knowledge', 'records', 'events'];

    /** @return array<string, array{0: string}> */
    public static function types(): array
    {
        $types = [];
        foreach (['trigger.manual', 'trigger.chat', 'trigger.schedule', 'trigger.webhook', 'trigger.record', 'trigger.event', 'agent', 'classify', 'judge', 'condition', 'guard', 'delay', 'approval', 'tool', 'output'] as $type) {
            $types[$type] = [$type];
        }

        return $types;
    }

    #[DataProvider('types')]
    public function test_every_field_is_shaped_as_the_contract_says(string $type): void
    {
        $keys = [];
        foreach ($this->app->make(Registry::class)->nodeType($type)->form() as $field) {
            $this->assertSame([], array_diff(array_keys($field), ['key', 'label', 'kind', 'help', 'options', 'also']));
            foreach (['key', 'label', 'kind', 'help'] as $name) {
                $this->assertIsString($field[$name] ?? null, "{$type}: {$name}");
                $this->assertNotSame('', $field[$name]);
            }
            $this->assertContains($field['kind'], self::KINDS);
            $this->assertStringEndsWith('.', $field['help']);

            if (! array_key_exists('options', $field)) {
                $this->assertNotContains($field['kind'], ['choice', 'names'], "{$type}.{$field['key']} needs options");
            } else {
                $this->assertContains($field['kind'], ['choice', 'names']);
                $options = $field['options'];
                if (is_string($options)) {
                    $this->assertContains($options, self::SOURCES);
                } else {
                    $this->assertIsArray($options);
                    $this->assertNotSame([], $options);
                    foreach ($options as $value => $label) {
                        $this->assertIsString($label);
                        if (! array_is_list($options)) {
                            $this->assertIsString($value);
                        }
                    }
                }
            }
            if (array_key_exists('also', $field)) {
                $this->assertContains($field['kind'], ['choice', 'names']);
                $this->assertContains($field['options'] ?? null, self::SOURCES, "{$type}.{$field['key']}: also goes beside a source");
                $this->assertIsArray($field['also']);
                $this->assertNotSame([], $field['also']);
                foreach ($field['also'] as $value => $label) {
                    $this->assertIsString($label);
                    if (! array_is_list($field['also'])) {
                        $this->assertIsString($value);
                    }
                }
            }
            $keys[] = $field['key'];
        }
        $this->assertSame($keys, array_values(array_unique($keys)), "{$type} names a key twice");
    }

    #[DataProvider('types')]
    public function test_every_key_a_form_names_is_a_key_its_type_reads(string $type): void
    {
        $documented = $this->documentedKeys($type);
        foreach ($this->app->make(Registry::class)->nodeType($type)->form() as $field) {
            $this->assertContains($field['key'], $documented, "{$type}.{$field['key']} is not in the node types page's table");
        }
    }

    public function test_every_field_of_every_type_is_pinned(): void
    {
        $registry = $this->app->make(Registry::class);
        $stops = ['refused' => 'the model refuses', 'cut' => 'the reply is cut short'];
        $none = ['none' => 'None'];
        $gathers = ['when' => ['json', 'Conditions', null, null], 'coalesce_seconds' => ['number', 'One run for the events of', null, null]];
        $model = [
            'model' => ['choice', 'Model', 'models', null],
            'provider' => ['text', 'Provider', null, null],
            'max_tokens' => ['number', 'Max tokens', null, null],
            'timeout' => ['number', 'Timeout, seconds', null, null],
        ];
        $expected = [
            'trigger.manual' => [],
            'trigger.chat' => [],
            'trigger.schedule' => [],
            'trigger.webhook' => [],
            'trigger.record' => [
                'record' => ['choice', 'Record', 'records', null],
                'on' => ['names', 'Events', ['created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted'], null],
                ...$gathers,
            ],
            'trigger.event' => ['event' => ['choice', 'Event', 'events', null], ...$gathers],
            'agent' => [
                'instructions' => ['long_text', 'Instructions', null, null],
                'prompt' => ['long_text', 'Prompt', null, null],
                ...$model,
                'knowledge' => ['names', 'Knowledge', 'knowledge', null],
                'tools' => ['names', 'Tools', 'tools', null],
                'skills' => ['names', 'Skills', 'skills', null],
                'preload' => ['names', 'Given at once', 'skills', null],
                'history' => ['choice', 'History', 'histories', $none],
                'max_steps' => ['number', 'Max steps', null, null],
                'stops' => ['names', 'Leave by a port of its own when', $stops, null],
                'output' => ['schema', 'Structured answer', null, null],
            ],
            'classify' => [
                'classes' => ['json', 'Classes', null, null],
                'route' => ['text', 'Route', null, null],
                'input' => ['long_text', 'Input', null, null],
                'instructions' => ['long_text', 'Instructions', null, null],
                ...$model,
                'knowledge' => ['names', 'Knowledge', 'knowledge', null],
                'history' => ['choice', 'History', 'histories', $none],
                'stops' => ['names', 'Leave by a port of its own when', $stops, null],
            ],
            'judge' => [
                'rubric' => ['long_text', 'Rubric', null, null],
                'subject' => ['long_text', 'Subject', null, null],
                'retries' => ['number', 'Retries', null, null],
                'feedback_for' => ['text', 'Feedback for the agent', null, null],
                ...$model,
                'knowledge' => ['names', 'Knowledge', 'knowledge', null],
            ],
            'condition' => ['cases' => ['json', 'Cases', null, null]],
            'guard' => [
                'use' => ['choice', 'Guard', 'guards', null],
                'text' => ['long_text', 'Text', null, null],
            ],
            'delay' => ['for' => ['text', 'Wait for', null, null]],
            'approval' => [
                'question' => ['text', 'Question', null, null],
                'show' => ['long_text', 'Show', null, null],
                'limit' => ['text', 'Limit', null, null],
                'rounds' => ['number', 'Rounds', null, null],
                'feedback_for' => ['text', 'Feedback for', null, null],
            ],
            'tool' => [
                'tool' => ['choice', 'Tool', 'tools', null],
                'arguments' => ['json', 'Arguments', null, null],
            ],
            'output' => [
                'text' => ['long_text', 'Text', null, null],
                'data' => ['json', 'Data', null, null],
            ],
        ];

        foreach ($expected as $type => $fields) {
            $actual = [];
            foreach ($registry->nodeType($type)->form() as $field) {
                $actual[$field['key']] = [$field['kind'], $field['label'], $field['options'] ?? null, $field['also'] ?? null];
            }
            $this->assertSame($fields, $actual, $type);
        }
    }

    public function test_the_fields_a_type_cannot_be_without_end_their_help_with_required(): void
    {
        $registry = $this->app->make(Registry::class);
        $required = ['agent' => ['instructions'], 'judge' => ['rubric'], 'classify' => ['classes'], 'condition' => ['cases'], 'guard' => ['use'], 'delay' => ['for'], 'approval' => ['question', 'show'], 'tool' => ['tool']];

        foreach (array_keys(self::types()) as $type) {
            foreach ($registry->nodeType($type)->form() as $field) {
                $this->assertSame(
                    in_array($field['key'], $required[$type] ?? [], true),
                    str_ends_with($field['help'], ' Required.'),
                    "{$type}.{$field['key']}",
                );
            }
        }
    }

    public function test_the_knowledge_field_of_the_three_nodes_that_name_a_base_says_what_a_library_base_is(): void
    {
        $registry = $this->app->make(Registry::class);
        $help = fn (string $after) => "Knowledge bases whose documents go after the {$after}, whole, on every call, in the order they were ticked. Listed here: the bases this version holds, then the library's others. A base of the library is copied into the version when it is saved, and left out again when no node names it.";

        foreach (['agent' => 'instructions', 'classify' => 'instructions', 'judge' => 'rubric'] as $type => $after) {
            $field = collect($registry->nodeType($type)->form())->firstWhere('key', 'knowledge');

            $this->assertSame($help($after), $field['help'], $type);
            $this->assertSame(['key', 'label', 'kind', 'help', 'options'], array_keys($field), $type);
            $this->assertSame(['Knowledge', 'names', 'knowledge'], [$field['label'], $field['kind'], $field['options']], $type);
        }
    }

    // Fails without: the words of the approval's form, which the approved mockup draws.
    public function test_the_approval_form_says_what_the_mockup_says()
    {
        $form = $this->app->make(Registry::class)->nodeType('approval')->form();

        $this->assertSame([
            ['question', 'Question', 'What the person is asked, as "Publish this?". Required.'],
            ['show', 'Show', 'What the person reads before answering, a template, as "{{ nodes.draft.text }}". Required.'],
            ['limit', 'Limit', 'How long it waits for an answer, as "5 hours" or "3 days", from 1 hour to 30 days. 3 days when left empty.'],
            ['rounds', 'Rounds', 'How many times a no leads back, from 1 to 10. 3 when left empty.'],
            ['feedback_for', 'Feedback for', 'The agent that gets the note of a no. It is given the shown text as its reply that was turned down and the note as the reason.'],
        ], array_map(fn (array $field) => [$field['key'], $field['label'], $field['help']], $form));
    }

    public function test_the_three_model_nodes_share_their_model_fields(): void
    {
        $registry = $this->app->make(Registry::class);
        $shared = ModelFields::form();

        $this->assertSame(['model', 'provider', 'max_tokens', 'timeout'], array_column($shared, 'key'));
        $this->assertNotContains('options', array_column($shared, 'key'));

        foreach (['agent', 'classify', 'judge'] as $type) {
            $form = collect($registry->nodeType($type)->form())->keyBy('key');
            foreach ($shared as $field) {
                $this->assertSame($field, $form[$field['key']], "{$type}.{$field['key']}");
            }
        }
    }

    public function test_a_trigger_has_no_form(): void
    {
        $registry = $this->app->make(Registry::class);

        $this->assertSame([], $registry->nodeType('trigger.manual')->form());
        $this->assertSame([], $registry->nodeType('trigger.chat')->form());
        $this->assertSame([], $registry->nodeType('trigger.schedule')->form());
        $this->assertSame([], $registry->nodeType('trigger.webhook')->form());
    }

    /** @return list<string> every key in backticks in the first column of the tables under the type's heading in the node types page */
    private function documentedKeys(string $type): array
    {
        $page = file_get_contents(__DIR__.'/../../docs/reference/node-types.md');
        $start = strpos($page, "\n### `{$type}`\n");
        $this->assertNotFalse($start, "The node types page has no heading for {$type}");
        $section = substr($page, $start + 1);
        $end = preg_match('/\n### /', $section, $m, PREG_OFFSET_CAPTURE, 5) ? $m[0][1] : strlen($section);
        $section = substr($section, 0, $end);

        $keys = [];
        foreach (explode("\n", $section) as $line) {
            if (preg_match('/^\|([^|]*)\|/', $line, $cell)) {
                preg_match_all('/`([a-z_]+)`/', $cell[1], $found);
                array_push($keys, ...$found[1]);
            }
        }

        return $keys;
    }
}
