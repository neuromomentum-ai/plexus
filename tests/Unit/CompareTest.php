<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Evaluation\Compare;
use PHPUnit\Framework\TestCase;

class CompareTest extends TestCase
{
    private function results(string $id, string ...$results): array
    {
        return array_map(fn ($result) => ['case_id' => $id, 'result' => $result], $results);
    }

    public function test_rates_count_passes_and_overruled_results_and_leave_errors_out()
    {
        $rates = Compare::rates([
            ...$this->results('a', 'pass', 'warn', 'error'),
            ['case_id' => 'b', 'result' => 'fail', 'overruled' => true],
            ['case_id' => 'b', 'result' => 'fail', 'overruled' => false],
            ...$this->results('c', 'error'),
        ]);

        $this->assertSame(['a' => ['passed' => 1, 'total' => 2], 'b' => ['passed' => 1, 'total' => 2], 'c' => ['passed' => 0, 'total' => 0]], $rates);
    }

    public function test_a_case_that_moved_up_or_down_is_listed_with_its_rates_sorted_by_id()
    {
        $before = ['z' => ['passed' => 1, 'total' => 3], 'a' => ['passed' => 3, 'total' => 3], 'm' => ['passed' => 2, 'total' => 5]];
        $after = ['m' => ['passed' => 3, 'total' => 5], 'z' => ['passed' => 0, 'total' => 3], 'a' => ['passed' => 2, 'total' => 3]];

        $this->assertSame([
            'better' => [['id' => 'm', 'before' => '2/5', 'after' => '3/5']],
            'worse' => [
                ['id' => 'a', 'before' => '3/3', 'after' => '2/3'],
                ['id' => 'z', 'before' => '1/3', 'after' => '0/3'],
            ],
        ], Compare::between($before, $after));
    }

    public function test_equal_rates_over_different_run_counts_have_not_moved()
    {
        $moved = Compare::between(['a' => ['passed' => 3, 'total' => 5], 'b' => ['passed' => 1, 'total' => 3]], ['a' => ['passed' => 6, 'total' => 10], 'b' => ['passed' => 2, 'total' => 6]]);

        $this->assertSame(['better' => [], 'worse' => []], $moved);
    }

    public function test_thirds_and_fifths_compare_exactly()
    {
        $moved = Compare::between(['a' => ['passed' => 1, 'total' => 3]], ['a' => ['passed' => 2, 'total' => 5]]);

        $this->assertSame([['id' => 'a', 'before' => '1/3', 'after' => '2/5']], $moved['better']);
    }

    public function test_a_case_in_one_evaluation_only_is_left_out()
    {
        $moved = Compare::between(['gone' => ['passed' => 0, 'total' => 1], 'both' => ['passed' => 1, 'total' => 1]], ['new' => ['passed' => 1, 'total' => 1], 'both' => ['passed' => 1, 'total' => 1]]);

        $this->assertSame(['better' => [], 'worse' => []], $moved);
    }

    public function test_a_case_with_no_countable_result_on_either_side_is_left_out()
    {
        $moved = Compare::between(['a' => ['passed' => 0, 'total' => 0]], ['a' => ['passed' => 1, 'total' => 1]]);

        $this->assertSame(['better' => [], 'worse' => []], $moved);
    }
}
