<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\StartedBy;
use PHPUnit\Framework\TestCase;

final class RunTest extends TestCase
{
    // Fails without: Run::calledBy() answering the origin of a sub-flow start as an int, and null for any other run.
    public function test_only_a_run_a_sub_flow_started_was_called(): void
    {
        $this->assertSame(7, (new Run(['triggered_by' => StartedBy::SUBFLOW, 'origin_run_id' => '7']))->calledBy());
        $this->assertNull((new Run(['triggered_by' => StartedBy::MANUAL, 'origin_run_id' => 7]))->calledBy());
        $this->assertNull((new Run(['triggered_by' => StartedBy::SUBFLOW]))->calledBy());
    }
}
