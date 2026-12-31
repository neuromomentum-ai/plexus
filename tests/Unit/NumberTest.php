<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Support\Number;
use PHPUnit\Framework\TestCase;

class NumberTest extends TestCase
{
    // Fails without: an int, a finite float and a numeric string read as a number, and anything else as none.
    public function test_a_finite_number_or_its_text_is_read_as_a_number(): void
    {
        $this->assertSame(3, Number::finite(3));
        $this->assertSame(2.5, Number::finite(2.5));
        $this->assertSame(4, Number::finite('4'));
        $this->assertSame(1.5, Number::finite('1.5'));

        foreach (['abc', '', '1e999', INF, NAN, true, null, []] as $value) {
            $this->assertNull(Number::finite($value), var_export($value, true));
        }
    }
}
