<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutWaitsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Plexus::run() and plexus:prune do as they did on a host that pulled the code of waiting runs and has not migrated. */
class WithoutWaitsMigrationTest extends TestCase
{
    use RefreshDatabase;
    use WaitingFlow;
    use WithoutWaitsMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    // Fails without: Wait::migrated() before each statement that names resumed_at (Run's scopes, prune's two sweeps)
    public function test_run_and_prune_do_as_before_on_a_host_that_has_not_run_the_waits_migration()
    {
        $this->freezeSecond();

        $seen = $this->withoutWaitsMigration(function () {
            $named = [];
            DB::listen(function (QueryExecuted $query) use (&$named) {
                // An evaluation has a resumed_at of its own: only the runs' is the migration's.
                if (str_contains($query->sql, 'plexus_runs') && str_contains($query->sql, 'resumed_at')) {
                    $named[] = $query->sql;
                }
            });

            $this->decide([
                'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 1]],
                'budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0],
            ]);
            $this->fake($this->answer('Hello.'));
            $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'Hi'], null, null, 'ada');

            $left = Run::create([
                'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'manual',
                'status' => RunStatus::RUNNING, 'input' => ['text' => 'Hi'], 'started_at' => now()->subMinutes(16),
            ]);
            $this->artisan('plexus:prune')->assertExitCode(0);

            return [$run->status, $left->fresh()->status, Schema::hasColumn('plexus_runs', 'resumed_at'), $named];
        });

        $this->assertSame([RunStatus::DONE, RunStatus::FAILED, false, []], $seen);
    }

    // Fails without: Wait::migrated() before Run::scopeAtWork()'s `or resumed_at > ?`, which a null resumed_at leaves out
    public function test_the_fences_count_the_same_runs_with_the_waits_migration_as_without_it_for_a_flow_that_never_waits()
    {
        $this->freezeSecond();
        config(['plexus.abandoned_minutes' => 15, 'plexus.queued.expire_minutes' => 15]);
        $this->decide(['limits' => [
            ['name' => 'day', 'by' => 'caller', 'max' => 10, 'per_hours' => 24],
            ['name' => 'drafts', 'by' => 'thread', 'max' => 3, 'per_hours' => 2160],
        ]]);
        $thread = $this->app->make(Plexus::class)->thread('decide', 'reader-1');
        $ran = fn (string $status, $startedAt, array $more = []) => Run::create($more + [
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'chat',
            'thread_id' => $thread->getKey(), 'caller' => 'ada', 'status' => $status, 'input' => ['text' => 'Hi'], 'started_at' => $startedAt,
        ]);

        // Counted: done, running at work, waiting on the queue within its minutes; by the thread, a done run of two days ago too.
        $ran(RunStatus::DONE, now()->subHour());
        $ran(RunStatus::RUNNING, now()->subMinutes(15)->addSecond());
        $ran(RunStatus::QUEUED, now()->subMinutes(5), ['queued_at' => now()->subMinutes(5)]);
        $ran(RunStatus::DONE, now()->subDays(2));
        // Never counted: running past the edge, expired on the queue, failed, an evaluation's run.
        $ran(RunStatus::RUNNING, now()->subMinutes(15));
        $ran(RunStatus::QUEUED, now()->subMinutes(15), ['queued_at' => now()->subMinutes(15)]);
        $ran(RunStatus::FAILED, now()->subHour());
        $ran(RunStatus::DONE, now()->subHour(), ['triggered_by' => StartedBy::EVALUATION]);

        $used = fn () => array_column($this->app->make(Fences::class)->limits($this->flow, $thread, 'ada', null), 'used', 'name');

        $migrated = $used();
        $without = $this->withoutWaitsMigration($used);

        $this->assertSame(['day' => 3, 'drafts' => 4], $migrated);
        $this->assertSame($migrated, $without);
    }

    // Fails without: Wait::migrated() at a wait (the run would stop on a table that is not there and fail as a database error)
    public function test_a_run_that_reaches_a_wait_on_a_host_that_has_not_migrated_fails_there()
    {
        $run = $this->withoutWaitsMigration(function () {
            $this->waits();

            return $this->app->make(Plexus::class)->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        });

        $this->assertSame(['failed', 'node', Wait::NOT_MIGRATED], [$run->status, $run->failure, $run->error]);
    }

    // Fails without: Wait::migrated() before what inQueue(), expired() and take() ask of resumed_at
    public function test_a_queued_run_is_taken_and_expired_as_before_on_a_host_that_has_not_migrated()
    {
        $seen = $this->withoutWaitsMigration(function () {
            $named = [];
            DB::listen(function (QueryExecuted $query) use (&$named) {
                if (str_contains($query->sql, 'plexus_runs') && str_contains($query->sql, 'resumed_at')) {
                    $named[] = $query->sql;
                }
            });
            $this->decide();
            $this->fake($this->answer('Hello.'));
            $run = $this->queued();
            $late = $this->queued(['started_at' => now()->subMinutes(16)]);

            (new RunQueued($run->getKey(), 270, time()))->handle($this->app->make(QueuedRuns::class));

            return [$run->fresh()->status, $late->expire(), $named];
        });

        $this->assertSame([RunStatus::DONE, true, []], $seen);
    }

    // Fails without: abandon() reading resumed_at as stored, where a host with strict models throws for the missing column
    public function test_a_job_given_up_closes_its_run_as_before_on_a_host_that_has_not_migrated_and_has_strict_models()
    {
        $seen = $this->withoutWaitsMigration(function () {
            $this->decide();
            $queued = $this->queued();
            $taken = $this->queued();
            $taken->take();
            Model::shouldBeStrict();
            try {
                (new RunQueued($queued->getKey(), 270, time()))->failed(null);
                (new RunQueued($taken->getKey(), 270, time()))->failed(null);
            } finally {
                Model::shouldBeStrict(false);
            }

            return [$queued->fresh()->status, $queued->fresh()->error, $taken->fresh()->status, $taken->fresh()->error];
        });

        $this->assertSame([RunStatus::FAILED, Run::ABANDONED, RunStatus::FAILED, Run::ABANDONED], $seen);
    }

    // Fails without: readsAbandoned() reading resumed_at as stored, where a host with strict models throws for the missing column
    public function test_whether_a_run_reads_abandoned_is_said_as_before_on_a_host_that_has_not_migrated_and_has_strict_models()
    {
        $this->freezeSecond();
        $seen = $this->withoutWaitsMigration(function () {
            $this->decide();
            $ran = fn (int $minutes) => Run::query()->findOrFail(Run::create([
                'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'manual',
                'status' => RunStatus::RUNNING, 'input' => ['text' => 'Hi'], 'started_at' => now()->subMinutes($minutes),
            ])->getKey());
            $old = $ran(16);
            $young = $ran(1);
            Model::shouldBeStrict();
            try {
                return [$old->readsAbandoned(), $young->readsAbandoned()];
            } finally {
                Model::shouldBeStrict(false);
            }
        });

        $this->assertSame([true, false], $seen);
    }

    // Fails without: Wait::migrated() before waiting() and answer() read plexus_waits (a database error in their place)
    public function test_on_a_host_that_has_not_migrated_nothing_waits_and_no_wait_is_there_to_answer()
    {
        [$waiting, $answered] = $this->withoutWaitsMigration(function () {
            $plexus = $this->app->make(Plexus::class);
            try {
                $plexus->answer(1, true, 'ada');
                $answered = null;
            } catch (\Throwable $thrown) {
                $answered = $thrown;
            }

            return [$plexus->waiting(), $answered];
        });

        $this->assertTrue($waiting->isEmpty());
        $this->assertInstanceOf(ModelNotFoundException::class, $answered);
    }

    // Fails without: Wait::migrated() before the tick's sweep (a database error said and the tick failed in its place)
    public function test_the_tick_does_as_before_on_a_host_that_has_not_migrated()
    {
        $ticked = $this->withoutWaitsMigration(fn () => [Artisan::call('plexus:schedule'), trim(Artisan::output())]);

        $this->assertSame([0, 'No schedule was due.'], $ticked);
    }

    // Fails without: Wait::migrated() before the budget's subquery on plexus_waits (the database's error in the refusal's place)
    public function test_the_budget_counts_as_before_on_a_host_that_has_not_migrated()
    {
        $this->freezeSecond();

        $refusal = $this->withoutWaitsMigration(function () {
            $this->decide(['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]);
            $run = Run::create([
                'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'api',
                'status' => RunStatus::DONE, 'input' => [], 'started_at' => now(),
            ]);
            $run->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => 1.0, 'started_at' => now()]);

            return $this->app->make(Fences::class)->check($this->flow, $this->version, null, 'ada', null);
        });

        $this->assertSame('budget', $refusal?->reason);
    }

    // Fails without: Wait::migrated() before the dashboard's reads of plexus_waits (the list, a run's waits)
    public function test_the_dashboard_reads_runs_and_what_waits_on_a_host_that_has_not_migrated()
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        $seen = $this->withoutWaitsMigration(function () {
            $this->decide();
            $this->fake($this->answer('Hello.'));
            $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'Hi']);
            $waits = $this->getJson('/plexus/api/waits')->assertOk();
            $read = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk();
            $this->getJson('/plexus/api/runs')->assertOk();

            return [$waits->json('waits'), $waits->json('total'), $waits->json('newest'), $read->json('run.waits'), $read->json('run.late')];
        });

        $this->assertSame([[], 0, null, [], null], $seen);
    }

    // Fails without: Wait::migrated() before resumed_at is put in the select of the runs list and of a trigger's last runs
    public function test_the_runs_selected_for_the_dashboard_name_no_column_a_host_has_not_migrated()
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        $named = $this->withoutWaitsMigration(function () {
            $this->decide();
            $run = $this->queued();
            $named = [];
            DB::listen(function (QueryExecuted $query) use (&$named) {
                if (str_contains($query->sql, 'plexus_runs') && str_contains($query->sql, 'resumed_at')) {
                    $named[] = $query->sql;
                }
            });
            $this->getJson('/plexus/api/runs')->assertOk();
            TriggerResource::runsOf([$run->getKey()]);

            return $named;
        });

        $this->assertSame([], $named);
    }
}
