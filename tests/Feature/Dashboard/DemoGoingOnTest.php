<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's runs of going on, which the browser test (resources/dashboard/e2e/going-on.spec.ts) stands on. */
class DemoGoingOnTest extends TestCase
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
        $this->app->register(DemoServiceProvider::class);
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        // The served demo plays its runs on a worker's queue; Testbench's own plays them where they are asked for.
        config(['plexus.queue.connection' => 'database']);
    }

    /** @return list<array<string, mixed>> the flow's runs, newest first */
    private function runs(string $flow): array
    {
        return $this->getJson("/plexus/api/runs?flow={$flow}")->assertOk()->json('runs');
    }

    // Fails without: the failed run that can go on, the one that went on and ended well, or the one with no kept state.
    public function test_the_weekly_report_has_a_run_that_can_go_on_one_that_went_on_and_one_that_cannot(): void
    {
        [$can, $went, $before] = $this->runs('weekly-report');

        $this->assertSame(['failed', true], [$can['status'], $can['go_on']['can']]);
        $this->assertSame(['done', null], [$went['status'], $went['go_on']]);
        $this->assertTrue($went['went_on']);
        $this->assertSame(['failed', false], [$before['status'], $before['go_on']['can']]);
        $this->assertSame('kept_none', $before['go_on']['reason']);
    }

    // Fails without: a run ended on purpose after an error branch, so no page names the step that is not played again.
    public function test_the_supplier_digest_was_ended_after_its_branch_and_can_go_on(): void
    {
        [$run] = $this->runs('supplier-digest');

        $this->assertSame(['ended', true], [$run['failure'], $run['go_on']['can']]);
        $detail = $this->getJson("/plexus/api/runs/{$run['id']}")->assertOk()->json('run.go_on');
        $this->assertSame(['summarize', ['notify_editor']], [$detail['step'], $detail['not_again']]);
    }

    // Fails without: a run stopped while it waited, which goes back to wait.
    public function test_the_newsletter_was_stopped_at_its_approval_and_can_go_back(): void
    {
        [$run] = $this->runs('newsletter');

        $this->assertSame(['stopped', true, true, 'wait'], [$run['failure'], $run['go_on']['can'], $run['go_on']['stopped'], $run['go_on']['place']]);
    }
}
