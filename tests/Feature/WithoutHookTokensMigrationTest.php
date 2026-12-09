<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutHookTokensMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A run, a thread's and a queued one, goes as it did on a host that pulled the code and has not migrated. */
class WithoutHookTokensMigrationTest extends TestCase
{
    use HookedFlow;
    use QueuedFlow;
    use RefreshDatabase;
    use WithoutHookTokensMigration;

    public function test_a_host_that_has_not_run_the_hook_tokens_migration_runs_and_queues_as_before()
    {
        $seen = $this->withoutHookTokensMigration(function () {
            $this->decide([
                'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 1]],
                'budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0],
            ]);
            $this->fake($this->answer('Hello.'));
            $plexus = $this->app->make(Plexus::class);
            $ran = $plexus->run('decide', ['text' => 'Hi'], $plexus->thread('decide', 'user-1'), caller: 'ada');

            Queue::fake();
            $queued = $plexus->queue('decide', ['text' => 'Hi'], 'ada');

            return [Schema::hasTable('plexus_hook_tokens'), $ran->status, $queued->status, Run::query()->count()];
        });

        $this->assertSame([false, 'done', 'queued', 2], $seen);
        $this->assertTrue(Schema::hasTable('plexus_hook_tokens'), 'The helper put the table back.');
    }

    public function test_the_hooks_address_without_its_tokens_table_answers_its_fixed_500_and_reports_the_cause()
    {
        Exceptions::fake();
        $token = 'plx_'.str_repeat('a', 40);

        $seen = $this->withoutHookTokensMigration(function () use ($token) {
            // A flow the hooks can reach; no token of it can be made without the table.
            $this->hooked();

            [$status, $content, $cache] = $this->failingByDesign(function () use ($token) {
                $answer = $this->hook('decide', $token);

                return [$answer->getStatusCode(), $answer->getContent(), (string) $answer->headers->get('Cache-Control')];
            });

            // On PostgreSQL failingByDesign has rolled back to its savepoint, so this count proves nothing there; it still bites on SQLite and MariaDB.
            return [$status, $content, $cache, Run::query()->count()];
        });

        $this->assertSame(500, $seen[0]);
        $this->assertSame('{"message":"The run could not be asked for."}', $seen[1]);
        $this->assertStringContainsString('no-store', $seen[2]);
        $this->assertStringNotContainsString($token, $seen[1]);
        $this->assertSame(0, $seen[3]);
        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'plexus_hook_tokens'));
    }
}
