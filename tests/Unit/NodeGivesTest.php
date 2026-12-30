<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Nodes\ChatTrigger;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class NodeGivesTest extends TestCase
{
    private const LIST = [
        ['name' => 'order', 'type' => 'integer', 'required' => true],
        ['name' => 'tags', 'type' => 'string', 'list' => true],
        ['name' => 'notice', 'type' => 'group', 'fields' => [['name' => 'title', 'type' => 'string']]],
    ];

    private const GIVEN = [
        ['path' => 'order', 'type' => 'integer'],
        ['path' => 'tags', 'type' => 'string', 'list' => true],
        ['path' => 'notice', 'type' => 'group'],
        ['path' => 'notice.title', 'type' => 'string'],
    ];

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function gives(string $type, array $config): ?array
    {
        return $this->registry()->nodeType($type)->gives($config);
    }

    /** @return array<string, array{0: string}> */
    public static function inputTriggers(): array
    {
        return array_combine(InputFields::TRIGGERS, array_map(fn (string $type) => [$type], InputFields::TRIGGERS));
    }

    // Fails without: Node::gives(), whose default says nothing.
    public function test_a_type_that_says_nothing_gives_null()
    {
        $type = new class extends Node
        {
            public function type(): string
            {
                return 'quiet';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        };

        $this->assertNull($type->gives([]));
    }

    // Fails without: each of four triggers giving its own list's fields, a group before its own, a chat's text first.
    #[DataProvider('inputTriggers')]
    public function test_a_trigger_that_passes_its_input_on_gives_the_fields_of_its_own_list(string $type)
    {
        $text = $type === 'trigger.chat' ? [['path' => 'text', 'type' => 'string']] : [];

        $this->assertSame([...$text, ...self::GIVEN], $this->gives($type, ['input' => self::LIST]));
        $this->assertNull($this->gives($type, []));
        $this->assertNull($this->gives($type, ['input' => 'x']));
    }

    // Fails without: rows() naming a group's fields under the whole path of the group, at any depth.
    public function test_a_group_within_a_group_gives_each_field_under_its_whole_path()
    {
        $fields = [['name' => 'a', 'type' => 'group', 'fields' => [['name' => 'b', 'type' => 'group', 'fields' => [['name' => 'c', 'type' => 'string']]]]]];

        $this->assertSame([
            ['path' => 'a', 'type' => 'group'],
            ['path' => 'a.b', 'type' => 'group'],
            ['path' => 'a.b.c', 'type' => 'string'],
        ], InputFields::rows($fields));
    }

    // Fails without: a list of groups given as one row, which says the rows of one item and none of them beside it.
    #[DataProvider('inputTriggers')]
    public function test_a_list_of_groups_is_one_row(string $type)
    {
        $text = $type === 'trigger.chat' ? [['path' => 'text', 'type' => 'string']] : [];
        $input = [['name' => 'items', 'type' => 'group', 'list' => true, 'fields' => [['name' => 'title', 'type' => 'string']]]];

        $items = ['path' => 'items', 'type' => 'group', 'list' => true, 'fields' => [['path' => 'title', 'type' => 'string']]];

        $this->assertSame([...$text, $items], $this->gives($type, ['input' => $input]));
    }

    // Fails without: a record trigger giving what a firing holds, the record's registered fields among it.
    public function test_a_record_trigger_gives_the_firing_and_the_registered_fields()
    {
        $this->registry()->record('order', 'App\\Order', ['id' => 'integer', 'tags' => 'string[]', 'total']);

        $this->assertSame([
            ['path' => 'record', 'type' => 'string'],
            ['path' => 'event', 'type' => 'string'],
            ['path' => 'key', 'type' => 'string'],
            ['path' => 'fields', 'type' => 'group'],
            ['path' => 'fields.id', 'type' => 'integer'],
            ['path' => 'fields.tags', 'type' => 'string', 'list' => true],
            ['path' => 'fields.total', 'type' => 'any'],
            ['path' => 'changed', 'type' => 'string', 'list' => true],
        ], $this->gives('trigger.record', ['record' => 'order', 'on' => ['created']]));
        $this->assertNull($this->gives('trigger.record', ['record' => 'invoice']));
        $this->assertNull($this->gives('trigger.record', ['record' => ['order']]));
        $this->assertNull($this->gives('trigger.record', []));
    }

    // Fails without: an event trigger giving the event, its fields as any, and each name its holds types.
    public function test_an_event_trigger_gives_the_event_and_what_it_holds()
    {
        $this->registry()->event('paid', 'App\\Paid', fn () => [], holds: ['total' => 'number']);
        $this->registry()->event('bare', 'App\\Paid', fn () => []);

        $this->assertSame([
            ['path' => 'event', 'type' => 'string'],
            ['path' => 'fields', 'type' => 'any'],
            ['path' => 'fields.total', 'type' => 'number'],
        ], $this->gives('trigger.event', ['event' => 'paid']));
        $this->assertSame([
            ['path' => 'event', 'type' => 'string'],
            ['path' => 'fields', 'type' => 'any'],
        ], $this->gives('trigger.event', ['event' => 'bare']));
        $this->assertNull($this->gives('trigger.event', ['event' => 'refunded']));
        $this->assertNull($this->gives('trigger.event', ['event' => 1]));
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: list<array{path: string, type: string, list?: true}>}> */
    public static function builtInTypes(): array
    {
        $text = ['path' => 'text', 'type' => 'string'];
        $finish = ['path' => 'finish', 'type' => 'string'];
        $agent = static fn (array $structured) => [
            $text,
            $finish,
            ['path' => 'structured', 'type' => 'group'],
            ...$structured,
            ['path' => 'tool_calls', 'type' => 'any'],
            ['path' => 'turns', 'type' => 'integer'],
        ];
        $labels = ['labels' => ['a' => 'A.', 'b' => 'B.']];

        return [
            // Fails without: gives() walking a group's properties in a run's order at each level, an object of no properties any.
            'agent with a structured answer' => ['agent', ['output' => [
                'type' => 'object',
                'properties' => [
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'meta' => ['type' => 'object', 'properties' => [
                        'source' => ['type' => 'string'],
                        'lang' => ['type' => 'string'],
                        'where' => ['type' => 'object', 'properties' => ['page' => ['type' => 'integer']]],
                    ], 'required' => ['lang']],
                    'extra' => ['type' => 'object'],
                    'empty' => ['type' => 'object', 'properties' => []],
                    'tone' => ['type' => 'string'],
                ],
                'required' => ['tone'],
            ]], $agent([
                ['path' => 'structured.tone', 'type' => 'string'],
                ['path' => 'structured.tags', 'type' => 'string', 'list' => true],
                ['path' => 'structured.meta', 'type' => 'group'],
                ['path' => 'structured.meta.lang', 'type' => 'string'],
                ['path' => 'structured.meta.source', 'type' => 'string'],
                ['path' => 'structured.meta.where', 'type' => 'group'],
                ['path' => 'structured.meta.where.page', 'type' => 'integer'],
                ['path' => 'structured.extra', 'type' => 'any'],
                ['path' => 'structured.empty', 'type' => 'group'],
            ])],
            // Fails without: a list of groups given as one row, a group with list true that says the rows of one item.
            'agent with a list of groups' => ['agent', ['output' => [
                'type' => 'object',
                'properties' => [
                    'links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'url' => ['type' => 'string'],
                        'by' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                    ]]],
                    'refs' => ['type' => 'array', 'items' => ['type' => 'object']],
                ],
            ]], $agent([
                ['path' => 'structured.links', 'type' => 'group', 'list' => true, 'fields' => [
                    ['path' => 'url', 'type' => 'string'],
                    ['path' => 'by', 'type' => 'group'],
                    ['path' => 'by.name', 'type' => 'string'],
                ]],
                ['path' => 'structured.refs', 'type' => 'any'],
            ])],
            'agent' => ['agent', [], $agent([])],
            'agent with an output of no properties' => ['agent', ['output' => ['type' => 'object']], $agent([])],
            'agent with an output that is no object' => ['agent', ['output' => 'x'], $agent([])],
            'agent with a required that is no list of names' => ['agent', ['output' => [
                'type' => 'object',
                'properties' => ['tags' => ['type' => 'boolean'], 'tone' => ['type' => 'string']],
                'required' => 'tone',
            ]], $agent([['path' => 'structured.tags', 'type' => 'boolean'], ['path' => 'structured.tone', 'type' => 'string']])],
            'classify with two classes' => ['classify', ['classes' => ['topic' => $labels, 'mood' => $labels], 'route' => 'topic'], [
                ['path' => 'mood', 'type' => 'string'],
                ['path' => 'topic', 'type' => 'string'],
                ['path' => 'reason', 'type' => 'string'],
                $text,
                $finish,
            ]],
            'classify with a class named text' => ['classify', ['classes' => ['text' => $labels]], [['path' => 'text', 'type' => 'string'], ['path' => 'reason', 'type' => 'string'], $finish]],
            'classify' => ['classify', [], [['path' => 'reason', 'type' => 'string'], $text, $finish]],
            'classify with classes that are no object' => ['classify', ['classes' => 'x'], [['path' => 'reason', 'type' => 'string'], $text, $finish]],
            'judge' => ['judge', [], [['path' => 'verdict', 'type' => 'string'], ['path' => 'reason', 'type' => 'string'], ['path' => 'attempt', 'type' => 'integer']]],
            'guard' => ['guard', [], [$text, ['path' => 'changed', 'type' => 'boolean']]],
            'tool' => ['tool', [], [['path' => 'result', 'type' => 'string']]],
            // Fails without: SubflowNode::gives() naming what each of its three ports puts out.
            'subflow' => ['subflow', [], [['path' => 'run', 'type' => 'integer'], ['path' => 'output', 'type' => 'any'], ['path' => 'failure', 'type' => 'string'], ['path' => 'error', 'type' => 'string']]],
            // Fails without: a Transform with no values giving nothing.
            'transform' => ['transform', [], []],
            // Fails without: ForEachNode::gives() naming what its two ports put out, results only where a value is chosen.
            'foreach' => ['foreach', [], [
                ['path' => 'item', 'type' => 'any'],
                ['path' => 'number', 'type' => 'integer'],
                ['path' => 'skipped', 'type' => 'integer'],
            ]],
            'foreach with a value chosen' => ['foreach', ['gives' => 'nodes.a.text'], [
                ['path' => 'item', 'type' => 'any'],
                ['path' => 'number', 'type' => 'integer'],
                ['path' => 'results', 'type' => 'any', 'list' => true],
                ['path' => 'skipped', 'type' => 'integer'],
            ]],
            'foreach with a value that is no text' => ['foreach', ['gives' => ['nodes.a.text']], [
                ['path' => 'item', 'type' => 'any'],
                ['path' => 'number', 'type' => 'integer'],
                ['path' => 'skipped', 'type' => 'integer'],
            ]],
            'output with data' => ['output', ['data' => ['title' => '{{ last.text }}', 'link' => 'x']], [
                $text,
                ['path' => 'fixed', 'type' => 'boolean'],
                ['path' => 'title', 'type' => 'string'],
                ['path' => 'link', 'type' => 'string'],
            ]],
            'output' => ['output', [], [$text, ['path' => 'fixed', 'type' => 'boolean']]],
            'output with data that is no map' => ['output', ['data' => 'x'], [$text, ['path' => 'fixed', 'type' => 'boolean']]],
            'output whose data names text' => ['output', ['data' => ['text' => 'x', 'link' => 'y']], [
                $text,
                ['path' => 'fixed', 'type' => 'boolean'],
                ['path' => 'link', 'type' => 'string'],
            ]],
            'approval' => ['approval', [], [
                ['path' => 'answer', 'type' => 'string'],
                ['path' => 'note', 'type' => 'string'],
                ['path' => 'by', 'type' => 'string'],
                ['path' => 'at', 'type' => 'string'],
                ['path' => 'round', 'type' => 'integer'],
            ]],
            'delay' => ['delay', [], [['path' => 'until', 'type' => 'string'], ['path' => 'waited_seconds', 'type' => 'integer']]],
            'condition' => ['condition', [], []],
        ];
    }

    // Fails without: each built-in type's gives(), naming every key its run() and resume() put out under the config.
    #[DataProvider('builtInTypes')]
    public function test_a_built_in_type_gives_what_it_puts_out(string $type, array $config, array $expected)
    {
        $this->assertSame($expected, $this->gives($type, $config));
    }

    // Fails without: ChatTrigger itself saying that it is a chat, which a host's type made from it keeps under its own name.
    public function test_a_type_made_from_the_chat_trigger_still_gives_the_text(): void
    {
        $own = new class extends ChatTrigger
        {
            public function type(): string
            {
                return 'app.chat';
            }
        };

        $this->assertSame(['text', 'order'], array_column($own->gives(['input' => [['name' => 'order', 'type' => 'string']]]) ?? [], 'path'));
    }
}
