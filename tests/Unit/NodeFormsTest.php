<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Nodes\ModelFields;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class NodeFormsTest extends TestCase
{
    private const KINDS = ['text', 'long_text', 'number', 'choice', 'names', 'toggle', 'json', 'schema', 'fields', 'arguments', 'values', 'cases', 'conditions', 'list', 'duration', 'pattern', 'node', 'port', 'group', 'rows', 'classes', 'returns', 'given', 'shaped', 'value'];

    private const SOURCES = ['models', 'providers', 'tools', 'skills', 'guards', 'histories', 'knowledge', 'records', 'events', 'mailboxes', 'classes', 'flows'];

    /** @return array<string, array{0: string}> */
    public static function types(): array
    {
        $types = [];
        foreach (['trigger.manual', 'trigger.chat', 'trigger.schedule', 'trigger.webhook', 'trigger.record', 'trigger.event', 'trigger.flow', 'trigger.mail', 'agent', 'classify', 'judge', 'condition', 'guard', 'delay', 'approval', 'tool', 'subflow', 'transform', 'foreach', 'output', 'fail'] as $type) {
            $types[$type] = [$type];
        }

        return $types;
    }

    #[DataProvider('types')]
    public function test_every_field_is_shaped_as_the_contract_says(string $type): void
    {
        $keys = [];
        foreach ($this->app->make(Registry::class)->nodeType($type)->form() as $field) {
            $this->assertSame([], array_diff(array_keys($field), ['key', 'label', 'kind', 'help', 'options', 'also', 'template', 'default', 'of', 'units', 'types', 'none', 'required', 'fields', 'add', 'only', 'from']));
            if (array_key_exists('template', $field)) {
                $this->assertTrue($field['template'], "{$type}.{$field['key']}: template is true alone");
                $this->assertSame('long_text', $field['kind'], "{$type}.{$field['key']}: only a long text is a template");
            }
            if (array_key_exists('default', $field)) {
                $this->assertIsString($field['default'], "{$type}.{$field['key']}: default");
                $listed = $field['kind'] === 'choice' && is_array($field['options']) ? $field['options'] : [];
                $this->assertTrue(isset($field['template']) || isset($listed[$field['default']]), "{$type}.{$field['key']}: a default goes beside template, or on a choice whose own list holds it");
            }
            foreach (['only' => 'list', 'from' => 'loop'] as $key => $value) {
                if (array_key_exists($key, $field)) {
                    $this->assertSame(['value', $value], [$field['kind'], $field[$key]], "{$type}.{$field['key']}: {$key}");
                }
            }
            // The dashboard writes the help of what a called flow is given; a step's named values have no help.
            $worded = ! in_array($field['kind'] ?? null, ['given', 'shaped'], true);
            $this->assertSame($worded, array_key_exists('help', $field), "{$type}.{$field['key']}: help");
            foreach (['key', 'label', 'kind', ...($worded ? ['help'] : [])] as $name) {
                $this->assertIsString($field[$name] ?? null, "{$type}: {$name}");
                $this->assertNotSame('', $field[$name]);
            }
            $this->assertContains($field['kind'], self::KINDS);
            $this->assertStringEndsWith('.', $field['help'] ?? '.');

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
        $input = ['input' => ['fields', 'Input', null, null]];
        $gathers = ['when' => ['conditions', 'Conditions', null, null], 'coalesce_seconds' => ['number', 'One run for the events of', null, null]];
        $model = [
            'model' => ['choice', 'Model', 'models', null],
            'provider' => ['choice', 'Provider', 'providers', null],
            'max_tokens' => ['number', 'Max tokens', null, null],
            'timeout' => ['number', 'Timeout, seconds', null, null],
        ];
        $expected = [
            'trigger.manual' => $input,
            'trigger.chat' => $input,
            'trigger.schedule' => $input,
            'trigger.webhook' => $input,
            'trigger.record' => [
                'record' => ['choice', 'Record', 'records', null],
                'on' => ['names', 'Events', ['created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted'], null],
                ...$gathers,
            ],
            'trigger.event' => ['event' => ['choice', 'Event', 'events', null], ...$gathers],
            'trigger.flow' => [
                'flow' => ['choice', 'Flow', 'flows', null],
                'on' => ['names', 'When its run ends', ['done' => 'Done', 'failed' => 'Failed', 'refused' => 'Refused'], null],
                'fields' => ['returns', 'Fields of its output that may go', null, null],
                'when' => ['conditions', 'Conditions', null, null],
            ],
            'trigger.mail' => [
                'mailbox' => ['choice', 'Mailbox', 'mailboxes', null],
                'when' => ['conditions', 'Conditions', null, null],
            ],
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
                'classes' => ['classes', 'Classes', null, null],
                'route' => ['choice', 'Leaves by the labels of', 'classes', null],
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
                'feedback_for' => ['node', 'Feedback for the agent', null, null],
                ...$model,
                'knowledge' => ['names', 'Knowledge', 'knowledge', null],
            ],
            'condition' => ['cases' => ['cases', 'Cases', null, null]],
            'guard' => [
                'use' => ['choice', 'Guard', 'guards', null],
                'text' => ['long_text', 'Text', null, null],
            ],
            'delay' => ['for' => ['duration', 'Wait for', null, null]],
            'approval' => [
                'question' => ['text', 'Question', null, null],
                'show' => ['long_text', 'Show', null, null],
                'limit' => ['duration', 'Limit', null, null],
                'rounds' => ['number', 'Rounds', null, null],
                'feedback_for' => ['node', 'Feedback for', null, null],
            ],
            'tool' => [
                'tool' => ['choice', 'Tool', 'tools', null],
                'arguments' => ['arguments', 'Arguments', null, null],
            ],
            'subflow' => [
                'flow' => ['choice', 'Flow', 'flows', null],
                'input' => ['given', 'Input', null, null],
            ],
            'transform' => [
                'values' => ['shaped', 'Values', null, null],
            ],
            'foreach' => [
                'list' => ['value', 'The list', null, null],
                'at_most' => ['number', 'At most', null, null],
                'gives' => ['value', 'Each item gives', null, null],
                'item_fails' => ['choice', 'When an item fails', ['end' => 'End the run as failed', 'skip' => 'Skip the item and go on'], null],
            ],
            'output' => [
                'text' => ['long_text', 'Text', null, null],
                'data' => ['values', 'Data', null, null],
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

    // Fails without: the fields the dashboard draws as choices, a node, a duration, a class's rows and a value of the run, in the design's words.
    public function test_the_fields_that_are_chosen_or_filled_are_worded_as_the_design_words_them(): void
    {
        $registry = $this->app->make(Registry::class);
        // Only what no other pin reads: the tuple pin has kind, label and options, the mockup pin the approval's helps.
        $expected = [
            'agent.model' => ['help' => 'One of the models of Settings; the provider\'s default when left at "The provider\'s default".'],
            'agent.provider' => ['help' => 'A provider of config/ai.php. It follows the model where the catalog names the model\'s provider; the SDK\'s default when left at "The SDK\'s default".'],
            'classify.classes' => ['help' => 'What the message is sorted by. A class has 2 to 20 labels, and each label says what it means in one sentence. Required.'],
            'classify.route' => ['help' => 'The run leaves by a port for each label of this class. Every class is still answered, and a condition after this node can read any of them.'],
            'judge.feedback_for' => ['types' => ['agent'], 'none' => 'Nobody', 'help' => 'The agent that gets the reason of a failure as feedback on its next call.'],
            'approval.limit' => ['units' => ['hour', 'day']],
            'approval.feedback_for' => ['types' => ['agent'], 'none' => 'Nobody'],
            'delay.for' => ['units' => ['minute', 'hour', 'day'], 'required' => true, 'help' => 'How long the run waits, from 1 minute to 30 days. Required.'],
            'guard.use' => ['help' => 'The name of a registered guard. Required.'],
            'subflow.flow' => ['help' => 'One of the flows here. Its run is played inside this run, and this node goes on when that run has ended.'],
            'foreach.list' => ['only' => 'list', 'help' => 'Only a list can be chosen.'],
            'foreach.at_most' => ['help' => 'From 1 to 100; 20 when left empty. The steps of the loop do not count in the run\'s limit of steps.'],
            'foreach.gives' => ['from' => 'loop', 'help' => 'A value of the loop\'s steps. After the loop, results is the list of what each item gave. Left empty, the loop collects nothing.'],
            'foreach.item_fails' => ['default' => 'end', 'help' => 'For a step in the loop that has no error port of its own.'],
        ];

        foreach ($expected as $where => $field) {
            [$type, $key] = explode('.', $where);
            $given = array_intersect_key(collect($registry->nodeType($type)->form())->firstWhere('key', $key), $field);
            ksort($given);
            ksort($field);
            $this->assertSame($field, $given, $where);
        }
    }

    // Fails without: the kind classes on a classify node's classes, the one field of the package's types that was a JSON box.
    public function test_no_field_of_a_type_of_the_package_is_a_json_box(): void
    {
        $registry = $this->app->make(Registry::class);

        foreach ($registry->types() as $type) {
            foreach ($registry->nodeType($type)->form() as $field) {
                $this->assertNotSame('json', $field['kind'], "{$type}.{$field['key']}");
            }
        }
    }

    // Fails without: template on the six texts that are templates, and default on the five that are read when left empty.
    public function test_the_texts_that_take_values_say_so_with_the_template_read_when_they_are_left_empty(): void
    {
        $registry = $this->app->make(Registry::class);
        $expected = [
            'agent.prompt' => '{{ input.text }}',
            'classify.input' => '{{ input.text }}',
            'judge.subject' => '{{ last.text }}',
            'guard.text' => '{{ last.text }}',
            'approval.show' => null,
            'output.text' => '{{ last.text }}',
            'fail.message' => null,
        ];

        $actual = [];
        foreach (array_keys(self::types()) as $type) {
            foreach ($registry->nodeType($type)->form() as $field) {
                if (array_key_exists('template', $field)) {
                    $actual["{$type}.{$field['key']}"] = $field['default'] ?? null;
                }
            }
        }
        $this->assertSame($expected, $actual);
    }

    // Fails without: the helps of the fields the dashboard draws as rows and ticks, in the design's words.
    public function test_the_fields_drawn_as_rows_and_ticks_have_the_designs_helps(): void
    {
        $registry = $this->app->make(Registry::class);
        $when = 'At most ten, all of which must hold. With none, every event counts.';
        $expected = [
            'tool.arguments' => 'The arguments the tool takes, as the tool names them. Each is written as a text and reaches the tool as the type the tool declares.',
            'output.data' => 'Extra named values of the answer. The names text, fixed, ended_at and route are the output\'s own and may not be used.',
            'condition.cases' => 'Tried in order. The first that holds names the port the run leaves by. Required.',
            'trigger.record.when' => $when,
            'trigger.event.when' => $when,
            'trigger.mail.mailbox' => 'One of the mailboxes your application registered in its code.',
            'trigger.mail.when' => 'At most ten, all of which must hold. With none, every mail counts.',
            'trigger.flow.when' => 'At most ten, all of which must hold. With none, every ending counts.',
            'trigger.flow.fields' => 'A run is given the ended run\'s flow, run, status and failure, and the ticked fields under fields. Nothing else of its output goes into a run. At most 20.',
        ];

        foreach ($expected as $where => $help) {
            [$type, $key] = [substr($where, 0, strrpos($where, '.')), substr($where, strrpos($where, '.') + 1)];
            $field = collect($registry->nodeType($type)->form())->firstWhere('key', $key);
            $this->assertSame($help, $field['help'], $where);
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
                    str_ends_with($field['help'] ?? '', ' Required.'),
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
            ['limit', 'Limit', 'How long it waits for an answer, from 1 hour to 30 days. 3 days when left empty.'],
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

    // Fails without: the help of the four triggers' one field, in the design's words.
    public function test_the_four_triggers_that_pass_their_input_on_have_the_one_field_input(): void
    {
        $registry = $this->app->make(Registry::class);
        $input = ['key' => 'input', 'label' => 'Input', 'kind' => 'fields', 'help' => 'What a run of this flow is given, as named fields. Every start is checked by them: a field of another type, or a required one left out, stops the run before it begins. With no field named, nothing is checked.'];

        foreach (InputFields::TRIGGERS as $type) {
            $this->assertSame([$input], $registry->nodeType($type)->form(), $type);
        }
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
