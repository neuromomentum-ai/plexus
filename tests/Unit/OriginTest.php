<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\Origin;
use PHPUnit\Framework\TestCase;

final class OriginTest extends TestCase
{
    // Fails without: Origin::of() reading a run nothing started as depth 0 in a chain of its own id.
    public function test_the_origin_of_a_run_nothing_started_is_its_own_id_at_depth_zero(): void
    {
        $origin = Origin::of(new Run(['id' => 4]));

        $this->assertSame([4, 0, 4], [$origin->run, $origin->depth, $origin->chain]);
        $this->assertSame(1, $origin->next());
    }

    // Fails without: Origin::of() reading origin_depth and chain_run_id, and columns() one deeper in the same chain.
    public function test_the_origin_of_a_run_in_a_chain_keeps_its_depth_and_its_chain(): void
    {
        $origin = Origin::of(new Run(['id' => 9, 'origin_depth' => 2, 'chain_run_id' => 7]));

        $this->assertSame([9, 2, 7], [$origin->run, $origin->depth, $origin->chain]);
        $this->assertSame(['origin_run_id' => 9, 'origin_depth' => 3, 'chain_run_id' => 7], $origin->columns());
    }

    // Fails without: the integer casts in Origin::of(): a database may answer a column as a string.
    public function test_attributes_that_are_strings_give_integers(): void
    {
        $origin = Origin::of(new Run(['id' => '9', 'origin_depth' => '2', 'chain_run_id' => '7']));

        $this->assertSame([9, 2, 7], [$origin->run, $origin->depth, $origin->chain]);
        $this->assertSame(['origin_run_id' => 9, 'origin_depth' => 3, 'chain_run_id' => 7], $origin->columns());
    }
}
