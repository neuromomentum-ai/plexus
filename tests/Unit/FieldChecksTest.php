<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\FieldChecks;
use NeuroMomentum\Plexus\Guards;
use NeuroMomentum\Plexus\Nodes\GuardNode;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use PHPUnit\Framework\TestCase;

class FieldChecksTest extends TestCase
{
    private function registry(): Registry
    {
        $registry = new Registry;
        $registry->node(new GuardNode($registry));
        $registry->guard('withhold', Guards::withhold(...), ['pattern', 'fallback'], null, Guards::withholdProblems(...), Guards::WITHHOLD_FIELDS);
        $registry->guard('mask', fn (string $text) => $text, ['fallback'], null, null, [
            ['key' => 'pattern', 'label' => 'Pattern', 'kind' => 'pattern'],
            ['key' => 'fallback', 'label' => 'Fallback', 'kind' => 'text'],
        ]);
        $registry->node(new class extends Node
        {
            public function type(): string
            {
                return 'redact';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function form(): array
            {
                return [
                    ['key' => 'match', 'label' => 'Match', 'kind' => 'pattern'],
                    ['key' => 'more', 'label' => 'More', 'kind' => 'group', 'fields' => [['key' => 'inner', 'label' => 'Inner', 'kind' => 'pattern']]],
                    ['key' => 'rules', 'label' => 'Rules', 'kind' => 'rows', 'fields' => [['key' => 'rule', 'label' => 'Rule', 'kind' => 'pattern']]],
                ];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });

        return $registry;
    }

    // Fails without: FieldChecks asking a guard's validator, and not compiling its fields' patterns beside it
    public function test_a_guard_with_a_validator_says_its_own_sentence_once(): void
    {
        $nodes = [['id' => 'g', 'type' => 'guard', 'config' => ['use' => 'withhold', 'pattern' => '/(/', 'fallback' => 'x']]];

        $this->assertSame(['g' => ['the withhold pattern does not compile']], FieldChecks::problems($nodes, $this->registry()));
    }

    // Fails without: FieldChecks compiling the patterns of a guard's fields where the guard has no validator
    public function test_a_guard_with_fields_and_no_validator_says_its_pattern_does_not_compile(): void
    {
        $nodes = [['id' => 'g', 'type' => 'guard', 'config' => ['use' => 'mask', 'pattern' => '/(/']]];

        $this->assertSame(['g' => ['Pattern does not compile']], FieldChecks::problems($nodes, $this->registry()));
    }

    // Fails without: FieldChecks reading each pattern of a node type's form, in a group and in rows too
    public function test_a_types_patterns_are_compiled_at_the_top_in_a_group_and_in_rows(): void
    {
        $nodes = [['id' => 'r', 'type' => 'redact', 'config' => [
            'match' => '/(/',
            'more' => ['inner' => '/[/'],
            'rules' => [['rule' => '/a/'], ['rule' => '/)/']],
        ]]];

        $this->assertSame(['r' => ['Match does not compile', 'Inner does not compile', 'Rule does not compile']], FieldChecks::problems($nodes, $this->registry()));
    }

    // Fails without: FieldChecks saying only a pattern that fails to compile, and leaving an empty or no-string one alone
    public function test_a_pattern_that_compiles_an_empty_one_and_one_that_is_no_string_give_nothing(): void
    {
        $nodes = [
            ['id' => 'r', 'type' => 'redact', 'config' => ['match' => '/\d{4}/', 'more' => ['inner' => ''], 'rules' => [['rule' => 5]]]],
            ['id' => 'g', 'type' => 'guard', 'config' => ['use' => 'withhold', 'pattern' => '/\d+ EUR/', 'fallback' => 'x']],
        ];

        $this->assertSame([], FieldChecks::problems($nodes, $this->registry()));
    }
}
