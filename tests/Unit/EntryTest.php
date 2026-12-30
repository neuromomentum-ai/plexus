<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\Entry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EntryTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function forms(): array
    {
        return [
            'a text' => ['Hello {{ input.name }}', Entry::TEXT],
            'an empty text' => ['', Entry::TEXT],
            'a path' => [['path' => 'input.name'], Entry::PATH],
            'a value that is no' => [['value' => false], Entry::VALUE],
            'fields' => [['fields' => ['name' => 'x']], Entry::FIELDS],
            'two keys' => [['path' => 'input.name', 'value' => 1], null],
            'an empty path' => [['path' => ''], null],
            'a path that is no text' => [['path' => 3], null],
            'a null value' => [['value' => null], null],
            'fields that are a list' => [['fields' => ['a', 'b']], null],
            'another key' => [['text' => 'x'], null],
            'a number' => [3, null],
        ];
    }

    // Fails without: each of the four forms of an entry told apart, and what is none of them.
    #[DataProvider('forms')]
    public function test_an_entry_has_one_of_four_forms_or_none(mixed $entry, ?string $form): void
    {
        $this->assertSame($form, Entry::form($entry));
    }

    /** @return array<string, array{0: mixed, 1: list<string>}> */
    public static function reading(): array
    {
        return [
            'the placeholders of a text' => ['{{ input.name }} and {{ last.text }}', ['input.name', 'last.text']],
            'a path' => [['path' => 'input.name'], ['input.name']],
            'a path beside another key' => [['path' => 'input.name', 'value' => 1], ['input.name']],
            'a value, which is not read' => [['value' => '{{ input.name }}'], []],
            'what is no entry' => [3, []],
        ];
    }

    // Fails without: the paths an entry reads, also of one that has more keys than one.
    #[DataProvider('reading')]
    public function test_it_says_the_paths_an_entry_reads(mixed $entry, array $paths): void
    {
        $this->assertSame($paths, Entry::reads($entry));
    }

    /** @return array<string, array{0: string|array<string, mixed>, 1: mixed}> */
    public static function giving(): array
    {
        return [
            'a text, rendered' => ['Hello {{ input.name }}', 'Hello Ada'],
            'what stands at a path, as it is' => [['path' => 'input.tags'], ['a', 'b']],
            'a path that leads nowhere' => [['path' => 'input.gone'], null],
            'a value, as it is' => [['value' => '{{ input.name }}'], '{{ input.name }}'],
        ];
    }

    // Fails without: a text rendered, a path read from the run and a value given as it stands.
    #[DataProvider('giving')]
    public function test_it_gives_what_an_entry_says_in_a_run(string|array $entry, mixed $given): void
    {
        $this->assertSame($given, Entry::read($entry, new RunContext(['name' => 'Ada', 'tags' => ['a', 'b']])));
    }
}
