<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Exceptions\LockNotTaken;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A firing while another process holds the lock of the flow that listens. */
class FiringSessionsTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;
    use TwoSessions;

    /** The seconds that the save of an order takes while another process holds the lock of the flow that listens. */
    private function secondsOfASaveWhileTheLockIsHeld(string $driver): float
    {
        Queue::fake();
        $flow = $this->listening();
        $flow->update(['settings' => $flow->settings + ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 5, 'per_hours' => 1]]]]);
        [$process, $pipes, $first] = $this->startProcess('another-holder.php', $driver, Lock::name('flow.'.$flow->getKey()), '4');
        try {
            $this->assertSame('locked 1', $first, 'The other process: '.$this->processErrors($pipes));
            Exceptions::fake();

            $started = microtime(true);
            $order = Order::create(['status' => 'open', 'total' => 1]);
            $elapsed = microtime(true) - $started;
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertTrue($order->exists);
        $this->assertSame('queued', Run::sole()->status);
        $this->assertSame([$driver === 'pgsql' ? QueryException::class : LockNotTaken::class], array_map(fn (\Throwable $fault) => $fault::class, Exceptions::reported()));

        return $elapsed;
    }

    // Fails without: ask() admitting a firing's run within Lock::within(), whose second hold() waits at most
    public function test_a_save_waits_one_second_at_most_for_the_flows_lock_and_its_run_is_there(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $this->markTestSkipped('SQLite holds no lock by name.');
        }

        $elapsed = $this->secondsOfASaveWhileTheLockIsHeld($driver);

        $this->assertGreaterThanOrEqual(1.0, $elapsed, 'The save did not wait for the name.');
        $this->assertLessThan(2.5, $elapsed, 'The save waited for the holder.');
    }

    // Fails without: takeAdvisory() leaving a shorter lock_timeout of the host's as it is
    public function test_a_hosts_own_shorter_timeout_on_postgresql_is_kept(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('lock_timeout is PostgreSQL\'s.');
        }
        DB::statement("set lock_timeout = '200ms'");

        $this->assertLessThan(0.9, $this->secondsOfASaveWhileTheLockIsHeld('pgsql'));
    }
}
