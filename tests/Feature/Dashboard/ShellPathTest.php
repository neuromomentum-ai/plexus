<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

class AddsHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Plexus-Test', '1');

        return $response;
    }
}

class ShellPathTest extends TestCase
{
    use BindsAssets;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        match ($this->name()) {
            'test_the_path_can_be_several_segments' => $app['config']->set('plexus.path', 'admin/flows-ui'),
            'test_slashes_around_the_path_are_ignored' => $app['config']->set('plexus.path', '/tools/plexus/'),
            'test_a_null_path_registers_nothing' => $app['config']->set('plexus.path', null),
            'test_an_empty_path_registers_nothing_and_leaves_the_hosts_addresses_alone' => $app['config']->set('plexus.path', ['empty' => '', 'a slash' => '/', 'false' => false][$this->dataName()]),
            'test_null_or_false_turns_the_dashboard_off_even_on_a_domain_of_its_own' => $app['config']->set(['plexus.path' => [null, false][$this->dataName()], 'plexus.domain' => 'plexus.example.test']),
            'test_an_empty_value_turns_the_dashboard_off_even_on_a_domain_of_its_own' => $app['config']->set(['plexus.path' => ['empty' => '', 'spaces' => '  '][$this->dataName()], 'plexus.domain' => 'plexus.example.test']),
            'test_a_path_of_zero_is_a_path_and_not_the_root' => $app['config']->set('plexus.path', '0'),
            'test_spaces_alone_register_nothing' => $app['config']->set('plexus.path', '  '),
            'test_spaces_around_a_path_are_ignored' => $app['config']->set('plexus.path', ' plexus '),
            'test_the_root_of_a_domain_of_its_own_is_a_place_for_the_dashboard' => $app['config']->set(['plexus.path' => '/', 'plexus.domain' => 'plexus.example.test']),
            'test_a_path_cannot_break_out_of_the_page' => $app['config']->set('plexus.path', 'a</script><b>'),
            'test_the_hosts_middleware_runs' => $app['config']->set('plexus.middleware', ['web', AddsHeader::class]),
            default => null,
        };
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->bindAssets(null);
    }

    public function test_the_path_can_be_several_segments(): void
    {
        $this->assertSame(['path' => '/admin/flows-ui'], $this->pageWithoutPerson($this->get('/admin/flows-ui')->assertOk()));
        $this->get('/plexus')->assertNotFound();
    }

    public function test_slashes_around_the_path_are_ignored(): void
    {
        $this->assertSame(['path' => '/tools/plexus'], $this->pageWithoutPerson($this->get('/tools/plexus')->assertOk()));
    }

    public function test_a_null_path_registers_nothing(): void
    {
        $this->get('/plexus')->assertNotFound();
        $this->assertFalse(Route::has('plexus.shell'));
    }

    public function test_the_hosts_middleware_runs(): void
    {
        $this->get('/plexus')->assertOk()->assertHeader('X-Plexus-Test', '1');
    }

    /** @return array<string, array{}> */
    public static function emptyPaths(): array
    {
        return ['empty' => [], 'a slash' => [], 'false' => []];
    }

    #[DataProvider('emptyPaths')]
    public function test_an_empty_path_registers_nothing_and_leaves_the_hosts_addresses_alone(): void
    {
        $this->assertFalse(Route::has('plexus.shell'));
        $this->get('/anything')->assertNotFound();
    }

    /** @return array<string, array{}> */
    public static function offValues(): array
    {
        return [[], []];
    }

    #[DataProvider('offValues')]
    public function test_null_or_false_turns_the_dashboard_off_even_on_a_domain_of_its_own(): void
    {
        $this->assertFalse(Route::has('plexus.shell'));
        $this->get('http://plexus.example.test/')->assertNotFound();
        $this->get('http://plexus.example.test/anything')->assertNotFound();
    }

    /** @return array<string, array{}> */
    public static function emptyValues(): array
    {
        return ['empty' => [], 'spaces' => []];
    }

    #[DataProvider('emptyValues')]
    public function test_an_empty_value_turns_the_dashboard_off_even_on_a_domain_of_its_own(): void
    {
        $this->assertFalse(Route::has('plexus.shell'));
        $this->get('http://plexus.example.test/')->assertNotFound();
        $this->get('http://plexus.example.test/anything')->assertNotFound();
    }

    public function test_a_path_of_zero_is_a_path_and_not_the_root(): void
    {
        $this->assertSame(['path' => '/0'], $this->pageWithoutPerson($this->get('/0')->assertOk()));
        $this->get('/anything')->assertNotFound();
    }

    public function test_spaces_alone_register_nothing(): void
    {
        $this->assertFalse(Route::has('plexus.shell'));
    }

    public function test_spaces_around_a_path_are_ignored(): void
    {
        $this->assertSame(['path' => '/plexus'], $this->pageWithoutPerson($this->get('/plexus')->assertOk()));
    }

    public function test_the_root_of_a_domain_of_its_own_is_a_place_for_the_dashboard(): void
    {
        $this->get('http://plexus.example.test/')->assertOk()->assertSee('id="plexus"', false);
        $this->get('http://localhost/')->assertNotFound();
    }

    public function test_a_path_cannot_break_out_of_the_page(): void
    {
        $response = $this->get('/a</script><b>')->assertOk();

        $this->assertStringNotContainsString('</script><b>', $response->getContent());
        $this->assertSame(['path' => '/a</script><b>'], $this->pageWithoutPerson($response));
    }
}
