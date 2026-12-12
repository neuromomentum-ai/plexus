<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;

/** The demo's gates, which the browser tests stand on: what a viewer and an arranger are refused. */
class DemoGatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(DemoServiceProvider::class);
    }

    /** @return array<string, bool> each ability of the dashboard, allowed or not, for a request with these headers */
    private function allowed(array $headers): array
    {
        $request = Request::create('/');
        foreach ($headers as $name) {
            $request->headers->set($name, '1');
        }
        $this->app->instance('request', $request);

        $allowed = [];
        foreach (['viewPlexus', 'changePlexus', 'editPlexus', 'exportPlexus', 'overrulePlexusJudge', 'activatePlexus', 'evaluatePlexus', 'runPlexus', 'triggerPlexus', 'fencePlexus', 'casePlexus', 'approvePlexus'] as $ability) {
            $allowed[$ability] = Gate::forUser(null)->allows($ability);
        }

        return $allowed;
    }

    public function test_everyone_may_do_everything_unless_the_request_says_otherwise(): void
    {
        $this->assertSame(['viewPlexus' => true, 'changePlexus' => true, 'editPlexus' => true, 'exportPlexus' => true, 'overrulePlexusJudge' => true, 'activatePlexus' => true, 'evaluatePlexus' => true, 'runPlexus' => true, 'triggerPlexus' => true, 'fencePlexus' => true, 'casePlexus' => true, 'approvePlexus' => true], $this->allowed([]));
    }

    public function test_a_viewer_may_only_look(): void
    {
        $this->assertSame(['viewPlexus' => true, 'changePlexus' => false, 'editPlexus' => false, 'exportPlexus' => false, 'overrulePlexusJudge' => false, 'activatePlexus' => false, 'evaluatePlexus' => false, 'runPlexus' => false, 'triggerPlexus' => false, 'fencePlexus' => false, 'casePlexus' => false, 'approvePlexus' => false], $this->allowed([DemoServiceProvider::VIEWER]));
    }

    public function test_the_demo_names_who_acts_by_its_header_and_nobody_without_it(): void
    {
        $named = Request::create('/');
        $named->headers->set(DemoServiceProvider::NAME, 'ada@example.com');
        $empty = Request::create('/');
        $empty->headers->set(DemoServiceProvider::NAME, '');

        $this->assertSame('X-Plexus-Demo-Name', DemoServiceProvider::NAME);
        $this->assertSame('ada@example.com', Actor::of($named));
        $this->assertNull(Actor::of(Request::create('/')), 'Nobody, as the demo named before: a version saved there has no author.');
        $this->assertNull(Actor::of($empty));
    }

    public function test_an_arranger_may_not_edit_activate_or_evaluate(): void
    {
        $this->assertSame(['viewPlexus' => true, 'changePlexus' => true, 'editPlexus' => false, 'exportPlexus' => true, 'overrulePlexusJudge' => true, 'activatePlexus' => false, 'evaluatePlexus' => false, 'runPlexus' => true, 'triggerPlexus' => true, 'fencePlexus' => true, 'casePlexus' => true, 'approvePlexus' => true], $this->allowed([DemoServiceProvider::ARRANGER]));
    }
}
