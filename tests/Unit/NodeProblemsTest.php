<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Graph\NodeProblems;
use PHPUnit\Framework\TestCase;

class NodeProblemsTest extends TestCase
{
    // Fails without: NodeProblems::lines()
    public function test_lines_say_each_problem_after_its_node(): void
    {
        $this->assertSame(['a: x', 'a: y', '7: z'], NodeProblems::lines(['a' => ['x', 'y'], 7 => ['z']]));
        $this->assertSame([], NodeProblems::lines([]));
    }

    // Fails without: NodeProblems::merged()
    public function test_merged_puts_each_nodes_new_problems_after_its_own_and_a_new_node_last(): void
    {
        $this->assertSame(['a' => ['x', 'z'], 'b' => ['y']], NodeProblems::merged(['a' => ['x']], ['b' => ['y'], 'a' => ['z']]));
        $this->assertSame([1 => ['p']], NodeProblems::merged([], ['1' => ['p']]));
    }
}
