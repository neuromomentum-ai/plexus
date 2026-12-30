<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Graph\Shaped;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ShapedTest extends TestCase
{
    /** The fields of one story. */
    private const STORY = [
        ['path' => 'title', 'type' => 'string'],
        ['path' => 'source', 'type' => 'group'],
        ['path' => 'source.name', 'type' => 'string'],
        ['path' => 'source.rank', 'type' => 'integer'],
        ['path' => 'extra', 'type' => 'any'],
        ['path' => 'tags', 'type' => 'string', 'list' => true],
        ['path' => 'links', 'type' => 'group', 'list' => true],
        ['path' => 'links.url', 'type' => 'string'],
    ];

    /** What the paths of the run hold, as the closure answers them. */
    private const SAID = [
        'text' => [['path' => '', 'type' => 'string']],
        'any' => [['path' => '', 'type' => 'any']],
        'group' => [
            ['path' => '', 'type' => 'group'],
            ['path' => 'title', 'type' => 'string'],
            ['path' => 'source', 'type' => 'group'],
            ['path' => 'source.name', 'type' => 'string'],
        ],
        'texts' => [['path' => '', 'type' => 'string', 'list' => true]],
        'anys' => [['path' => '', 'type' => 'any', 'list' => true]],
        'dates' => [['path' => '', 'type' => 'date', 'list' => true]],
        'stories' => [['path' => '', 'type' => 'group', 'list' => true, 'fields' => self::STORY]],
        'loose' => [['path' => '', 'type' => 'group', 'list' => true, 'fields' => self::STORY, 'loose' => true]],
        'loose texts' => [['path' => '', 'type' => 'string', 'list' => true, 'loose' => true]],
        'bare' => [['path' => '', 'type' => 'group', 'list' => true]],
        'empty' => [['path' => '', 'type' => 'group', 'list' => true, 'fields' => []]],
    ];

    /** @return array{rows: list<array<string, mixed>>, problems: list<string>} */
    private function shaped(array ...$values): array
    {
        return Shaped::of(['values' => $values], fn (string $path): array => self::SAID[$path] ?? []);
    }

    /** @return array{name: string, from: array{path: string}, then: list<array<string, mixed>>} */
    private static function value(string $path, array ...$then): array
    {
        return ['name' => 'v', 'from' => ['path' => $path], 'then' => $then];
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<array<string, mixed>>}> */
    public static function typed(): array
    {
        $any = ['path' => 'v', 'type' => 'any'];
        $anys = $any + ['list' => true];
        $texts = ['path' => 'v', 'type' => 'string', 'list' => true];
        $stories = ['path' => 'v', 'type' => 'group', 'list' => true, 'fields' => self::STORY];
        $source = [['path' => 'name', 'type' => 'string'], ['path' => 'rank', 'type' => 'integer']];

        return [
            'a value as it is' => [self::value('text'), [['path' => 'v', 'type' => 'string']]],
            'a list of groups as it is' => [self::value('stories'), [$stories]],
            'a group as it is, its rows under the name' => [self::value('group'), [
                ['path' => 'v', 'type' => 'group'],
                ['path' => 'v.title', 'type' => 'string'],
                ['path' => 'v.source', 'type' => 'group'],
                ['path' => 'v.source.name', 'type' => 'string'],
            ]],
            'a source not said' => [self::value('nothing'), [$any]],
            'a field taken' => [self::value('stories', ['take' => 'title']), [$texts]],
            'a field inside a group taken' => [
                self::value('stories', ['take' => 'source.rank']),
                [['path' => 'v', 'type' => 'integer', 'list' => true]],
            ],
            'a group taken' => [
                self::value('stories', ['take' => 'source']),
                [['path' => 'v', 'type' => 'group', 'list' => true, 'fields' => $source]],
            ],
            'a field of any type taken' => [self::value('stories', ['take' => 'extra']), [$anys]],
            'a field under one of any type taken' => [self::value('stories', ['take' => 'extra.x']), [$anys]],
            'a field that is a list taken' => [self::value('stories', ['take' => 'tags']), [$anys]],
            'a field under a list taken' => [self::value('stories', ['take' => 'links.url']), [$anys]],
            'a field the items have not taken' => [self::value('stories', ['take' => 'heading']), [$anys]],
            'a field of a source not said taken' => [self::value('nothing', ['take' => 'title']), [$anys]],
            'the first of a list' => [self::value('stories', ['first' => 3]), [$stories]],
            'the first of what is no list' => [self::value('text', ['first' => 3]), [$anys]],
            'the first, then a field' => [self::value('stories', ['first' => 3], ['take' => 'title']), [$texts]],
            'a field, then the first' => [self::value('stories', ['take' => 'title'], ['first' => 3]), [$texts]],
            'a list joined' => [self::value('texts', ['join' => ', ']), [['path' => 'v', 'type' => 'string']]],
            'a source not said joined' => [
                self::value('nothing', ['join' => '']),
                [['path' => 'v', 'type' => 'string']],
            ],
            'a list counted' => [self::value('stories', ['count' => true]), [['path' => 'v', 'type' => 'integer']]],
            'a source not said counted' => [
                self::value('nothing', ['count' => true]),
                [['path' => 'v', 'type' => 'integer']],
            ],
            'a chain that is not sound' => [self::value('stories', ['count' => true], ['first' => 3]), [$any]],
            'a text' => [['name' => 'v', 'from' => 'On {{ text }}'], [['path' => 'v', 'type' => 'string']]],
            'a value with no source' => [['name' => 'v'], [$any]],
            'a name that is none' => [['name' => 'my title'] + self::value('group'), []],
        ];
    }

    // Fails without: each value typed from the row its path reads, one action after another.
    #[DataProvider('typed')]
    public function test_a_value_is_typed_by_its_source_and_its_actions(array $value, array $rows): void
    {
        $this->assertSame($rows, $this->shaped($value)['rows']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> */
    public static function judged(): array
    {
        $noList = fn (string $path) => ["values.v has actions, and {$path} is no list"];
        $noField = fn (string $path, string $field) => [
            "values.v takes the field {$field}, and the items of {$path} have no field {$field}",
        ];

        return [
            'no actions on what is no list' => [self::value('text'), []],
            'actions on a text' => [self::value('text', ['count' => true]), $noList('text')],
            'a field taken of a group that is no list' => [self::value('group', ['take' => 'title']), $noList('group')],
            'actions on any' => [self::value('any', ['take' => 'title']), []],
            'actions on a source not said' => [self::value('nothing', ['take' => 'title']), []],
            'a field the items have' => [self::value('stories', ['take' => 'source.name']), []],
            'a field the items have not' => [
                self::value('stories', ['take' => 'heading']),
                $noField('stories', 'heading'),
            ],
            'the same after the first' => [
                self::value('stories', ['first' => 3], ['take' => 'heading']),
                $noField('stories', 'heading'),
            ],
            'a field that is a list' => [self::value('stories', ['take' => 'tags']), $noField('stories', 'tags')],
            'a field under a list' => [
                self::value('stories', ['take' => 'links.url']),
                $noField('stories', 'links.url'),
            ],
            'a field under one of any type' => [self::value('stories', ['take' => 'extra.x']), []],
            'a field under a list the items say no more of' => [self::value('stories', ['take' => 'tags.0']), []],
            'a field under a text' => [
                self::value('stories', ['take' => 'title.x']),
                $noField('stories', 'title.x'),
            ],
            'a field of texts' => [self::value('texts', ['take' => 'title']), $noField('texts', 'title')],
            'a field of a list of any' => [self::value('anys', ['take' => 'title']), []],
            'a field of a list of a type of its own' => [self::value('dates', ['take' => 'title']), []],
            'a field of groups that say none' => [self::value('bare', ['take' => 'title']), []],
            'a field of groups with none' => [self::value('empty', ['take' => 'title']), []],
            'a field no row names of items that may hold more' => [self::value('loose', ['take' => 'heading']), []],
            'a field of texts of an input that may hold more' => [
                self::value('loose texts', ['take' => 'title']),
                $noField('loose texts', 'title'),
            ],
            'a field that is a list of items that may hold more' => [
                self::value('loose', ['take' => 'tags']),
                $noField('loose', 'tags'),
            ],
            'a field under a list of items that may hold more' => [
                self::value('loose', ['take' => 'links.url']),
                $noField('loose', 'links.url'),
            ],
            'a field under a named list that no row names' => [
                self::value('stories', ['take' => 'tags.name']),
                $noField('stories', 'tags.name'),
            ],
            'the same of items that may hold more' => [
                self::value('loose', ['take' => 'tags.name']),
                $noField('loose', 'tags.name'),
            ],
            'a field whose name only begins as a list is named' => [
                self::value('loose', ['take' => 'tagsets.name']),
                [],
            ],
            'a field that is no UTF-8' => [self::value('stories', ['take' => "\xB1"]), []],
        ];
    }

    // Fails without: actions on what is no list, and a field the items have not, each said where the source is said.
    #[DataProvider('judged')]
    public function test_what_the_actions_ask_of_the_source_and_it_has_not_is_said(array $value, array $problems): void
    {
        $this->assertSame($problems, $this->shaped($value)['problems']);
    }

    // Fails without: the values in the order they are stored, each with its own problem.
    public function test_several_values_are_answered_in_their_order(): void
    {
        $shaped = $this->shaped(
            ['name' => 'z'] + self::value('text', ['join' => ' ']),
            ['name' => 'a'] + self::value('texts', ['take' => 'title']),
        );

        $this->assertSame(['z', 'a'], array_column($shaped['rows'], 'path'));
        $this->assertSame([
            'values.z has actions, and text is no list',
            'values.a takes the field title, and the items of texts have no field title',
        ], $shaped['problems']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function noValues(): array
    {
        return [
            'a text' => ['x'],
            'a map' => [['v' => ['path' => 'text']]],
            'a value that is no object' => [[self::value('text', ['count' => true]), 'x']],
            'a value with no name' => [[self::value('text', ['count' => true]), ['from' => 'x']]],
        ];
    }

    // Fails without: values that are no list of named ones answering no rows and no problems, and no exception.
    #[DataProvider('noValues')]
    public function test_what_is_no_list_of_named_values_answers_nothing(mixed $values): void
    {
        $shaped = Shaped::of(['values' => $values], fn (string $path): array => self::SAID[$path] ?? []);

        $this->assertSame(['rows' => [], 'problems' => []], $shaped);
    }
}
