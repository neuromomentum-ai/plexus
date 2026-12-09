<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Support\PositiveInt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** One rule reads a whole-number option: an int, a string of digits, or a whole float above zero. */
class PositiveIntTest extends TestCase
{
    public static function values(): array
    {
        return [
            'an int' => [15, 15],
            'a string of digits' => ['15', 15],
            'digits with spaces around' => [' 15 ', 15],
            'a whole float' => [15.0, 15],
            'the float one' => [1.0, 1],
            'a large whole float' => [4503599627370496.0, 4503599627370496],
            'a fraction' => [15.5, null],
            'float zero' => [0.0, null],
            'negative float zero' => [-0.0, null],
            'a negative float' => [-1.0, null],
            'NAN' => [NAN, null],
            'INF' => [INF, null],
            '-INF' => [-INF, null],
            'a float beyond an int' => [1e30, null],
            'the float 2^63' => [9.2233720368547758E18, null],
            'a string with a point' => ['15.0', null],
            'a string with an exponent' => ['1e3', null],
            'an empty string' => ['', null],
            'int zero' => [0, null],
            'a negative int' => [-5, null],
            'true' => [true, null],
            'null' => [null, null],
            'an array' => [[], null],
        ];
    }

    #[DataProvider('values')]
    public function test_a_value_is_a_positive_whole_number_or_null(mixed $value, ?int $expected)
    {
        $this->assertSame($expected, PositiveInt::of($value));
    }
}
