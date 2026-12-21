<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Nodes\Fields;
use PHPUnit\Framework\TestCase;

class FieldsTest extends TestCase
{
    // Fails without: problems() refusing a kind outside KINDS_OF_OPTIONS.
    public function test_a_kind_a_guards_field_may_not_be_is_refused(): void
    {
        $this->assertSame(
            ['The fields of the guard withhold: pattern is of the kind json, which a guard\'s or a check\'s field may not be.'],
            Fields::problems([['key' => 'pattern', 'label' => 'Pattern', 'kind' => 'json']], 'guard withhold'),
        );
    }

    // Fails without: problems() refusing a kind outside KINDS_OF_OPTIONS inside a group or rows.
    public function test_a_kind_a_checks_field_may_not_be_is_refused_inside_rows(): void
    {
        $this->assertSame(
            ['The fields of the check shop.rules: words is of the kind names, which a guard\'s or a check\'s field may not be.'],
            Fields::problems([['key' => 'rules', 'label' => 'Rules', 'kind' => 'rows', 'fields' => [
                ['key' => 'words', 'label' => 'Words', 'kind' => 'names', 'options' => 'tools'],
            ]]], 'check shop.rules'),
        );
    }

    // Fails without: problems() refusing a key that two fields of one list name.
    public function test_a_key_named_twice_is_refused(): void
    {
        $this->assertSame(
            ['The fields of the guard withhold: pattern is named twice.'],
            Fields::problems([
                ['key' => 'pattern', 'label' => 'Pattern', 'kind' => 'pattern'],
                ['key' => 'pattern', 'label' => 'Another', 'kind' => 'text'],
            ], 'guard withhold'),
        );
    }

    // Fails without: problems() refusing a field of a guard that is keyed as the guard node's own key.
    public function test_a_key_the_guard_node_keeps_is_refused(): void
    {
        $this->assertSame(
            ['The fields of the guard withhold: text is a key of the guard node itself.'],
            Fields::problems([['key' => 'text', 'label' => 'Text', 'kind' => 'text']], 'guard withhold', ['use', 'text']),
        );
    }

    // Fails without: problems() refusing a field of a check that is keyed as the check's own key.
    public function test_a_key_the_check_keeps_is_refused(): void
    {
        $this->assertSame(
            ['The fields of the check shop.rules: use is a key of the check itself.'],
            Fields::problems([['key' => 'use', 'label' => 'Use', 'kind' => 'text']], 'check shop.rules', ['use']),
        );
    }

    // Fails without: problems() looking at the top level of the fields alone for the keys an owner keeps.
    public function test_a_key_the_node_keeps_is_free_inside_a_group(): void
    {
        $this->assertSame(
            [],
            Fields::problems([['key' => 'extra', 'label' => 'Extra', 'kind' => 'group', 'fields' => [
                ['key' => 'text', 'label' => 'Text', 'kind' => 'text'],
            ]]], 'guard withhold', ['use', 'text']),
        );
    }

    // Fails without: problems() resolving a port's of among the fields of the kind node beside it.
    public function test_a_port_whose_of_names_no_node_field_is_refused(): void
    {
        $this->assertSame(
            ['The fields of the check shop.rules: the port port names lang, which is no field of the kind node.'],
            Fields::problems([
                ['key' => 'lang', 'label' => 'Language', 'kind' => 'choice', 'options' => ['en', 'lt']],
                ['key' => 'port', 'label' => 'Port', 'kind' => 'port', 'of' => 'lang'],
            ], 'check shop.rules'),
        );
    }

    // Fails without: problems() refusing a group or rows inside a group or rows.
    public function test_a_group_inside_rows_is_refused(): void
    {
        $this->assertSame(
            ['The fields of the guard withhold: rules holds a group or rows inside a group or rows.'],
            Fields::problems([['key' => 'rules', 'label' => 'Rules', 'kind' => 'rows', 'fields' => [
                ['key' => 'inner', 'label' => 'Inner', 'kind' => 'group', 'fields' => []],
            ]]], 'guard withhold'),
        );
    }

    // Fails without: problems() refusing a choice whose options is a source or an empty list, not a list of its own.
    public function test_a_choice_with_no_list_of_its_own_is_refused(): void
    {
        foreach (['models', []] as $options) {
            $this->assertSame(
                ['The fields of the check shop.rules: model is a choice with no list of its own.'],
                Fields::problems([['key' => 'model', 'label' => 'Model', 'kind' => 'choice', 'options' => $options]], 'check shop.rules'),
            );
        }
    }

    // Fails without: problems() refusing a field with template true, at the top and inside a group or rows.
    public function test_a_template_is_refused(): void
    {
        $this->assertSame(
            [
                'The fields of the guard withhold: fallback is a template, which a guard\'s or a check\'s field may not be.',
                'The fields of the guard withhold: reply is a template, which a guard\'s or a check\'s field may not be.',
            ],
            Fields::problems([
                ['key' => 'fallback', 'label' => 'Fallback', 'kind' => 'long_text', 'template' => true],
                ['key' => 'rules', 'label' => 'Rules', 'kind' => 'rows', 'fields' => [
                    ['key' => 'reply', 'label' => 'Reply', 'kind' => 'text', 'template' => true],
                ]],
            ], 'guard withhold'),
        );
    }

    // Fails without: problems() refusing a field whose key is missing or is no text, at the top and inside a group or rows.
    public function test_a_field_with_no_key_is_refused(): void
    {
        $this->assertSame(
            [
                'The fields of the guard g: a field has no key.',
                'The fields of the check shop.rules: a field has no key.',
            ],
            [
                ...Fields::problems([['label' => 'Limit', 'kind' => 'number']], 'guard g'),
                ...Fields::problems([['key' => 'rules', 'label' => 'Rules', 'kind' => 'rows', 'fields' => [
                    ['key' => 7, 'label' => 'Limit', 'kind' => 'number'],
                ]]], 'check shop.rules'),
            ],
        );
    }

    // Fails without: problems() refusing an empty key as no key, at the top and inside a group or rows.
    public function test_a_field_with_an_empty_key_is_refused(): void
    {
        $this->assertSame(
            [
                'The fields of the check shop.rules: a field has no key.',
                'The fields of the guard g: a field has no key.',
            ],
            [
                ...Fields::problems([['key' => '', 'label' => 'Limit', 'kind' => 'number']], 'check shop.rules'),
                ...Fields::problems([['key' => 'settings', 'label' => 'Settings', 'kind' => 'group', 'fields' => [
                    ['key' => '', 'label' => 'Limit', 'kind' => 'number'],
                ]]], 'guard g'),
            ],
        );
    }

    // Fails without: problems() refusing an entry of the list that is no array, at the top and inside a group or rows.
    public function test_an_entry_that_is_no_field_is_refused(): void
    {
        $this->assertSame(
            [
                'The fields of the check shop.rules: an entry is not a field.',
                'The fields of the guard g: an entry is not a field.',
            ],
            [
                ...Fields::problems(['limit'], 'check shop.rules'),
                ...Fields::problems([['key' => 'settings', 'label' => 'Settings', 'kind' => 'group', 'fields' => ['limit']]], 'guard g'),
            ],
        );
    }

    // Fails without: a check that refuses a kind of KINDS_OF_OPTIONS, a port beside its node, or a plain kind inside a group or rows.
    public function test_a_sound_list_has_no_problem(): void
    {
        $plain = [
            ['key' => 'name', 'label' => 'Name', 'kind' => 'text'],
            ['key' => 'pattern', 'label' => 'Pattern', 'kind' => 'pattern'],
            ['key' => 'node', 'label' => 'Node', 'kind' => 'node'],
            ['key' => 'port', 'label' => 'Port', 'kind' => 'port', 'of' => 'node'],
        ];

        $this->assertSame([], Fields::problems([
            ['key' => 'name', 'label' => 'Name', 'kind' => 'text'],
            ['key' => 'note', 'label' => 'Note', 'kind' => 'long_text', 'help' => 'Said to the reader.'],
            ['key' => 'limit', 'label' => 'Limit', 'kind' => 'number'],
            ['key' => 'strict', 'label' => 'Strict', 'kind' => 'toggle'],
            ['key' => 'lang', 'label' => 'Language', 'kind' => 'choice', 'options' => ['en', 'lt']],
            ['key' => 'group_name', 'label' => 'Group', 'kind' => 'choice', 'options' => ['in_book' => 'In the book', 'forbidden' => 'Forbidden']],
            ['key' => 'phrases', 'label' => 'Phrases', 'kind' => 'list', 'add' => 'Add a phrase'],
            ['key' => 'patterns', 'label' => 'Patterns', 'kind' => 'list', 'of' => 'pattern'],
            ['key' => 'wait', 'label' => 'Wait', 'kind' => 'duration', 'units' => ['hour', 'day'], 'required' => true],
            ['key' => 'pattern', 'label' => 'Pattern', 'kind' => 'pattern'],
            ['key' => 'reviewer', 'label' => 'Reviewer', 'kind' => 'node', 'types' => ['approval'], 'none' => 'Nobody'],
            ['key' => 'port', 'label' => 'Port', 'kind' => 'port', 'of' => 'reviewer'],
            ['key' => 'settings', 'label' => 'Settings', 'kind' => 'group', 'fields' => $plain],
            ['key' => 'rules', 'label' => 'Rules', 'kind' => 'rows', 'fields' => $plain],
        ], 'guard withhold'));
    }

    // Fails without: patterns() reading a pattern field, each item of a list of patterns, and the fields inside a group and rows.
    public function test_patterns_are_found_in_a_list_a_group_and_rows(): void
    {
        $fields = [
            ['key' => 'pattern', 'label' => 'Pattern', 'kind' => 'pattern'],
            ['key' => 'phrases', 'label' => 'Phrases', 'kind' => 'list'],
            ['key' => 'patterns', 'label' => 'Patterns', 'kind' => 'list', 'of' => 'pattern'],
            ['key' => 'settings', 'label' => 'Settings', 'kind' => 'group', 'fields' => [['key' => 'match', 'label' => 'Match', 'kind' => 'pattern']]],
            ['key' => 'rules', 'label' => 'Rules', 'kind' => 'rows', 'fields' => [['key' => 'not_match', 'label' => 'May not match', 'kind' => 'pattern']]],
            ['key' => 'absent', 'label' => 'Absent', 'kind' => 'pattern'],
        ];

        $this->assertSame([
            ['label' => 'Pattern', 'pattern' => '/\d{4}/'],
            ['label' => 'Patterns', 'pattern' => '/a/'],
            ['label' => 'Patterns', 'pattern' => 7],
            ['label' => 'Match', 'pattern' => '/b/'],
            ['label' => 'May not match', 'pattern' => '/c/'],
            ['label' => 'May not match', 'pattern' => '/(d/'],
        ], Fields::patterns($fields, [
            'pattern' => '/\d{4}/',
            'phrases' => ['/not a pattern/'],
            'patterns' => ['/a/', 7],
            'settings' => ['match' => '/b/'],
            'rules' => [['not_match' => '/c/'], 'no row', ['not_match' => '/(d/']],
        ]));
    }
}
