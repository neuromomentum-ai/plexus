<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Models\Version;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InputFieldsTest extends TestCase
{
    private const SOUND = [['name' => 'order', 'type' => 'integer', 'required' => true]];

    private function graph(string $type, array $config): array
    {
        return [
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => $type, 'config' => $config], ['id' => 'end', 'type' => 'output', 'config' => []]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ];
    }

    /** @return array<string, array{0: mixed, 1: bool, 2: list<string>, 3: ?array}> the rows of tests/fixtures/input-fields/lists.json, by their case */
    public static function fixtures(): array
    {
        $rows = [];
        foreach (json_decode(file_get_contents(__DIR__.'/../fixtures/input-fields/lists.json'), true, flags: JSON_THROW_ON_ERROR) as $row) {
            $rows[$row['case']] = [$row['input'], $row['chat'], $row['problems'], $row['read']];
        }

        return $rows;
    }

    // Fails without: InputFields::problems() and read() reading a trigger's input as the design's table words it.
    #[DataProvider('fixtures')]
    public function test_a_list_has_the_problems_and_reads_as_the_fixture_says(mixed $input, bool $chat, array $problems, ?array $read): void
    {
        $this->assertSame($problems, InputFields::problems($input, $chat));
        $this->assertSame($read, InputFields::read($input, $chat));
    }

    /** @return array<string, array{0: string}> */
    public static function triggers(): array
    {
        return array_combine(InputFields::TRIGGERS, array_map(fn (string $type) => [$type], InputFields::TRIGGERS));
    }

    // Fails without: of() reading the input of the graph's trigger and nothing else.
    #[DataProvider('triggers')]
    public function test_a_graph_whose_trigger_names_no_readable_list_has_none(string $type): void
    {
        $this->assertNull(InputFields::of($this->graph($type, [])));
        $this->assertNull(InputFields::of($this->graph($type, ['input' => 'x'])));
        $this->assertNull(InputFields::of($this->graph($type, ['input' => []])));
    }

    // Fails without: of() finding the trigger among the nodes, and a chat trigger's list beginning with its text.
    public function test_a_graph_gives_its_triggers_list_and_a_record_trigger_gives_none(): void
    {
        $text = ['name' => 'text', 'type' => 'string', 'required' => true];

        $this->assertSame(self::SOUND, InputFields::of($this->graph('trigger.manual', ['input' => self::SOUND])));
        $this->assertSame([$text, ...self::SOUND], InputFields::of($this->graph('trigger.chat', ['input' => self::SOUND])));
        $this->assertNull(InputFields::of($this->graph('trigger.record', ['record' => 'orders', 'on' => ['created'], 'input' => self::SOUND])));
        $this->assertNull(InputFields::of(['nodes' => [['id' => 'start', 'type' => 'trigger.manual']]]));

        $items = [['name' => 'items', 'type' => 'group', 'list' => true, 'fields' => self::SOUND]];
        $this->assertSame($items, InputFields::of($this->graph('trigger.webhook', ['input' => $items])));
        $this->assertSame(InputFields::read($items, true), InputFields::of($this->graph('trigger.chat', ['input' => $items])));
    }

    /** @return array<string, array{0: list<string>, 1: list<array{name: string, type: string, list: bool}>}> */
    public static function ticked(): array
    {
        $any = fn (string $path) => ['name' => $path, 'type' => 'any', 'list' => false];
        $id = ['name' => 'order.id', 'type' => 'integer', 'list' => false];
        $tags = ['name' => 'order.tags', 'type' => 'string', 'list' => true];

        return [
            'the type and the list the returns give, in the order they were ticked' => [['order.tags', 'text'], [$tags, ['name' => 'text', 'type' => 'string', 'list' => false]]],
            'a path of digits' => [['2024'], [['name' => '2024', 'type' => 'number', 'list' => false]]],
            'a group as the fields under it, one with nothing under it and a list of groups as any' => [['order'], [$id, $tags, ['name' => 'order.buyer.name', 'type' => 'string', 'list' => false], $any('order.extra'), $any('order.lines')]],
            'a field once, ticked before its group and after it' => [['order.id', 'order', 'order.tags'], [$id, $tags, ['name' => 'order.buyer.name', 'type' => 'string', 'list' => false], $any('order.extra'), $any('order.lines')]],
            'a group that holds a field with a name no path can hold' => [['odd'], [['name' => 'odd.a', 'type' => 'string', 'list' => false], $any('odd.inner')]],
            'endings that differ, whole though a field under it is ticked too' => [['mixed.id', 'mixed'], [$any('mixed')]],
            'a text beside a key written with a dot, which gives way to it' => [['note', 'note.by'], [['name' => 'note.by', 'type' => 'string', 'list' => false]]],
            'a path not returned under a text' => [['note', 'note.gone'], [['name' => 'note', 'type' => 'string', 'list' => false]]],
            'a path not returned under a number, ticked first' => [['2024.id', '2024'], [['name' => '2024', 'type' => 'number', 'list' => false]]],
            'a path not returned under a list' => [['order.tags', 'order.tags.id'], [$tags]],
            'a path not returned under a group' => [['order.buyer', 'order.buyer.gone'], [['name' => 'order.buyer.name', 'type' => 'string', 'list' => false]]],
            'a path not returned above a key written with a dot' => [['lost', 'lost.id'], [['name' => 'lost.id', 'type' => 'integer', 'list' => false]]],
            'a path that is not returned' => [['gone.deep'], [$any('gone.deep')]],
        ];
    }

    // Fails without: InputFields::ticked() giving each ticked path its type, and a group as the fields under it, and a path no row has giving way to one that has.
    #[DataProvider('ticked')]
    public function test_a_flow_triggers_fields_are_what_a_form_of_its_input_asks_for(array $paths, array $named): void
    {
        $row = fn (string $path, string $type, bool $list = false, ?string $refused = null) => ['path' => $path, 'type' => $type, 'list' => $list, 'ends' => null, 'refused' => $refused];
        $rows = [
            $row('text', 'string'), $row('2024', 'number'),
            $row('order', 'group'), $row('order.id', 'integer'), $row('order.tags', 'string', true), $row('order.buyer', 'group'), $row('order.buyer.name', 'string'),
            $row('order.extra', 'group'), $row('order.lines', 'group', true),
            $row('odd', 'group'), $row('odd.a', 'string'), $row('odd.inner', 'group'), $row('odd.inner.b', 'string'), $row('odd.inner.two words', 'string', refused: 'name'),
            $row('mixed', 'any'), $row('mixed.id', 'integer'),
            $row('note', 'string'), $row('note.by', 'string', refused: 'name'),
            $row('lost.id', 'integer'),
        ];

        $this->assertSame($named, InputFields::ticked($paths, $rows));
    }

    // Fails without: rows() saying the fields of a declared list of groups, a list inside an item with its own.
    public function test_a_declared_list_of_groups_says_the_fields_of_one_item(): void
    {
        $lines = ['name' => 'lines', 'type' => 'group', 'list' => true, 'fields' => [['name' => 'sum', 'type' => 'number']]];
        $who = ['name' => 'who', 'type' => 'group', 'fields' => [['name' => 'name', 'type' => 'string']]];
        $fields = [['name' => 'orders', 'type' => 'group', 'list' => true, 'fields' => [$who, $lines]]];

        $this->assertSame([['path' => 'orders', 'type' => 'group', 'list' => true, 'fields' => [
            ['path' => 'who', 'type' => 'group'],
            ['path' => 'who.name', 'type' => 'string'],
            ['path' => 'lines', 'type' => 'group', 'list' => true, 'fields' => [['path' => 'sum', 'type' => 'number']]],
        ]]], InputFields::rows($fields));
    }

    /** @return list<array<string, mixed>> as many sound fields as asked, named f1 and on */
    private function many(int $count): array
    {
        return array_map(fn (int $i) => ['name' => "f{$i}", 'type' => 'string'], range(1, $count));
    }

    // Fails without: the 50 that a list, a group and a field's values may hold at most.
    public function test_a_list_a_group_and_the_values_hold_fifty_at_most(): void
    {
        $values = array_map(fn (int $i) => "v{$i}", range(1, 51));

        $this->assertSame([], InputFields::problems($this->many(50), false));
        $this->assertSame(['input names more than 50 fields'], InputFields::problems($this->many(51), false));
        $this->assertSame([], InputFields::problems([['name' => 'customer', 'type' => 'group', 'fields' => $this->many(50)]], false));
        $this->assertSame(['input.customer names more than 50 fields'], InputFields::problems([['name' => 'customer', 'type' => 'group', 'fields' => $this->many(51)]], false));
        $this->assertSame(['input.items names more than 50 fields'], InputFields::problems([['name' => 'items', 'type' => 'group', 'list' => true, 'fields' => $this->many(51)]], false));
        $this->assertSame([], InputFields::problems([['name' => 'tone', 'type' => 'string', 'one_of' => array_slice($values, 0, 50)]], false));
        $this->assertSame(['input.tone may be one of 50 values at most'], InputFields::problems([['name' => 'tone', 'type' => 'string', 'one_of' => $values]], false));
        $this->assertNull(InputFields::read($this->many(51), false));
    }

    // Fails without: Graph::inputProblems() saying each trigger's sentences by its id, read from a raw body as unread() reads one.
    public function test_the_graph_says_its_triggers_problems_by_id_and_a_run_does_not_ask_them(): void
    {
        $graph = $this->graph('trigger.manual', ['input' => [['name' => 'a', 'type' => 'x']]]);

        $this->assertSame(['start' => ['input.a has no type']], Graph::inputProblems($graph));
        $this->assertSame([], Graph::inputProblems($this->graph('trigger.manual', ['input' => self::SOUND])));
        $this->assertSame([], Graph::inputProblems($this->graph('trigger.record', ['input' => 'x'])));
        $this->assertSame([], Graph::inputProblems('not a graph'));
        $this->assertSame([], Graph::inputProblems(['nodes' => [['id' => 'start', 'type' => 'trigger.chat', 'config' => ['a', 'b']], 'x']]));

        // A guard: a run builds its graph by fromArray(), which does not ask for the list's problems.
        $this->assertSame('start', Graph::fromArray($graph, GraphTest::registry())->trigger()['id']);
    }

    /** @return list<array<string, mixed>> */
    private static function field(string $type, bool $required = false, array $more = []): array
    {
        return [['name' => 'f', 'type' => $type] + ($required ? ['required' => true] : []) + $more];
    }

    /** @return array<string, array{0: list<array<string, mixed>>, 1: array<string, mixed>, 2: array<string, list<string>>}> */
    public static function inputs(): array
    {
        $title = ['name' => 'title', 'type' => 'string', 'required' => true];
        $group = [['name' => 'notice', 'type' => 'group', 'fields' => [$title]]];
        $items = [['name' => 'items', 'type' => 'group', 'list' => true, 'fields' => [$title]]];
        $tone = [['name' => 'tone', 'type' => 'string', 'one_of' => ['warm', 'plain']]];
        $order = [['name' => 'order', 'type' => 'string', 'required' => true]];
        $texts = [['name' => 'tags', 'type' => 'string', 'list' => true]];
        $wrong = fn (string $path, string $what) => [$path => ["{$path} must be {$what}"]];

        return [
            'required, no key' => [$order, [], ['order' => ['order is required']]],
            'required, null' => [$order, ['order' => null], ['order' => ['order is required']]],
            'not required, no key' => [self::field('string'), [], []],
            'not required, null' => [self::field('string'), ['f' => null], []],
            'text, empty' => [self::field('string'), ['f' => ''], []],
            'text, number' => [self::field('string'), ['f' => 5], $wrong('f', 'a text')],
            'one_of, not a value' => [$tone, ['tone' => 'cold'], ['tone' => ['tone must be one of warm, plain']]],
            'one_of, a value' => [$tone, ['tone' => 'warm'], []],
            'number, int' => [self::field('number'), ['f' => 1], []],
            'number, float' => [self::field('number'), ['f' => 1.5], []],
            'number, text' => [self::field('number'), ['f' => '1'], $wrong('f', 'a number')],
            'integer, int' => [self::field('integer'), ['f' => 3], []],
            'integer, whole float' => [self::field('integer'), ['f' => 3.0], []],
            'integer, fraction' => [self::field('integer'), ['f' => 3.5], $wrong('f', 'a whole number')],
            'boolean, true' => [self::field('boolean'), ['f' => true], []],
            'boolean, 1' => [self::field('boolean'), ['f' => 1], $wrong('f', 'true or false')],
            'boolean, text' => [self::field('boolean'), ['f' => 'true'], $wrong('f', 'true or false')],
            'texts, empty' => [$texts, ['tags' => []], []],
            'texts, texts' => [$texts, ['tags' => ['a']], []],
            'texts, a number inside' => [$texts, ['tags' => ['a', 1]], $wrong('tags', 'a list of texts')],
            'texts, a text' => [$texts, ['tags' => 'a'], $wrong('tags', 'a list of texts')],
            'texts, an object' => [$texts, ['tags' => ['k' => 'a']], $wrong('tags', 'a list of texts')],
            'numbers, a text inside' => [self::field('number', false, ['list' => true]), ['f' => [1, '2']], $wrong('f', 'a list of numbers')],
            'whole numbers, a fraction inside' => [self::field('integer', false, ['list' => true]), ['f' => [1, 1.5]], $wrong('f', 'a list of whole numbers')],
            'true or false, a 1 inside' => [self::field('boolean', false, ['list' => true]), ['f' => [true, 1]], $wrong('f', 'a list of true or false')],
            'group, empty' => [[['name' => 'notice', 'type' => 'group', 'fields' => [['name' => 'title', 'type' => 'string']]]], ['notice' => []], []],
            'group, a list' => [$group, ['notice' => ['a']], $wrong('notice', 'a group of fields')],
            'group, a text' => [$group, ['notice' => 'a'], $wrong('notice', 'a group of fields')],
            'group, a required field missing' => [$group, ['notice' => ['body' => 'x']], ['notice.title' => ['notice.title is required']]],
            'list of groups, empty' => [$items, ['items' => []], []],
            'list of groups, sound items' => [$items, ['items' => [['title' => 'a'], ['title' => 'b']]], []],
            'list of groups, an object' => [$items, ['items' => ['title' => 'a']], $wrong('items', 'a list of groups')],
            'list of groups, a text' => [$items, ['items' => 'a'], $wrong('items', 'a list of groups')],
            'list of groups, a text inside' => [$items, ['items' => ['a']], $wrong('items', 'a list of groups')],
            'list of groups, the third lacks a title' => [$items, ['items' => [['title' => 'a'], ['title' => 'b'], []]], ['items.2.title' => ['items.2.title is required']]],
            'list of groups, a key the group does not name' => [$items, ['items' => [['title' => 'a', 'more' => 1]]], []],
            'list of groups, required, no key' => [[['name' => 'items', 'type' => 'group', 'list' => true, 'required' => true, 'fields' => [$title]]], [], ['items' => ['items is required']]],
            'a key the list does not name' => [$order, ['order' => 'a', 'other' => 1], []],
            'a key the group does not name' => [$group, ['notice' => ['title' => 'a', 'other' => 1]], []],
            'two problems at once' => [[...$order, ...self::field('number')], ['f' => 'x'], ['order' => ['order is required'], 'f' => ['f must be a number']]],
        ];
    }

    // Fails without: misfits() saying, for each field, the sentence the design's table gives for what is wrong with it.
    #[DataProvider('inputs')]
    public function test_misfits_says_where_an_input_does_not_fit(array $fields, array $input, array $expected): void
    {
        $this->assertSame($expected, InputFields::misfits($fields, $input));
    }

    // Fails without: a chat trigger's list beginning with a required text that an empty text still satisfies.
    public function test_a_chat_flows_text_is_required_and_may_be_empty(): void
    {
        $fields = InputFields::of($this->graph('trigger.chat', ['input' => self::SOUND]));

        $this->assertSame([], InputFields::misfits($fields, ['text' => '', 'order' => 1]));
        $this->assertSame(['text' => ['text is required']], InputFields::misfits($fields, ['order' => 1]));
    }

    // Fails without: the input handed over staying as it was, a whole number given 3.0 and a key no field names included.
    public function test_the_input_is_not_changed(): void
    {
        $input = ['order' => 3.0, 'other' => ['k' => 1]];
        $copy = $input;

        InputFields::misfits(self::SOUND, $input);

        $this->assertSame($copy, $input);
    }

    // Fails without: each item's sentences added to those before it, where a copy of them all for each takes minutes.
    public function test_a_long_list_of_groups_is_read_in_one_pass(): void
    {
        $fields = [['name' => 'items', 'type' => 'group', 'list' => true, 'fields' => self::SOUND]];
        $items = array_fill(0, 150_000, []);

        // Seconds of the processor's own time, of which one pass takes a small part of one.
        set_time_limit(30);
        try {
            $misfits = InputFields::misfits($fields, ['items' => $items]);
        } finally {
            set_time_limit(0);
        }

        $this->assertCount(150_000, $misfits);
        $this->assertSame(['items.149999.order is required'], $misfits['items.149999.order']);
    }

    // Fails without: check() throwing InputDoesNotFit with the version's number, the problems and the sentence in its message.
    public function test_check_throws_where_the_input_does_not_fit_the_version(): void
    {
        $version = new Version(['number' => 4, 'graph' => $this->graph('trigger.manual', ['input' => self::SOUND])]);

        try {
            InputFields::check($version, ['order' => 'x']);
            $this->fail('The input does not fit, and nothing was thrown.');
        } catch (InputDoesNotFit $e) {
            $this->assertSame(4, $e->version);
            $this->assertSame(InputFields::misfits(self::SOUND, ['order' => 'x']), $e->problems());
            $this->assertSame('order must be a whole number', $e->sentences());
            $this->assertStringStartsWith(InputDoesNotFit::SENTENCE, $e->getMessage());
        }
        InputFields::check($version, ['order' => 1]);
        $this->addToAssertionCount(1);
    }

    // Fails without: a version with no list, or one whose stored list cannot be read, taking any input.
    public function test_check_throws_nothing_for_a_version_with_no_readable_list(): void
    {
        foreach ([[], ['input' => 'x']] as $config) {
            InputFields::check(new Version(['number' => 1, 'graph' => $this->graph('trigger.manual', $config)]), ['anything' => 1]);
        }
        $this->addToAssertionCount(2);
    }

    // Fails without: of() reading a list only from the triggers of InputFields::TRIGGERS, which a mail's is not one of.
    public function test_a_mail_triggers_input_is_its_mailbox_and_four_texts(): void
    {
        $version = (new Version)->setRawAttributes(['graph' => json_encode($this->graph('trigger.mail', ['mailbox' => 'support', 'input' => [['name' => 'order', 'type' => 'integer', 'required' => true]]])), 'number' => 1], true);

        InputFields::check($version, ['mailbox' => 'support', 'fields' => ['from' => 'a@example.com', 'to' => 'support@example.com', 'subject' => '', 'text' => 'Hello']]);

        $this->assertNull(InputFields::of($version->graph));
    }
}
