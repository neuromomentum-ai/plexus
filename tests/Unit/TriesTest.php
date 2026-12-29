<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Database\Eloquent\Collection;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Runs\Tries;
use NeuroMomentum\Plexus\Tests\TestCase;

class TriesTest extends TestCase
{
    /**
     * Failed steps that left by no port, numbered from 1 by id and by place in the run.
     *
     * @return Collection<int, Step>
     */
    private function failed(string ...$nodes): Collection
    {
        return new Collection(array_map(fn (string $node, int $at) => (new Step)->forceFill(
            ['id' => $at + 1, 'sequence' => $at + 1, 'node_id' => $node, 'failure' => 'node', 'port' => null],
        ), $nodes, array_keys($nodes)));
    }

    // Fails without: a row after a failed one of its node counted as one more try
    public function test_rows_of_one_node_that_failed_count_up(): void
    {
        $this->assertSame([1 => 1, 2 => 2, 3 => 3], Tries::numbers($this->failed('a', 'a', 'a'), []));
    }

    // Fails without: the count begun again at another node
    public function test_a_row_of_another_node_between_them_begins_again(): void
    {
        $this->assertSame([1 => 1, 2 => 1, 3 => 1], Tries::numbers($this->failed('a', 'b', 'a'), []));
    }

    // Fails without: the count begun again where the run went on from an ending between two rows
    public function test_an_ending_between_two_rows_begins_again(): void
    {
        $this->assertSame([1 => 1, 2 => 1, 3 => 2], Tries::numbers($this->failed('a', 'a', 'a'), [1]));
    }
}
