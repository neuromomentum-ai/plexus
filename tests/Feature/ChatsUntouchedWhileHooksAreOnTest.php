<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * The pin of ChatsUntouchedByHooksTest again, with `plexus.hooks.path` named so that the route exists while a chat runs:
 * a later change that made a chat touch the tokens' table only when hooks are on would pass the first and fail this.
 */
class ChatsUntouchedWhileHooksAreOnTest extends TestCase
{
    use HookedFlow;
    use RefreshDatabase;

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

        $names = [];
        DB::listen(function ($query) use (&$names) {
            preg_match_all('/plexus_[a-z_]+/', $query->sql, $found);
            array_push($names, ...$found[0]);
        });

        $thread = $plexus->thread('decide', 'user-1');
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
