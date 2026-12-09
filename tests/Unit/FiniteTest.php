<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Dashboard\Finite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FiniteTest extends TestCase
{
    /** @return array<string, array{mixed}> */
    public static function fine(): array
    {
        return [
            'null' => [null],
            'a string' => ['INF'],
            'a bool' => [true],
            'an int' => [PHP_INT_MAX],
            'a float' => [1.5],
            'the largest float' => [PHP_FLOAT_MAX],
            'an empty array' => [[]],
            'nested arrays' => [['a' => [1, 2.5, ['b' => null, 'c' => 'x']]]],
        ];
    }

    #[DataProvider('fine')]
    public function test_it_holds_what_has_no_float_that_is_not_finite(mixed $value): void
    {
        $this->assertTrue(Finite::holds($value));
    }

    /** @return array<string, array{mixed}> */
    public static function not(): array
    {
        return [
            'INF' => [INF],
            '-INF' => [-INF],
            'NAN' => [NAN],
            'in a list' => [[1, INF]],
            'deep in an object' => [['a' => ['b' => [['c' => ['d' => -INF]]]]]],
            'NAN beside fine values' => [['x' => 'y', 'z' => [1, 2, [NAN]]]],
        ];
    }

    #[DataProvider('not')]
    public function test_it_does_not_hold_one_that_is_not_finite_however_deep(mixed $value): void
    {
        $this->assertFalse(Finite::holds($value));
    }
}
