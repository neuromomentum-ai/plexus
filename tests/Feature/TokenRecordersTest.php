<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;

/** The package leaves the address that answers a made token out of Telescope and Debugbar, when they are installed. */
class TokenRecordersTest extends TestCase
{
    protected function withBoth($app): void
    {
        $app['config']->set('telescope', ['ignore_paths' => ['nova-api*']]);
        $app['config']->set('debugbar', ['except' => ['telescope*']]);
    }

    protected function withBothAndAPath($app): void
    {
        $this->withBoth($app);
        $app['config']->set('plexus.path', ' /console/ ');
    }

    protected function withThePatternAlready($app): void
    {
        $patterns = ['plexus/api/flows/*/hook-tokens', 'plexus/api/agent-tokens'];
        $app['config']->set('telescope', ['ignore_paths' => $patterns]);
        $app['config']->set('debugbar', ['except' => $patterns]);
    }

    protected function withBothAndTheDashboardOff($app): void
    {
        $this->withBoth($app);
        $app['config']->set('plexus.path', null);
    }

    #[DefineEnvironment('withBoth')]
    public function test_telescope_and_debugbar_keep_their_entries_and_gain_the_address(): void
    {
        $this->assertSame(
            ['nova-api*', 'plexus/api/flows/*/hook-tokens', 'plexus/api/agent-tokens'],
            config('telescope.ignore_paths'),
        );
        $this->assertSame(
            ['telescope*', 'plexus/api/flows/*/hook-tokens', 'plexus/api/agent-tokens'],
            config('debugbar.except'),
        );
    }

    #[DefineEnvironment('withBothAndAPath')]
    public function test_the_pattern_uses_the_dashboards_own_path(): void
    {
        $this->assertContains('console/api/flows/*/hook-tokens', config('telescope.ignore_paths'));
        $this->assertContains('console/api/flows/*/hook-tokens', config('debugbar.except'));
    }

    #[DefineEnvironment('withBoth')]
    public function test_the_pattern_matches_the_real_address(): void
    {
        $this->assertTrue(request()->create('/plexus/api/flows/decide/hook-tokens', 'POST')->is('plexus/api/flows/*/hook-tokens'));
        $this->assertSame('plexus/api/flows/decide/hook-tokens', trim(route('plexus.api.flows.hook-tokens.store', 'decide', false), '/'));
    }

    // Fails without: the address that answers an agent's made token left out of both recorders.
    #[DefineEnvironment('withBoth')]
    public function test_the_address_of_an_agents_token_is_left_out_too(): void
    {
        // As both packages match a request against their patterns.
        $made = request()->create(route('plexus.api.agent-tokens.store'), 'POST');

        $this->assertTrue($made->is(...config('telescope.ignore_paths')));
        $this->assertTrue($made->is(...config('debugbar.except')));
    }

    #[DefineEnvironment('withThePatternAlready')]
    public function test_a_pattern_already_there_is_not_added_twice(): void
    {
        $this->assertSame(
            ['plexus/api/flows/*/hook-tokens', 'plexus/api/agent-tokens'],
            config('telescope.ignore_paths'),
        );
        $this->assertSame(['plexus/api/flows/*/hook-tokens', 'plexus/api/agent-tokens'], config('debugbar.except'));
    }

    #[DefineEnvironment('withBothAndTheDashboardOff')]
    public function test_a_dashboard_that_is_off_adds_nothing(): void
    {
        $this->assertSame(['nova-api*'], config('telescope.ignore_paths'));
        $this->assertSame(['telescope*'], config('debugbar.except'));
    }

    public function test_without_either_package_no_key_is_made(): void
    {
        $this->assertNull(config('telescope'));
        $this->assertNull(config('debugbar'));
        $this->assertArrayNotHasKey('telescope', $this->app['config']->all());
        $this->assertArrayNotHasKey('debugbar', $this->app['config']->all());
    }
}
