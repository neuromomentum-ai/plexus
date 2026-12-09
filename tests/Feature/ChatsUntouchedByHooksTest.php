<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * A pin of what a chat run met before the webhook was built, written before any other line of it and not edited
 * again in this slice: a host's chats run through Plexus::thread() and Plexus::run().
 */
class ChatsUntouchedByHooksTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;

    public function test_a_threads_run_names_these_tables_and_leaves_this_row()
    {
        $this->decide([
            'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 1]],
            'budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0],
        ]);
        $this->fake($this->answer('Hello.'));
        $plexus = $this->app->make(Plexus::class);
        $hash = $this->version->fresh()->hash;

        $names = [];
        DB::listen(function ($query) use (&$names) {
            preg_match_all('/plexus_[a-z_]+/', $query->sql, $found);
            array_push($names, ...$found[0]);
        });

        $thread = $plexus->thread('decide', 'reader-1');
        $run = $plexus->run('decide', ['text' => 'Hi'], $thread, caller: 'ada');

        $names = array_values(array_unique($names));
        sort($names);
        // plexus_options: the settings set in the dashboard, read once per request. plexus_catalog_models: the models
        // set there with their prices, read once per request.
        $this->assertSame(['plexus_catalog_models', 'plexus_flows', 'plexus_messages', 'plexus_options', 'plexus_runs', 'plexus_steps', 'plexus_threads', 'plexus_versions'], $names);
        $fresh = $run->fresh();
        $this->assertSame(['done', 'chat', 'ada', null, null], [$fresh->status, $fresh->triggered_by, $fresh->caller, $fresh->queued_at, $fresh->request_key]);
        $this->assertSame($thread->getKey(), $fresh->thread_id);
        $this->assertSame(2, $thread->messages()->count());
        $this->assertSame($hash, $this->version->fresh()->hash);
    }
}
