<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Nodes\AgentNode;
use NeuroMomentum\Plexus\Nodes\ApprovalNode;
use NeuroMomentum\Plexus\Nodes\ClassifyNode;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\JudgeNode;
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
            $this->assertSame([], array_diff(array_keys($field), ['key', 'label', 'kind', 'help', 'options', 'also', 'template', 'default', 'of', 'units', 'types', 'none', 'required', 'fields', 'add', 'only', 'from', 'section', 'when_empty']));
            if (array_key_exists('when_empty', $field)) {
                $said = is_string($field['when_empty']) || is_int($field['when_empty']);
                $this->assertTrue($said, "{$type}.{$field['key']}: when_empty");
            }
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
                'stops' => ['names', 'Leave by a port of its own when', $stops, null],
                'input' => ['long_text', 'Input', null, null],
                'instructions' => ['long_text', 'Instructions', null, null],
                'history' => ['choice', 'History', 'histories', $none],
                ...$model,
                'knowledge' => ['names', 'Knowledge', 'knowledge', null],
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
            'agent.model' => ['help' => 'The model that answers. Left at "The provider\'s default", the provider\'s own default model answers.'],
            'agent.provider' => ['help' => 'Where the model is called. It follows the model you chose. Change it only when more than one provider offers that model.'],
            'classify.classes' => ['help' => 'What the message is sorted by. A class has 2 to 20 labels, and each label says in one sentence what it means: the model reads those sentences to choose. Required.'],
            'classify.route' => ['help' => 'The class whose labels are this step\'s ports: the run leaves by the port of the label the model chose. The other classes are answered too, and a condition after this step can read any of them.'],
            'judge.feedback_for' => ['types' => ['agent'], 'none' => 'Nobody', 'help' => 'The agent that is told why its reply failed. It reads the judge\'s reason on its next call and can mend the reply.'],
            'approval.limit' => ['units' => ['hour', 'day']],
            'approval.feedback_for' => ['types' => ['agent'], 'none' => 'Nobody'],
            'delay.for' => ['units' => ['minute', 'hour', 'day'], 'required' => true, 'help' => 'How long the run waits before it goes on, from 1 minute to 30 days. Required.'],
            'guard.use' => ['help' => 'The guard this step calls. The list holds the guards Plexus brings and those your application registered. Required.'],
            'subflow.flow' => ['help' => 'The flow this step runs. Its run is played inside this run, and this step goes on when that run has ended. Required.'],
            'foreach.list' => ['only' => 'list', 'help' => 'The list whose items are played one after another. Only a value that is a list can be chosen. Required.'],
            'foreach.at_most' => ['help' => 'How many items the loop may play, from 1 to 100. A longer list fails this step. Left empty it is 20. The steps of the loop do not count in the run\'s limit of steps.'],
            'foreach.gives' => ['from' => 'loop', 'help' => 'What the loop keeps of each item: a value of one of its steps. After the loop, results is the list of them, which a later step can read. Left empty, the loop keeps nothing.'],
            'foreach.item_fails' => ['default' => 'end', 'help' => 'What happens when a step of the loop fails and has no error port of its own: the run ends as failed, or the item is skipped and the loop goes on.'],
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
            'output.data' => 'Named values the run answers beside its text, for the application that started it. The names text, fixed, ended_at and route are the output\'s own and may not be used.',
            'condition.cases' => 'Each case compares a value of the run with what you write and names a port. They are tried from the top, and the first that holds decides. When none holds, the run leaves by the port else. Required.',
            'trigger.record.when' => $when,
            'trigger.event.when' => $when,
            'trigger.mail.mailbox' => 'The mailbox whose mail starts the flow. The list holds the mailboxes your application registered in its code. Required.',
            'trigger.mail.when' => 'At most ten, all of which must hold. With none, every mail counts.',
            'trigger.flow.flow' => 'The flow whose ended run starts this one. A run of it that an evaluation plays starts nothing, and neither does a run of a draft tried from the editor. Required.',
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
        $required = ['agent' => ['instructions'], 'judge' => ['rubric'], 'classify' => ['classes'], 'condition' => ['cases'], 'guard' => ['use'], 'delay' => ['for'], 'approval' => ['question', 'show'], 'tool' => ['tool'], 'foreach' => ['list'], 'subflow' => ['flow'], 'trigger.flow' => ['flow'], 'trigger.event' => ['event'], 'trigger.record' => ['record'], 'trigger.mail' => ['mailbox']];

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
        $help = 'Documents the model reads whole on every call, after its instructions. Tick a base when the answer must rest on your own texts. Each ticked base makes every call longer and dearer. A base of the library is copied into this version when you save.';

        foreach (['agent', 'classify', 'judge'] as $type) {
            $field = collect($registry->nodeType($type)->form())->firstWhere('key', 'knowledge');

            $this->assertSame($help, $field['help'], $type);
            $this->assertSame(['key', 'label', 'kind', 'help', 'options', 'section'], array_keys($field), $type);
            $this->assertSame(['Knowledge', 'names', 'knowledge'], [$field['label'], $field['kind'], $field['options']], $type);
        }
    }

    // Fails without: the words of the approval's form, which the approved mockup draws.
    public function test_the_approval_form_says_what_the_mockup_says()
    {
        $form = $this->app->make(Registry::class)->nodeType('approval')->form();

        $this->assertSame([
            ['question', 'Question', 'What the person is asked, as "Publish this?". It stands in the mail and on the run\'s page. Required.'],
            ['show', 'Show', 'What the person reads before answering, usually the text of an earlier step. Choose it with Insert a value. Required.'],
            ['limit', 'Limit', 'How long the run waits for an answer, from 1 hour to 30 days. After that it leaves by the port none. Left empty it is 3 days.'],
            ['rounds', 'Rounds', 'How many times a no may send the run back to be written again, from 1 to 10, before it leaves by exhausted. Left empty it is 3.'],
            ['feedback_for', 'Feedback for', 'The agent that is told why the answer was no. On its next call it reads the text that was turned down and the note the person wrote.'],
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

    // Fails without: a type whose groups are named once, hold fields that stand together and come after those in none.
    #[DataProvider('types')]
    public function test_the_groups_of_a_type_are_named_once_and_their_fields_stand_together(string $type): void
    {
        $node = $this->app->make(Registry::class)->nodeType($type);
        $names = array_column($node->sections(), 'name');
        $this->assertSame($names, array_values(array_unique($names)), "{$type} names a group twice");

        $met = [];
        foreach ($node->form() as $field) {
            $section = $field['section'] ?? null;
            $this->assertTrue(
                $section === null ? $met === [] : in_array($section, $names, true),
                "{$type}.{$field['key']}: a field in no group stands first, and a group is one the type names",
            );
            if ($section !== null && end($met) !== $section) {
                $said = "{$type}.{$field['key']}: the fields of {$section} stand together";
                $this->assertNotContains($section, $met, $said);
                $met[] = $section;
            }
        }
        $this->assertSame($names, $met, "{$type}: the groups in the order of their fields, none empty");

        foreach ($node->sections() as $section) {
            $this->assertSame([], array_diff(array_keys($section), ['name', 'title', 'says', 'when_empty']));
            $this->assertMatchesRegularExpression('/\A[a-z][a-z0-9_]*\z/', $section['name']);
            $this->assertStringEndsWith('.', $section['says']);
        }
    }

    // Fails without: the groups of the agent, the judge and the classifier as the design names them.
    public function test_the_three_model_steps_name_the_designs_groups(): void
    {
        $registry = $this->app->make(Registry::class);
        $titles = fn (string $type) => array_column($registry->nodeType($type)->sections(), 'title', 'name');

        $this->assertSame([
            'asked' => 'What it is asked',
            'model' => 'Model',
            'sources' => 'Knowledge, tools and skills',
            'turns' => 'Conversation and turns',
            'answer' => 'What it answers',
        ], $titles('agent'));
        $this->assertSame([
            'checks' => 'What it checks',
            'reply' => 'When the reply fails',
            'model' => 'Model',
            'knowledge' => 'Knowledge',
        ], $titles('judge'));
        $this->assertSame([
            'sorts' => 'What it sorts',
            'instructions' => 'Instructions and conversation',
            'model' => 'Model',
            'knowledge' => 'Knowledge',
        ], $titles('classify'));
        $this->assertSame('Asks a model one question and gives its answer to the next step. The model can read the knowledge and call the tools you tick here.', $registry->nodeType('agent')->says());
    }

    // Fails without: the two shared fields given to a host that names no group, with no section on them.
    public function test_the_shared_fields_are_given_without_a_group_as_well(): void
    {
        foreach ([ModelFields::knowledgeField(...), ModelFields::stopsField(...)] as $field) {
            $this->assertArrayNotHasKey('section', $field());
            $this->assertSame([...$field(), 'section' => 'mark'], $field('mark'));
        }
    }

    /** What the type's field of this key says holds while it is left empty. */
    private function whenEmpty(string $type, string $key): string|int|null
    {
        $form = $this->app->make(Registry::class)->nodeType($type)->form();

        return collect($form)->firstWhere('key', $key)['when_empty'] ?? null;
    }

    // Fails without: when_empty on the four fields, each the constant the step's run() reads.
    public function test_what_holds_when_a_field_is_left_empty_is_the_constant_the_step_reads(): void
    {
        $of = $this->whenEmpty(...);

        $this->assertSame(AgentNode::USUAL_HISTORY, $of('agent', 'history'));
        $this->assertSame(AgentNode::USUAL_STEPS, $of('agent', 'max_steps'));
        $this->assertSame(ClassifyNode::USUAL_HISTORY, $of('classify', 'history'));
        $this->assertSame(JudgeNode::USUAL_RETRIES, $of('judge', 'retries'));
        $this->assertNull($of('agent', 'instructions'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function sentences(): array
    {
        $said = [
            'tool' => 'Calls one tool of your application with the arguments you fill here, and gives what the tool returned to the next step. No model is asked.',
            'condition' => 'Chooses where the run goes next, with no model. The cases are tried from the top, and the run leaves by the port of the first that holds, or by else when none holds.',
            'guard' => 'Passes a text through a guard and gives the guarded text to the next step.',
            'approval' => 'Stops the run and asks a person yes or no. The run leaves by yes or by no, by none when nobody answered in time, and by exhausted when no was said too many times.',
            'delay' => 'Stops the run for the time you set, then goes on.',
            'subflow' => 'Runs another flow inside this run and goes on when that run has ended: by out when it is done, by failed when it failed, by refused when it could not start.',
            'transform' => 'Makes named values out of values the run already has, with no model. A later step reads them by name.',
            'foreach' => 'Plays the steps on its port each once for every item of a list, then goes on by done.',
            'output' => 'Ends the run as done and says what it answers: a text, and named values beside it.',
            'fail' => 'Ends the run as failed, with the text you write.',
            'trigger.manual' => 'Starts the flow when a person presses Run now, or when your application\'s code runs it.',
            'trigger.chat' => 'Starts the flow for each message of a conversation your application sends.',
            'trigger.webhook' => 'Starts the flow when something outside posts to the flow\'s address. The address and its tokens stand on the flow\'s page Versions, under How this flow is started.',
            'trigger.schedule' => 'Starts the flow at set times. The times stand on the page Schedules.',
            'trigger.event' => 'Starts the flow when your application raises the event you choose here.',
            'trigger.record' => 'Starts the flow when a record of your application is created, updated or deleted, as you tick here.',
            'trigger.flow' => 'Starts the flow when a run of another flow ends.',
            'trigger.mail' => 'Starts the flow for each mail your application receives for the mailbox you choose here.',
        ];

        return array_combine(array_keys($said), array_map(null, array_keys($said), $said));
    }

    // Fails without: says() on the steps and triggers the design gives a sentence.
    #[DataProvider('sentences')]
    public function test_each_step_and_trigger_says_what_it_does(string $type, string $sentence): void
    {
        $this->assertSame($sentence, $this->app->make(Registry::class)->nodeType($type)->says());
    }

    // Fails without: when_empty on the approval's two fields and the loop's bound.
    public function test_the_approval_and_the_loop_say_what_holds_when_left_empty(): void
    {
        $of = $this->whenEmpty(...);

        $usual = [ApprovalNode::LIMIT, ApprovalNode::ROUNDS, ForEachNode::USUAL];
        $this->assertSame($usual, [$of('approval', 'limit'), $of('approval', 'rounds'), $of('foreach', 'at_most')]);
        $this->assertSame(['3 days', 3, 20], $usual);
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
