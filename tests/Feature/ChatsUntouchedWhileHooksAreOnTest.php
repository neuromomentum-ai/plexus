<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\Support\TellsChatStatementsApart;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * The pin of ChatsUntouchedByHooksTest again, with `plexus.hooks.path` named so that the route exists while a chat runs:
 * a later change that made a chat touch the tokens' table only when hooks are on would pass the first and fail this.
 */
class ChatsUntouchedWhileHooksAreOnTest extends TestCase
{
    use HookedFlow;
    use RefreshDatabase;
    use TellsChatStatementsApart;

    // Fails without: a chat turn with the hooks' route on that names only these nine tables, asks the schema once each whether plexus_waits and plexus_halts are there, sums its budget in two statements and leaves its row and its version as before
    public function test_a_threads_run_names_these_tables_and_leaves_this_row()
    {
        $this->assertTrue(collect(Route::getRoutes()->getRoutes())->contains(fn ($route) => str_starts_with($route->uri(), 'hooks/')), 'The hooks route exists.');
        $this->decide([
            'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 1]],
            'budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0],
        ]);
        $this->fake($this->answer('Hello.'));
        $plexus = $this->app->make(Plexus::class);
        $hash = $this->version->fresh()->hash;

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $thread = $plexus->thread('decide', 'user-1');
        $run = $plexus->run('decide', ['text' => 'Hi'], $thread, caller: 'ada');

        [$held, $names, $budget] = $this->apart($statements);
        // plexus_options: the settings set in the dashboard, read once per request. plexus_catalog_models: the models
        // set there with their prices, read once per request. plexus_listeners: who listens to the flow, asked as the
        // run ends. Every other statement names only these nine tables.
        $this->assertSame(['plexus_catalog_models', 'plexus_flows', 'plexus_listeners', 'plexus_messages', 'plexus_options', 'plexus_runs', 'plexus_steps', 'plexus_threads', 'plexus_versions'], $names);
        // plexus_waits and plexus_halts: exactly one statement names each, the budget's apart, and it is the schema's
        // question whether the table is there (the limit counts by resumed_at, and the budget reads the runs that went
        // on, only then), never a read or a write of the table.
        $this->assertOnlyAskedOfTheSchema($held);
        // The budget's sum of its steps, one statement for the day and one for the month, which may name the two in its
        // subquery of the runs taken on after a wait or as they went on.
        $this->assertCount(2, $budget);
        $fresh = $run->fresh();
        $this->assertSame(['done', 'chat', 'ada', null, null], [$fresh->status, $fresh->triggered_by, $fresh->caller, $fresh->queued_at, $fresh->request_key]);
        $this->assertSame($thread->getKey(), $fresh->thread_id);
        $this->assertSame(2, $thread->messages()->count());
        $this->assertSame($hash, $this->version->fresh()->hash);

        // The next request: the cache remembers the tables seen, so a second turn asks the schema nothing, and names
        // plexus_waits and plexus_halts only in the budget's two sums.
        $this->app->forgetScopedInstances();
        $statements = [];
        $this->fake($this->answer('Hello again.'));
        $plexus->run('decide', ['text' => 'Hi again'], $thread, caller: 'ada');
        [$held, , $budget] = $this->apart($statements);
        $this->assertSame(['plexus_waits' => [], 'plexus_halts' => []], $held);
        $this->assertCount(2, $budget);
    }
}
