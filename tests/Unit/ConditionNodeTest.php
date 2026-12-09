<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\ConditionNode;
use PHPUnit\Framework\TestCase;

class ConditionNodeTest extends TestCase
{
    private function port(array $cases, array $input): string
    {
        return (new ConditionNode)->run(['cases' => $cases], new RunContext($input))->port;
    }

    public function test_equals_holds_for_the_same_scalar_only()
    {
        $cases = [['port' => 'yes', 'path' => 'input.a', 'equals' => 'x']];

        $this->assertSame('yes', $this->port($cases, ['a' => 'x']));
        $this->assertSame('else', $this->port($cases, ['a' => 'y']));
        $this->assertSame('else', $this->port($cases, ['a' => ['x']]));
    }

    public function test_in_holds_for_a_listed_value()
    {
        $cases = [['port' => 'yes', 'path' => 'input.a', 'in' => ['x', 3]]];

        $this->assertSame('yes', $this->port($cases, ['a' => 3]));
        $this->assertSame('else', $this->port($cases, ['a' => 4]));
    }

    public function test_matches_holds_for_a_scalar_the_regex_finds()
    {
        $cases = [['port' => 'yes', 'path' => 'input.a', 'matches' => '/^\d+$/']];

        $this->assertSame('yes', $this->port($cases, ['a' => '123']));
        $this->assertSame('else', $this->port($cases, ['a' => '12a']));
        $this->assertSame('else', $this->port($cases, ['a' => ['1']]));
    }

    public function test_exists_tells_a_value_from_none()
    {
        $present = [['port' => 'has', 'path' => 'input.a', 'exists' => true]];
        $absent = [['port' => 'none', 'path' => 'input.a', 'exists' => false]];

        $this->assertSame('has', $this->port($present, ['a' => 0]));
        $this->assertSame('else', $this->port($present, []));
        $this->assertSame('none', $this->port($absent, []));
        $this->assertSame('else', $this->port($absent, ['a' => '']));
    }

    public function test_a_missing_path_takes_else_for_every_operator_but_exists_false()
    {
        $cases = [
            ['port' => 'a', 'path' => 'input.gone', 'equals' => ''],
            ['port' => 'b', 'path' => 'input.gone', 'in' => ['']],
            ['port' => 'c', 'path' => 'input.gone', 'matches' => '/^$/'],
        ];

        $this->assertSame('else', $this->port($cases, []));
    }

    public function test_the_first_case_that_holds_wins_and_the_ports_end_with_else()
    {
        $cases = [
            ['port' => 'one', 'path' => 'input.a', 'exists' => true],
            ['port' => 'two', 'path' => 'input.a', 'exists' => true],
        ];

        $this->assertSame('one', $this->port($cases, ['a' => 1]));
        $this->assertSame(['one', 'two', 'else'], (new ConditionNode)->ports(['cases' => $cases]));
    }

    public function test_every_problem_is_reported()
    {
        $node = new ConditionNode;
        $ok = ['port' => 'p', 'path' => 'input.a', 'exists' => true];

        $this->assertSame([], $node->problems(['cases' => [$ok]]));
        $this->assertCount(1, $node->problems([]));
        $this->assertCount(1, $node->problems(['cases' => []]));
        $this->assertCount(1, $node->problems(['cases' => [['path' => 'a', 'exists' => true]]]));
        $this->assertCount(1, $node->problems(['cases' => [['port' => 'p', 'exists' => true]]]));
        $this->assertCount(1, $node->problems(['cases' => [['port' => 'p', 'path' => 'a']]]));
        $this->assertCount(1, $node->problems(['cases' => [['port' => 'p', 'path' => 'a', 'exists' => true, 'equals' => 1]]]));
        $this->assertCount(1, $node->problems(['cases' => [['port' => 'p', 'path' => 'a', 'matches' => '/(/']]]));
        $this->assertCount(1, $node->problems(['cases' => [['port' => 'else', 'path' => 'a', 'exists' => true]]]));
    }

    public function test_a_regex_that_does_not_compile_does_not_hold_at_run_time()
    {
        $cases = [
            ['port' => 'bad', 'path' => 'input.a', 'matches' => '/(/'],
            ['port' => 'next', 'path' => 'input.a', 'exists' => true],
        ];

        $this->assertSame('next', $this->port($cases, ['a' => 'x']));
        $this->assertSame('else', $this->port([$cases[0]], ['a' => 'x']));
    }
}
