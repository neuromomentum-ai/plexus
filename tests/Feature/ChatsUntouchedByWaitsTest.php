<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * A chat turn of a flow with no fences, on a host that has run the waits' migration, sends what it sent before waits
 * were built: no statement names the table plexus_waits or a run's resumed_at.
 */
class ChatsUntouchedByWaitsTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;

    // Fails without: Wait::migrated() and resumed_at asked only by the rate's count (Fences::counted(), for a flow with limits)
    public function test_a_turn_of_a_flow_without_fences_names_no_wait()
    {
        $this->decide();
        $this->fake($this->answer('Hello.'));
        $plexus = $this->app->make(Plexus::class);

        $named = [];
        DB::listen(function ($query) use (&$named) {
            if (str_contains($query->sql, 'plexus_waits') || str_contains($query->sql, 'resumed_at')) {
                $named[] = $query->sql;
            }
        });

        $thread = $plexus->thread('decide', 'reader-1');
        $run = $plexus->run('decide', ['text' => 'Hi'], $thread, caller: 'ada');

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame([], $named);
    }
}
