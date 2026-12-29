<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\Support\TellsChatStatementsApart;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * A pin that a host's chats, run through Plexus::thread() and Plexus::run(), meet nothing of the webhook.
 */
class ChatsUntouchedByHooksTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;
    use TakesInput;
    use TellsChatStatementsApart;

    // Fails without: a chat turn that names only these nine tables, asks the schema once each whether plexus_waits and plexus_halts are there, sums its budget in two statements and leaves its row and its version as before
    public function test_a_threads_run_names_these_tables_and_leaves_this_row()
    {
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

        $thread = $plexus->thread('decide', 'reader-1');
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

    // Fails without: the input checked against the graph the version has loaded already, with no statement of its own
    public function test_a_turn_of_a_version_that_names_fields_sends_what_a_turn_of_one_that_names_none_sends()
    {
        $this->decide();
        $this->fake($this->answer('One.'), $this->answer('Two.'), $this->answer('Three.'));
        $plexus = $this->app->make(Plexus::class);
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });
        // A first turn, so that what a process asks once is asked before either turn compared.
        $plexus->run('decide', ['text' => 'Hi'], $plexus->thread('decide', 'reader-0'), caller: 'ada');

        $this->app->forgetScopedInstances();
        $statements = [];
        $plain = $plexus->run('decide', ['text' => 'Hi'], $plexus->thread('decide', 'reader-1'), caller: 'ada');
        $none = $statements;

        $this->withInput($this->flow, [['name' => 'lang', 'type' => 'string', 'one_of' => ['en', 'lt']]]);
        $this->app->forgetScopedInstances();
        $statements = [];
        $listed = $plexus->run('decide', ['text' => 'Hi', 'lang' => 'lt'], $plexus->thread('decide', 'reader-2'), caller: 'ada');

        $this->assertSame(['done', 'done'], [$plain->status, $listed->status]);
        $this->assertNotSame($plain->version_id, $listed->version_id);
        $this->assertSame($this->apart($none), $this->apart($statements));
        $this->assertCount(count($none), $statements);
    }
}
