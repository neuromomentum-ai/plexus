<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutHaltsMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutWaitsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A run fails, and plexus:prune does its work, on a host that has not run the migration of the kept states. */
class WithoutHaltsMigrationTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;
    use WithoutHaltsMigration;
    use WithoutWaitsMigration;

    // Fails without: Halt::migrated() asked before Prune deletes from plexus_halts
    public function test_pruning_deletes_an_old_run_and_reports_nothing()
    {
        Exceptions::fake();
        config(['plexus.retention_days' => 30]);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        $left = $this->withoutHaltsMigration(function () use ($version) {
            Run::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual', 'status' => 'failed', 'input' => [], 'started_at' => now()->subDays(31)]);

            $this->artisan('plexus:prune')->expectsOutput('Deleted 1 run(s) with their steps.')->assertExitCode(0);

            return Run::query()->count();
        });

        $this->assertSame(0, $left);
        Exceptions::assertNothingReported();
    }

    // Fails without: the runs of a chunk deleted by their list, in one commit, where no run can be sent on
    public function test_pruning_deletes_a_chunk_of_runs_with_one_statement()
    {
        config(['plexus.retention_days' => 30]);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        $deletes = $this->withoutHaltsMigration(function () use ($version) {
            foreach (range(1, 3) as $ignored) {
                Run::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual', 'status' => 'failed', 'input' => [], 'started_at' => now()->subDays(31)]);
            }
            $deletes = [];
            DB::listen(function ($query) use (&$deletes) {
                if (preg_match('/^delete from .plexus_runs./', $query->sql) === 1 && $query->bindings !== []) {
                    $deletes[] = count($query->bindings);
                }
            });

            $this->artisan('plexus:prune')->expectsOutput('Deleted 3 run(s) with their steps.')->assertExitCode(0);

            return $deletes;
        });

        $this->assertSame([3], $deletes);
    }

    // Fails without: no transaction where no run can be sent on, which on SQLite would begin with a read
    public function test_pruning_runs_begins_no_transaction()
    {
        config(['plexus.retention_days' => 30]);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        $begun = $this->withoutHaltsMigration(function () use ($version) {
            Run::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual', 'status' => 'failed', 'input' => [], 'started_at' => now()->subDays(31)]);
            $begun = 0;
            Event::listen(TransactionBeginning::class, function () use (&$begun) {
                $begun++;
            });

            $this->artisan('plexus:prune')->expectsOutput('Deleted 1 run(s) with their steps.')->assertExitCode(0);

            return $begun;
        });

        $this->assertSame(0, $begun);
    }

    // Fails without: Halt::migrated() asked before a failed ending writes its row
    public function test_a_run_fails_as_before_and_nothing_is_reported()
    {
        Exceptions::fake();
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->app->instance(Caller::class, new FakeCaller);

        $run = $this->withoutHaltsMigration(fn () => $this->app->make(Interpreter::class)->run($version, ['text' => 'hi']));

        $this->assertSame('failed', $run->status);
        Exceptions::assertNothingReported();
    }

    // Fails without: Halt::migrated() asked before a stop writes its row
    public function test_a_stop_passes_as_before()
    {
        Exceptions::fake();
        config(['plexus.queue.connection' => 'database']);
        $this->later();
        $run = $this->app->make(Plexus::class)->run('later', []);

        $stopped = $this->withoutHaltsMigration(fn () => $this->app->make(Plexus::class)->stop($run, 'bob'));

        $this->assertSame(['failed', 'stopped'], [$stopped->status, $stopped->failure]);
        Exceptions::assertNothingReported();
    }

    // Fails without: Halt::migrated() answering no where Wait::migrated() does
    public function test_no_state_is_kept_on_a_host_without_the_waits_migration()
    {
        $this->assertTrue(Halt::migrated());

        $this->assertFalse($this->withoutWaitsMigration(fn () => Halt::migrated()));
    }

    // Fails without: Halt::migrated() asked before the kept states are read
    public function test_no_run_is_said_to_go_on_or_not()
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->app->instance(Caller::class, new FakeCaller);

        $said = $this->withoutHaltsMigration(function () use ($version) {
            $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'hi']);

            return $this->app->make(HaltedRuns::class)->verdicts(collect([$run]));
        });

        $this->assertSame([], $said);
    }

    // Fails without: Halt::migrated() asked before the runs' answers read the kept states.
    public function test_the_runs_answers_offer_nothing_and_name_no_table()
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        foreach (['viewPlexus', 'runPlexus'] as $ability) {
            Gate::define($ability, fn (?Authenticatable $user) => true);
        }
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->app->instance(Caller::class, new FakeCaller);

        $this->withoutHaltsMigration(function () use ($version) {
            $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'hi']);
            Halt::migrated();
            $statements = [];
            DB::listen(function ($query) use (&$statements) {
                $statements[] = $query->sql;
            });

            $row = $this->getJson('/plexus/api/runs')->assertOk()->json('runs.0');
            $read = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk();

            $this->assertSame([null, false], [$row['go_on'], $row['went_on']]);
            $this->assertSame([null, false, [], false], [$read->json('run.go_on'), $read->json('run.went_on'), $read->json('run.halts'), $read->json('can.goOn')]);
            $this->assertSame([false], array_values(array_unique(array_column($read->json('run.steps'), 'undone'))));
            $this->assertSame([], array_values(array_filter($statements, fn (string $sql) => str_contains($sql, 'plexus_halts'))));
        });
    }
}
