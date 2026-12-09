<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Http\Controllers\HookController;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AddsHookHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Plexus-Hook-Test', '1');

        return $response;
    }
}

class HookRouteTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;

    /** What a test names as the hooks' path, by its own name: the provider reads it at boot. */
    private const UNSOUND = ['slash first' => '/hooks', 'slash last' => 'hooks/', 'double slash' => 'a//b', 'dots' => 'a/../b', 'a parameter' => 'hooks/{slug}', 'the site\'s parameter' => 'hooks/{export}', 'an array' => ['hooks']];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        match ($this->name()) {
            'test_with_no_path_named_no_address_answers_whatever_is_sent' => null,
            'test_an_unsound_path_registers_nothing' => $app['config']->set('plexus.hooks', ['path' => self::UNSOUND[$this->dataName()]]),
            'test_several_segments_make_the_path' => $app['config']->set('plexus.hooks', ['path' => 'api/v1/plexus-hooks']),
            'test_a_path_of_zero_is_a_sound_path_and_registers_the_route' => $app['config']->set('plexus.hooks', ['path' => '0']),
            'test_under_the_dashboard_nothing_is_registered' => $app['config']->set('plexus.hooks', ['path' => 'plexus/hooks']),
            'test_with_the_dashboard_off_the_same_path_is_registered' => $app['config']->set(['plexus.hooks' => ['path' => 'plexus/hooks'], 'plexus.path' => null]),
            'test_the_dashboard_under_the_hooks_shadows_nothing' => $app['config']->set(['plexus.hooks' => ['path' => 'admin'], 'plexus.path' => 'admin/plexus']),
            'test_a_domain_holds_the_address_to_it' => $app['config']->set('plexus.hooks', ['path' => 'hooks', 'domain' => 'hooks.example.test']),
            'test_a_domain_that_is_not_a_host_name_registers_nothing' => $app['config']->set('plexus.hooks', ['path' => 'hooks', 'domain' => ['a.example.test', 'b.example.test']]),
            'test_the_hosts_middleware_runs' => $app['config']->set('plexus.hooks', ['path' => 'hooks', 'middleware' => [AddsHookHeader::class]]),
            'test_the_hosts_throttle_is_the_frameworks' => $app['config']->set('plexus.hooks', ['path' => 'hooks', 'middleware' => 'throttle:2,1']),
            default => $app['config']->set('plexus.hooks', ['path' => 'hooks']),
        };
    }

    /** The name of the route the router gives a call, or null when it gives none. */
    private function routeOf(string $method, string $address): ?string
    {
        try {
            return Route::getRoutes()->match(Request::create($address, $method))->getName();
        } catch (HttpException) {
            return null;
        }
    }

    public function test_with_no_path_named_no_address_answers_whatever_is_sent()
    {
        $this->decide();
        [$row, $token] = $this->app->make(Tokens::class)->make($this->flow, 'github');
        $named = collect(Route::getRoutes()->getRoutes())->map->getName()->filter()->all();

        $this->assertFalse(Route::has('plexus-hook'));
        // The dashboard's own routes (`plexus.api.…`, among them the token routes) sit behind its gates and are no public hooks.
        $this->assertSame([], array_values(array_filter($named, fn (string $name) => str_contains($name, 'hook') && ! str_starts_with($name, 'plexus.api.'))));
        foreach (['/hooks/decide', '/hook/decide', '/webhooks/decide', '/api/hooks/decide', '/plexus-hooks/decide', '/plexus/hook/decide'] as $address) {
            $answer = $this->call('POST', $address, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], '{"text":"Hi"}');
            // The host's own answer: nothing found, or the dashboard's catch-all refusing the method.
            $this->assertContains($answer->getStatusCode(), [404, 405], $address);
            $this->assertStringNotContainsString('Unauthenticated', (string) $answer->getContent());
        }
        $this->assertSame(0, Run::count());
        $this->assertNull($row->fresh()->last_used_at);
    }

    public function test_a_named_path_registers_one_route_outside_the_dashboard_and_outside_web()
    {
        $route = Route::getRoutes()->getByName('plexus-hook');

        $this->assertNotNull($route);
        $this->assertSame(['hooks/{slug}', ['POST'], [], null], [$route->uri(), $route->methods(), array_values($route->gatherMiddleware()), $route->getDomain()]);
        $this->assertSame(HookController::class.'@__invoke', $route->getAction('uses'), 'A class, so the routes can be cached.');
        // The dashboard's routes are what they were, each of them gated.
        $dashboard = collect(Route::getRoutes()->getRoutes())->filter(fn ($one) => str_starts_with((string) $one->getName(), 'plexus.'));
        $this->assertFalse($dashboard->contains(fn ($one) => str_contains($one->uri(), 'hooks')));
        foreach ($dashboard as $one) {
            $this->assertContains('plexus.can:viewPlexus', $one->gatherMiddleware(), $one->getName());
        }
    }

    public function test_several_segments_make_the_path()
    {
        $this->assertSame('plexus-hook', $this->routeOf('POST', '/api/v1/plexus-hooks/decide'));
        $this->assertNull($this->routeOf('POST', '/hooks/decide'));
    }

    public function test_a_path_of_zero_is_a_sound_path_and_registers_the_route()
    {
        $this->assertTrue(Route::has('plexus-hook'));
        $this->assertSame('plexus-hook', $this->routeOf('POST', '/0/decide'));
    }

    /** @return array<string, array{}> */
    public static function unsoundPaths(): array
    {
        return array_map(fn () => [], self::UNSOUND);
    }

    #[DataProvider('unsoundPaths')]
    public function test_an_unsound_path_registers_nothing()
    {
        $this->assertFalse(Route::has('plexus-hook'));
        $this->assertNull($this->routeOf('POST', '/hooks/decide'));
    }

    public function test_under_the_dashboard_nothing_is_registered()
    {
        $this->assertFalse(Route::has('plexus-hook'));
        // The dashboard's catch-all owns the address, as it did: a page for GET, the framework's refusal for the rest.
        $this->call('POST', '/plexus/hooks/decide')->assertStatus(405)->assertHeader('Allow', 'GET, HEAD');
        $this->assertSame('plexus.shell', $this->routeOf('GET', '/plexus/hooks/decide'));
    }

    public function test_with_the_dashboard_off_the_same_path_is_registered()
    {
        $this->assertSame('plexus-hook', $this->routeOf('POST', '/plexus/hooks/decide'));
    }

    public function test_the_dashboard_under_the_hooks_shadows_nothing()
    {
        $this->assertSame('plexus.shell', $this->routeOf('GET', '/admin/plexus'));
        $this->assertSame('plexus.api.flows.create', $this->routeOf('POST', '/admin/plexus/api/flows'));
        $this->assertSame('plexus-hook', $this->routeOf('POST', '/admin/decide'));
    }

    public function test_a_domain_holds_the_address_to_it()
    {
        $this->assertSame('plexus-hook', $this->routeOf('POST', 'http://hooks.example.test/hooks/decide'));
        $this->assertNull($this->routeOf('POST', 'http://localhost/hooks/decide'));
    }

    public function test_a_domain_that_is_not_a_host_name_registers_nothing()
    {
        $this->assertFalse(Route::has('plexus-hook'));
        $this->assertNull($this->routeOf('POST', '/hooks/decide'));
    }

    public function test_the_hosts_middleware_runs()
    {
        $route = Route::getRoutes()->getByName('plexus-hook');

        $this->assertSame([AddsHookHeader::class], array_values($route->gatherMiddleware()));
        $this->call('POST', '/hooks/decide')->assertHeader('X-Plexus-Hook-Test', '1');
    }

    public function test_the_hosts_throttle_is_the_frameworks()
    {
        $statuses = [];
        foreach ([1, 2, 3] as $call) {
            $statuses[] = $this->call('POST', '/hooks/decide')->getStatusCode();
        }

        $this->assertNotContains(429, array_slice($statuses, 0, 2));
        $this->assertSame(429, $statuses[2]);
    }

    public function test_other_methods_are_the_frameworks()
    {
        foreach (['GET', 'HEAD', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->call($method, '/hooks/decide')->assertStatus(405)->assertHeader('Allow', 'POST');
        }

        $options = $this->call('OPTIONS', '/hooks/decide');
        $options->assertOk()->assertHeader('Allow', 'POST');
        $this->assertSame('', (string) $options->getContent());
        $this->assertFalse($options->headers->has('Access-Control-Allow-Origin'));

        foreach (['/hooks', '/hooks/a/b', '/hooks/a%2Fb'] as $address) {
            $this->call('POST', $address)->assertNotFound();
        }
    }
}
