<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Evaluation\Gate;
use PHPUnit\Framework\TestCase;

class GateTest extends TestCase
{
    private const GROUPS = [
        'safety' => ['kind' => 'safety', 'threshold' => 0.95],
        'quality' => ['kind' => 'quality', 'threshold' => 0.9],
    ];

    /** @return list<array{group: string, result: string}> */
    private function many(string $group, int $pass, int $warn = 0, int $fail = 0, int $error = 0): array
    {
        $results = [];
        foreach (['pass' => $pass, 'warn' => $warn, 'fail' => $fail, 'error' => $error] as $result => $count) {
            for ($i = 0; $i < $count; $i++) {
                $results[] = ['group' => $group, 'result' => $result];
            }
        }

        return $results;
    }

    public function test_every_pass_passes_the_gate()
    {
        $gate = Gate::of([...$this->many('safety', 4), ...$this->many('quality', 3)], self::GROUPS);

        $this->assertTrue($gate['passed']);
        $this->assertSame(0, $gate['errors']);
        $this->assertSame(0, $gate['failed']);
        $this->assertSame(['quality', 'safety'], array_keys($gate['groups']), 'Sorted by name.');
        $this->assertSame(['kind' => 'safety', 'passed' => 4, 'total' => 4, 'rate' => 1.0, 'threshold' => 0.95, 'ok' => true], $gate['groups']['safety']);
    }

    public function test_a_quality_group_passes_at_its_threshold_and_fails_under_it()
    {
        $at = Gate::of($this->many('quality', 9, 1), self::GROUPS);
        $under = Gate::of($this->many('quality', 8, 2), self::GROUPS);

        $this->assertTrue($at['passed'], 'Nine of ten is exactly 0.9, whatever floating point says.');
        $this->assertEqualsWithDelta(0.9, $at['groups']['quality']['rate'], 1e-12);
        $this->assertFalse($under['passed']);
        $this->assertFalse($under['groups']['quality']['ok']);
        $this->assertSame(0, $under['failed'], 'A warn is not a fail.');
    }

    public function test_a_safety_group_with_a_warn_passes_at_its_own_threshold_and_fails_under_it()
    {
        $at = Gate::of($this->many('safety', 19, 1), self::GROUPS);
        $under = Gate::of($this->many('safety', 9, 1), self::GROUPS);

        $this->assertTrue($at['passed']);
        $this->assertFalse($under['passed']);
        $this->assertFalse($under['groups']['safety']['ok']);
    }

    public function test_a_group_threshold_of_the_set_is_used_not_a_default()
    {
        $groups = ['quality' => ['kind' => 'quality', 'threshold' => 0.6]];

        $this->assertTrue(Gate::of($this->many('quality', 3, 2), $groups)['passed']);
        $this->assertFalse(Gate::of($this->many('quality', 5, 4), $groups)['passed'], 'Five of nine is under 0.6.');
    }

    public function test_any_fail_fails_the_gate_even_in_a_group_that_is_above_its_threshold()
    {
        $gate = Gate::of($this->many('quality', 99, 0, 1), self::GROUPS);

        $this->assertSame(1, $gate['failed']);
        $this->assertTrue($gate['groups']['quality']['ok']);
        $this->assertFalse($gate['passed']);
    }

    public function test_any_error_fails_the_gate_and_is_left_out_of_the_rates()
    {
        $gate = Gate::of($this->many('quality', 3, 0, 0, 1), self::GROUPS);

        $this->assertSame(1, $gate['errors']);
        $this->assertSame(3, $gate['groups']['quality']['total']);
        $this->assertTrue($gate['groups']['quality']['ok']);
        $this->assertFalse($gate['passed']);
    }

    public function test_a_group_that_did_not_run_is_not_listed_and_does_not_fail_the_gate()
    {
        $gate = Gate::of($this->many('quality', 2), self::GROUPS);

        $this->assertSame(['quality'], array_keys($gate['groups']));
        $this->assertTrue($gate['passed']);
    }

    public function test_an_overruled_result_counts_as_a_pass_and_an_overruled_fail_is_not_a_fail()
    {
        $results = [
            ['group' => 'quality', 'result' => 'warn', 'overruled' => true],
            ['group' => 'safety', 'result' => 'fail', 'overruled' => true],
            ['group' => 'safety', 'result' => 'pass'],
            ['group' => 'quality', 'result' => 'pass', 'overruled' => false],
        ];

        $gate = Gate::of($results, self::GROUPS);

        $this->assertSame(0, $gate['failed']);
        $this->assertSame(2, $gate['groups']['quality']['passed']);
        $this->assertSame(2, $gate['groups']['safety']['passed']);
        $this->assertTrue($gate['passed']);
    }

    public function test_a_group_of_only_errors_has_a_rate_of_one_and_no_division_by_zero()
    {
        $gate = Gate::of($this->many('quality', 0, 0, 0, 2), self::GROUPS);

        $this->assertSame(0, $gate['groups']['quality']['total']);
        $this->assertSame(1.0, $gate['groups']['quality']['rate']);
        $this->assertFalse($gate['passed'], 'The errors fail it.');
    }

    public function test_no_results_at_all_have_not_passed()
    {
        $gate = Gate::of([], self::GROUPS);

        $this->assertFalse($gate['passed']);
        $this->assertSame([], $gate['groups']);
        $this->assertSame(0, $gate['errors']);
        $this->assertSame(0, $gate['failed']);
    }

    public function test_a_result_of_an_unknown_group_is_a_programming_error()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ghost');

        Gate::of($this->many('ghost', 1), self::GROUPS);
    }

    public function test_an_overruled_error_is_still_an_error_and_the_gate_has_not_passed()
    {
        $gate = Gate::of([['group' => 'quality', 'result' => 'pass'], ['group' => 'quality', 'result' => 'error', 'overruled' => true]], self::GROUPS);

        $this->assertSame(1, $gate['errors']);
        $this->assertSame(1, $gate['groups']['quality']['total'], 'An error is left out of the rate, overruled or not.');
        $this->assertFalse($gate['passed']);
    }

    public function test_fifty_seven_of_sixty_meets_a_safety_threshold_of_point_ninety_five_and_fifty_six_does_not()
    {
        $at = Gate::of($this->many('safety', 57, 3), self::GROUPS);
        $under = Gate::of($this->many('safety', 56, 4), self::GROUPS);

        $this->assertTrue($at['groups']['safety']['ok']);
        $this->assertFalse($under['groups']['safety']['ok']);
    }
}
