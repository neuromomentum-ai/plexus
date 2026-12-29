<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Models\Step;
use PHPUnit\Framework\TestCase;

class StepTest extends TestCase
{
    // Fails without: the cost of steps together, null where no step holds a price and not zero.
    public function test_steps_with_no_priced_call_cost_nothing_known(): void
    {
        $this->assertNull(Step::costOf([]));
        $this->assertSame(0.0, Step::costOf([0.0]));
        $this->assertSame(0.1 + 0.2, Step::costOf([0.1, 0.2]));
    }
}
