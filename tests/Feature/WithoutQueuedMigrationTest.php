<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutQueuedMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Plexus::run() answers as it did on a host that pulled the code and has not migrated. */
class WithoutQueuedMigrationTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;
    use WithoutQueuedMigration;

    public function test_run_does_as_before_on_a_host_that_has_not_run_the_migration()
    {
        $seen = $this->withoutQueuedMigration(function () {
            $this->decide([
                'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 1]],
                'budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0],
            ]);
            $this->fake($this->answer('Hello.'));
            $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'Hi'], null, null, 'ada');

            return [$run->status, $run->exists, Schema::hasColumn('plexus_runs', 'queued_at')];
        });

        $this->assertSame(['done', true, false], $seen);
        $this->assertTrue(Schema::hasColumns('plexus_runs', ['queued_at', 'request_key']), 'The helper put the columns back.');
    }
}
