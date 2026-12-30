<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Graph\Looped;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LoopedTest extends TestCase
{
    private const array STORY = [
        ['path' => 'title', 'type' => 'string'],
        ['path' => 'source', 'type' => 'group'],
        ['path' => 'source.name', 'type' => 'string'],
        ['path' => 'links', 'type' => 'group', 'list' => true, 'fields' => [['path' => 'url', 'type' => 'string']]],
    ];

    /** What the paths of the run hold, as the closure answers them. */
    private const array SAID = [
        'nodes.a.text' => [['path' => '', 'type' => 'string']],
        'nodes.8.text' => [['path' => '', 'type' => 'string']],
        'nodes.a.any' => [['path' => '', 'type' => 'any']],
        'nodes.a.texts' => [['path' => '', 'type' => 'string', 'list' => true]],
        'nodes.a.anys' => [['path' => '', 'type' => 'any', 'list' => true]],
        'nodes.a.stories' => [['path' => '', 'type' => 'group', 'list' => true, 'fields' => self::STORY]],
        'nodes.a.bare' => [['path' => '', 'type' => 'group', 'list' => true]],
        'nodes.a.loose' => [
            ['path' => '', 'type' => 'group', 'list' => true, 'fields' => self::STORY, 'loose' => true],
        ],
        'nodes.a.loose_texts' => [['path' => '', 'type' => 'string', 'list' => true, 'loose' => true]],
        'nodes.a.group' => [['path' => '', 'type' => 'group'], ...self::STORY],
        'nodes.a.loose_group' => [
            ['path' => '', 'type' => 'group', 'loose' => true],
            ['path' => 'source', 'type' => 'group', 'loose' => true],
        ],
    ];

    private static function at(): \Closure
    {
        return fn (string $path): array => self::SAID[$path] ?? [];
    }

    /** @return array<string, array{0: mixed, 1: list<array<string, mixed>>}> a list's path, and the rows of its item */
    public static function lists(): array
    {
        $any = [['path' => 'item', 'type' => 'any']];
        $story = [
            ['path' => 'item', 'type' => 'group'],
            ['path' => 'item.title', 'type' => 'string'],
            ['path' => 'item.source', 'type' => 'group'],
            ['path' => 'item.source.name', 'type' => 'string'],
            ['path' => 'item.links', 'type' => 'group', 'list' => true, 'fields' => self::STORY[3]['fields']],
        ];
        $loose = array_map(
            fn (array $row) => $row + ($row['type'] === 'group' ? ['loose' => true] : []),
            $story,
        );

        return [
            'groups with fields' => ['nodes.a.stories', $story],
            'texts' => ['nodes.a.texts', [['path' => 'item', 'type' => 'string']]],
            'any values' => ['nodes.a.anys', $any],
            'not said' => ['nodes.a.zzz', $any],
            'no list' => ['nodes.a.text', $any],
            'no path' => [['nodes.a.texts'], $any],
            'groups whose fields are not said' => [
                'nodes.a.bare',
                [['path' => 'item', 'type' => 'group', 'loose' => true]],
            ],
            'groups that may hold more' => ['nodes.a.loose', $loose],
            'texts of an input that may hold more' => [
                'nodes.a.loose_texts',
                [['path' => 'item', 'type' => 'string']],
            ],
        ];
    }

    // Fails without: an item typed by the list, its fields under it, loose where a group may hold more than is named
    #[DataProvider('lists')]
    public function test_the_steps_of_a_loop_are_given_an_item_and_its_number(mixed $list, array $item): void
    {
        $rows = [...$item, ['path' => 'number', 'type' => 'integer']];

        $this->assertSame(
            array_map(fn (array $row) => $row + ['inside' => true], $rows),
            Looped::inside(['list' => $list], self::at()),
        );
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<array<string, mixed>>}> a config, and `results` */
    public static function given(): array
    {
        $results = ['path' => 'results', 'type' => 'any', 'list' => true];
        $group = ['path' => 'results', 'type' => 'group', 'list' => true];

        return [
            'a text' => [['gives' => 'nodes.a.text'], [['path' => 'results', 'type' => 'string', 'list' => true]]],
            'a group' => [['gives' => 'nodes.a.group'], [$group + ['fields' => self::STORY]]],
            'a group that may hold more' => [
                ['gives' => 'nodes.a.loose_group'],
                [$group + ['fields' => [['path' => 'source', 'type' => 'group']], 'loose' => true]],
            ],
            'a list' => [['gives' => 'nodes.a.texts'], [$results]],
            'not said' => [['gives' => 'last.text'], [$results]],
            'nothing chosen' => [[], []],
            'no path' => [['gives' => 5], []],
        ];
    }

    // Fails without: the results typed as a list of the value each item gives, and none where no value is chosen
    #[DataProvider('given')]
    public function test_a_loop_that_has_ended_gives_what_each_item_gave(array $config, array $results): void
    {
        $rows = [...$results, ['path' => 'skipped', 'type' => 'integer']];

        $this->assertSame($rows, Looped::after($config, self::at()));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> a config, and what is said of it */
    public static function judged(): array
    {
        $only = fn (string $path) => "list reads {$path}, which only the steps of the loop 7 are given";
        $none = fn (string $path) => "gives reads {$path}, which no step of the loop 7 gives";

        return [
            'a list that is a text' => [['list' => 'nodes.a.text'], ['list reads nodes.a.text, which is no list']],
            'a list of any type' => [['list' => 'nodes.a.any'], []],
            'a list not said' => [['list' => 'nodes.a.zzz'], []],
            'a list a step of the loop gives' => [['list' => 'nodes.8.rows'], [$only('nodes.8.rows')]],
            'a text a step of the loop gives' => [['list' => 'nodes.8.text'], [$only('nodes.8.text')]],
            'a list the loop itself gives' => [['list' => 'nodes.7.item'], [$only('nodes.7.item')]],
            'a value of a step outside the loop' => [['gives' => 'nodes.a.text'], [$none('nodes.a.text')]],
            'a value the loop gives when it has ended' => [
                ['gives' => 'nodes.7.results'],
                [$none('nodes.7.results')],
            ],
            'a value of the input' => [['gives' => 'input.text'], [$none('input.text')]],
            'a value of a step of the loop' => [['gives' => 'nodes.8.text'], []],
            'the item' => [['gives' => 'nodes.7.item'], []],
            'the number' => [['gives' => 'nodes.7.number'], []],
            'the last step of the item' => [['gives' => 'last.text'], []],
            'settings that are no paths' => [['list' => ['x'], 'gives' => false], []],
            'a path that is no UTF-8' => [['gives' => "nodes.a.\xff"], []],
        ];
    }

    // Fails without: a list that is none, one the loop makes itself, and a value from outside the loop each said
    #[DataProvider('judged')]
    public function test_what_a_loops_two_paths_cannot_read_is_said(array $config, array $problems): void
    {
        $this->assertSame($problems, Looped::problems('7', $config, self::at(), ['8']));
    }
}
