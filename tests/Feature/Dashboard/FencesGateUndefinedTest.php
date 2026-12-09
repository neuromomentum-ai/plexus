<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The save of a flow's fences where the host has not defined `fencePlexus`: the application of a host that has not upgraded. */
class FencesGateUndefinedTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
    }

    public function test_a_gate_nobody_defined_is_open_in_local_only(): void
    {
        $this->scheduled([$this->entry('monday-morning', '0 8 * * 1')]);
        $this->assertFalse(Gate::has('fencePlexus'));
        $this->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\ValidateCsrfToken', 'Illuminate\Foundation\Http\Middleware\PreventRequestForgery']);
        $body = ['fences' => ['time_limit' => 5], 'stamp' => FenceWriting::stamp(Flow::bySlug('decide'))];

        $this->app['env'] = 'testing';
        $this->putJson('/plexus/api/flows/decide/fences', $body)->assertForbidden();

        $this->app['env'] = 'local';
        $this->putJson('/plexus/api/flows/decide/fences', $body)->assertOk();
    }
}
