<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Queued\Config;
use NeuroMomentum\Plexus\Tests\TestCase;

class QueuedConfigTest extends TestCase
{
    public function test_each_sub_key_of_queued_is_defaulted_where_it_is_read()
    {
        $read = fn () => [Config::expireMinutes(), Config::timeLimit(), Config::queue()];
        $this->assertSame([15, 240, null], $read());

        config(['plexus.queued' => ['expire_minutes' => 5]]);
        $this->assertSame([5, 240, null], $read());
        config(['plexus.queued' => ['time_limit' => 90]]);
        $this->assertSame([15, 90, null], $read());
        config(['plexus.queued' => ['queue' => 'plexus-runs']]);
        $this->assertSame([15, 240, 'plexus-runs'], $read());
        config(['plexus.queued' => null]);
        $this->assertSame([15, 240, null], $read());
    }

    public function test_the_minutes_and_the_seconds_are_at_least_one_whatever_is_configured()
    {
        foreach ([0, -5, 'soon', '', false] as $value) {
            config(['plexus.queued' => ['expire_minutes' => $value, 'time_limit' => $value]]);

            $this->assertSame([1, 1], [Config::expireMinutes(), Config::timeLimit()], var_export($value, true));
        }
    }

    public function test_runs_have_a_queue_of_their_own_or_the_evaluations()
    {
        config(['plexus.queue.name' => 'plexus']);
        $this->assertSame('plexus', Config::queue());
        config(['plexus.queued' => ['queue' => 'plexus-runs']]);
        $this->assertSame('plexus-runs', Config::queue());
        // PLEXUS_RUNS_QUEUE set and left empty.
        config(['plexus.queued' => ['queue' => '']]);
        $this->assertSame('plexus', Config::queue());
    }

    public function test_the_package_ships_the_three_sub_keys_with_their_defaults()
    {
        $this->assertSame(['expire_minutes' => 15, 'time_limit' => 240, 'queue' => null], config('plexus.queued'));
    }
}
