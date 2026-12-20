<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's flows with times and its old tick: what resources/dashboard/e2e/schedules-page.spec.ts stands on. */
class DemoSchedulesTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 15:50:00');
        $this->app->register(DemoServiceProvider::class);
        $this->seed(DemoSeeder::class);
        // The served demo plays its runs on a worker's queue; Testbench's own plays them where they are asked for.
        config(['plexus.queue.connection' => 'database']);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    // Fails without: the demo holds no time that runs, so the Schedules page has nothing to list but the sleeping time of `fenced`.
    public function test_the_times_are_one_missed_one_to_come_one_off_and_three_asleep(): void
    {
        $read = $this->getJson('/plexus/api/schedules')->assertOk()->json();

        $this->assertNull($read['queue']);
        $times = [];
        foreach ($read['flows'] as $flow) {
            foreach ($flow['schedules'] as $time) {
                $times["{$flow['slug']}/{$time['name']}"] = [$time['on'], $time['next'], $time['missed'], $time['last'], $time['fault'], $flow['asleep']];
            }
        }
        $sleeps = 'Version 1 of this flow does not start at a schedule trigger, so this time starts nothing.';
        $this->assertSame([
            'fenced/monday-morning' => [false, null, null, null, null, $sleeps],
            'request-sorter/poll' => [true, '2026-12-12T16:00:00+00:00', '2026-12-12T15:00:00+00:00', null, null, null],
            'daily-news/morning' => [true, '2026-12-13T07:00:00+02:00', null, null, null, null],
            'daily-news/month-end' => [false, null, null, null, null, null],
            'old-report/nightly' => [true, null, null, null, null, $sleeps],
            'order-note/morning' => [true, null, null, null, null, $sleeps],
        ], $times);
    }

    // Fails without: no flow of the demo starts at a schedule trigger and has no time, so nothing is left to be given its first one.
    public function test_one_flow_starts_at_a_schedule_trigger_and_has_no_time(): void
    {
        $flows = array_column($this->getJson('/plexus/api/schedules')->json('flows'), null, 'slug');

        $this->assertSame(['trigger.schedule', []], [$flows['stock-check']['kind'], $flows['stock-check']['schedules']]);
        $this->assertSame('trigger.manual', $flows['old-report']['kind']);
    }

    // Fails without: the demo has no tick, so its page says that the scheduler has never run and nothing shows a late one.
    public function test_the_scheduler_last_ran_twelve_minutes_before_the_demo_was_seeded(): void
    {
        $this->getJson('/plexus/api/schedules')->assertJsonPath('scheduler', ['known' => true, 'ran_at' => '2026-12-12T15:38:00+00:00', 'now' => '2026-12-12T15:50:00+00:00']);
    }

    // Fails without: the flows are seeded before the others and move their ids, or bring a run that the tests of the runs' list do not know.
    public function test_they_are_seeded_last_and_have_no_run(): void
    {
        $id = fn (string $slug) => Flow::where('slug', $slug)->firstOrFail()->getKey();

        foreach (['request-sorter', 'daily-news', 'old-report', 'stock-check'] as $slug) {
            $this->assertGreaterThan($id('paused'), $id($slug));
        }
        $this->assertSame(0, Run::where('triggered_by', 'schedule')->count());
    }
}
