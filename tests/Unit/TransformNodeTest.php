<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\TransformNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class TransformNodeTest extends TestCase
{
    private const STORIES = ['path' => 'nodes.pick.structured.stories'];

    private function node(): TransformNode
    {
        return $this->app->make(Registry::class)->nodeType(TransformNode::TYPE);
    }

    private static function row(mixed $name, mixed $from, mixed $then = null): array
    {
        return ['name' => $name, 'from' => $from] + ($then === null ? [] : ['then' => $then]);
    }

    // Fails without: the type registered with one port and the one field of its form
    public function test_the_type_has_one_port_and_one_field(): void
    {
        $this->assertSame(['out'], $this->node()->ports([]));
        $this->assertSame([['key' => 'values', 'label' => 'Values', 'kind' => 'shaped',
            'help' => 'Each row names a value and says what it is made of. The names are what later steps read.'],
        ], $this->node()->form());
    }

    // Fails without: a step that can fail, calls no model and so is never tried again
    public function test_a_failed_step_has_then_alone(): void
    {
        $this->assertSame(['on_failure'], array_column(FailureSettings::form($this->node()), 'key'));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> */
    public static function faults(): array
    {
        $unread = 'values must be a list of named values';
        $action = 'values.a has an action that is none of take with a field, first with a whole number from 1, '
            .'join with a text and count';
        $place = 'values.a has an action out of place: a field is taken once, and nothing follows join or count';
        $of = fn (mixed $from, mixed $then = null): array => ['values' => [self::row('a', $from, $then)]];
        $acted = fn (mixed ...$then): array => $of(self::STORIES, $then);

        return [
            'values that are a string' => [['values' => 'x'], [$unread]],
            'values that are a map' => [['values' => ['a' => 'x']], [$unread]],
            'a row that is no object, said once' => [['values' => ['x', 'y']], [$unread]],
            'a row without a name' => [['values' => [['from' => 'x']]], [$unread]],
            'a name that is no string' => [['values' => [self::row(7, 'x')]], [$unread]],
            'a name of two words' => [
                ['values' => [self::row('my title', 'x')]],
                ['values.my title is not a name of a letter or _ and then letters, digits or _'],
            ],
            'a name three times, said once' => [
                ['values' => [self::row('a', 'x'), self::row('a', 'y'), self::row('a', 'z')]],
                ['values names a twice'],
            ],
            'the names of a failure' => [
                ['values' => [self::row('failure', 'x'), self::row('error', 'y')]],
                ['values.failure is a name the step writes itself', 'values.error is a name the step writes itself'],
            ],
            'the names a run and an Output step write themselves' => [
                ['values' => [self::row('fixed', 'x'), self::row('ended_at', 'x'), self::row('route', 'x')]],
                [
                    'values.fixed is a name the step writes itself',
                    'values.ended_at is a name the step writes itself',
                    'values.route is a name the step writes itself',
                ],
            ],
            'a name of the step itself, twice' => [
                ['values' => [self::row('error', 'x'), self::row('error', 'y')]],
                ['values.error is a name the step writes itself', 'values names error twice'],
            ],
            'no value' => [['values' => [['name' => 'a']]], ['values.a must be a text, a path or a value']],
            'a group' => [$of(['fields' => ['b' => 'x']]), ['values.a must be a text, a path or a value']],
            'a path that is a list' => [
                $of(['path' => ['x']], [['count' => true]]),
                ['values.a must be a text, a path or a value'],
            ],
            'a fixed list' => [
                $of(['value' => [1]]),
                ['values.a is a fixed value that is no text, number or yes or no'],
            ],
            'actions on a text' => [
                $of('x', [['count' => true]]),
                ['values.a has actions, and only a value read from the run takes them'],
            ],
            'then that is no list' => [$of(self::STORIES, 'count'), [$action]],
            'an action of two keys' => [$acted(['first' => 1, 'join' => ',']), [$action]],
            'first 0' => [$acted(['first' => 0]), [$action]],
            'first of a text' => [$acted(['first' => '2']), [$action]],
            'take of a list' => [$acted(['take' => ['title']]), [$action]],
            'take of nothing' => [$acted(['take' => '']), [$action]],
            'join of a number' => [$acted(['join' => 1]), [$action]],
            'count false' => [$acted(['count' => false]), [$action]],
            'an action of no such kind' => [$acted(['last' => 1]), [$action]],
            'two bad actions, said once' => [$acted(['first' => 0], 'x'), [$action]],
            'a field taken twice' => [$acted(['take' => 'a'], ['take' => 'b']), [$place]],
            'an action after join' => [$acted(['join' => ','], ['first' => 1]), [$place]],
            'an action after count' => [$acted(['count' => true], ['count' => true]), [$place]],
            'a value not chosen, asked nothing more' => [
                $of(['path' => ''], 'count'),
                ['values.a has no value chosen'],
            ],
        ];
    }

    /** @param  list<string>  $problems */
    // Fails without: the sentence of this fault in problems()
    #[DataProvider('faults')]
    public function test_a_stored_config_that_is_wrong_is_said(array $config, array $problems): void
    {
        $this->assertSame($problems, $this->node()->problems($config));
    }

    // Fails without: all three kinds and all four actions taken as sound, the name `text` too, and a step with no values
    public function test_a_sound_config_says_nothing(): void
    {
        $config = ['values' => [
            self::row('titles', self::STORIES, [['take' => 'title'], ['first' => 10], ['join' => '']]),
            self::row('count', self::STORIES, [['count' => true]]),
            self::row('text', '{{ input.title }}', []),
            self::row('limit', ['value' => 0]),
            self::row('draft', ['value' => false]),
        ]];

        $this->assertSame([], $this->node()->problems($config));
        $this->assertSame([], $this->node()->problems([]));
    }

    // Fails without: reads() taking each row's path and placeholders in order, the path not chosen left out
    public function test_it_reads_what_its_rows_name(): void
    {
        $config = ['values' => [
            self::row('b', '{{ input.title }} {{ nodes.a.text }}'),
            self::row('c', ['path' => '']),
            self::row('d', self::STORIES, [['join' => '{{ input.not }}']]),
            self::row('e', ['value' => '{{ input.fixed }}']),
            'x',
        ]];

        $this->assertSame(
            ['input.title', 'nodes.a.text', 'nodes.pick.structured.stories'],
            $this->node()->reads($config),
        );
    }

    /** @return array<string, array{0: mixed, 1: mixed, 2: array<string, mixed>}> */
    public static function types(): array
    {
        $list = ['type' => 'any', 'list' => true];
        $any = ['type' => 'any'];

        return [
            'a text' => ['x', null, ['type' => 'string']],
            'a fixed text' => [['value' => ''], null, ['type' => 'string']],
            'a fixed integer' => [['value' => 3], null, ['type' => 'number']],
            'a fixed float' => [['value' => 1.5], null, ['type' => 'number']],
            'a fixed yes or no' => [['value' => false], null, ['type' => 'boolean']],
            'a fixed list' => [['value' => [1]], null, $any],
            'a path' => [self::STORIES, null, $any],
            'a path joined' => [self::STORIES, [['take' => 'a'], ['join' => ',']], ['type' => 'string']],
            'a path counted' => [self::STORIES, [['count' => true]], ['type' => 'integer']],
            'a path taken from' => [self::STORIES, [['take' => 'a']], $list],
            'a path cut' => [self::STORIES, [['take' => 'a'], ['first' => 2]], $list],
            'a path with an unsound action' => [self::STORIES, [['first' => 0]], $any],
            'a path with actions out of place' => [self::STORIES, [['count' => true], ['first' => 1]], $any],
            'a text with actions' => ['x', [['count' => true]], $any],
            'a value not chosen' => [['path' => ''], [['count' => true]], $any],
        ];
    }

    // Fails without: the type gives() says of this entry from the config alone
    #[DataProvider('types')]
    public function test_the_config_alone_says_the_type_of_a_row(mixed $from, mixed $then, array $type): void
    {
        $config = ['values' => [self::row('a', $from, $then)]];

        $this->assertSame([['path' => 'a'] + $type], $this->node()->gives($config));
    }

    // Fails without: rows in order, a name that is no name left out, nothing of a config that cannot be read
    public function test_it_gives_a_row_for_each_sound_name(): void
    {
        $config = ['values' => [self::row('b', 'x'), self::row('my title', 'x'), self::row('a', 'y')]];

        $this->assertSame(['b', 'a'], array_column($this->node()->gives($config), 'path'));
        $this->assertSame([], $this->node()->gives(['values' => [self::row('a', 'x'), 'y']]));
    }

    /** A context whose input holds $input, after a step `pick` that put out $picked. */
    private static function context(array $input = [], array $picked = []): RunContext
    {
        $context = new RunContext($input);
        $context->put('pick', $picked);

        return $context;
    }

    private function shaped(mixed $list, array ...$then): mixed
    {
        $config = ['values' => [self::row('a', ['path' => 'input.list'], $then)]];

        return $this->node()->run($config, self::context(['list' => $list]))->output['a'];
    }

    /** @return array<string, array{0: list<array<string, mixed>>, 1: mixed}> */
    public static function shapes(): array
    {
        $titles = ['A', 'B', 'C'];

        return [
            'take' => [[['take' => 'title']], $titles],
            'first' => [[['first' => 1]], [['title' => 'A', 'by' => ['name' => 'Ann']]]],
            'count' => [[['count' => true]], 3],
            'take then first' => [[['take' => 'title'], ['first' => 2]], ['A', 'B']],
            'first then take' => [[['first' => 2], ['take' => 'by.name']], ['Ann']],
            'take then join' => [[['take' => 'title'], ['join' => ' + ']], 'A + B + C'],
        ];
    }

    // Fails without: this action, or this chain of them, done on the list
    #[DataProvider('shapes')]
    public function test_a_list_is_shaped_by_its_actions(array $then, mixed $gives): void
    {
        $stories = [['title' => 'A', 'by' => ['name' => 'Ann']], ['title' => 'B'], ['title' => 'C', 'by' => 'Cy']];

        $this->assertSame($gives, $this->shaped($stories, ...$then));
    }

    // Fails without: an item that is no group, or holds nothing at the field, left out and the rest numbered from 0
    public function test_take_leaves_out_an_item_without_the_field(): void
    {
        $list = ['text', ['title' => null], ['other' => 1], ['title' => false], ['title' => '']];

        $this->assertSame([false, ''], $this->shaped($list, ['take' => 'title']));
    }

    // Fails without: join writing each item as a text with values writes it, a group as JSON
    public function test_join_writes_each_item_as_text(): void
    {
        $this->assertSame('x,true,{"a":"ą"}', $this->shaped(['x', true, ['a' => 'ą']], ['join' => ',']));
    }

    // Fails without: an empty list going through every action
    public function test_an_empty_list_goes_through_every_action(): void
    {
        $this->assertSame(
            [[], [], '', 0],
            [
                $this->shaped([], ['take' => 'title']),
                $this->shaped([], ['first' => 3]),
                $this->shaped([], ['join' => ',']),
                $this->shaped([], ['count' => true]),
            ],
        );
    }

    // Fails without: the throw for a value with actions that is an array and no list
    public function test_a_group_takes_no_actions(): void
    {
        $this->expectExceptionObject(new \RuntimeException('the value a is no list, so its actions cannot be done'));

        $this->shaped(['title' => 'A'], ['count' => true]);
    }

    // Fails without: the row of a path that reads nothing left out, and a fixed false, 0 and an empty text kept
    public function test_it_gives_each_value_by_name_in_order(): void
    {
        $config = ['values' => [
            self::row('draft', ['value' => false]),
            self::row('gone', ['path' => 'nodes.pick.nothing'], [['count' => true]]),
            self::row('limit', ['value' => 0]),
            self::row('note', '{{ input.nothing }}'),
        ]];

        $outcome = $this->node()->run($config, self::context());

        $this->assertSame('out', $outcome->port);
        $this->assertSame(['draft' => false, 'limit' => 0, 'note' => ''], $outcome->output);
    }

    // Fails without: given() told, before an action fails the step, what each row read from the run and no more
    public function test_the_step_keeps_what_it_read_from_the_run(): void
    {
        $context = self::context(['title' => 'News'], ['tags' => ['a', 'b']]);
        $config = ['values' => [
            self::row('count', ['path' => 'nodes.pick.tags'], [['count' => true]]),
            self::row('headline', '{{ input.title }}!'),
            self::row('gone', ['path' => 'input.nothing']),
            self::row('plain', 'as written'),
            self::row('limit', ['value' => 3]),
            self::row('broken', ['path' => 'input.title'], [['count' => true]]),
        ]];

        try {
            $this->node()->run($config, $context);
        } catch (\RuntimeException) {
        }

        $this->assertSame(['count' => ['a', 'b'], 'headline' => 'News!', 'broken' => 'News'], $context->taken());
    }
}
