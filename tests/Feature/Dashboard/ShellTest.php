<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Tests\TestCase;

class ShellTest extends TestCase
{
    use BindsAssets;

    private const UNPUBLISHED = "The dashboard's files are not published. Run php artisan plexus:install.";

    private const OLDER = "The dashboard's files are older than the package. Run php artisan plexus:install.";

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->bindAssets(null);
    }

    public function test_the_dashboard_opens_at_its_path_and_at_every_address_beneath_it(): void
    {
        foreach (['/plexus', '/plexus/runs/12'] as $uri) {
            $response = $this->get($uri)->assertOk()->assertSee('id="plexus"', false);
            $this->assertSame(['path' => '/plexus'], $this->pageConfig($response));
        }
    }

    public function test_an_unknown_api_address_is_a_json_404_and_not_the_page(): void
    {
        $this->get('/plexus/api/nothing/here')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.'])
            ->assertDontSee('id="plexus"', false);
    }

    public function test_the_bare_api_address_is_a_json_404_too(): void
    {
        foreach (['/plexus/api', '/plexus/api/'] as $uri) {
            $this->get($uri)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    public function test_the_page_carries_its_config_as_data_and_nothing_else(): void
    {
        $response = $this->get('/plexus')->assertOk();

        $this->assertSame(['path' => '/plexus'], $this->pageConfig($response));
        $this->assertStringNotContainsString('window.Plexus', $response->getContent());
        $this->assertSame(1, preg_match_all('/<script(?![^>]*type="module")/', $response->getContent()));
    }

    public function test_an_application_in_a_subdirectory_gets_its_own_base_in_the_path(): void
    {
        $response = $this->call('GET', '/app/plexus', server: [
            'SCRIPT_NAME' => '/app/index.php',
            'SCRIPT_FILENAME' => '/var/www/app/index.php',
        ]);

        $this->assertSame(['path' => '/app/plexus'], $this->pageConfig($response->assertOk()));
    }

    public function test_a_way_back_the_host_names_is_carried_with_its_label_and_address(): void
    {
        config(['plexus.back' => ['label' => '  Admin panel ', 'url' => ' /admin ']]);

        $this->assertSame(
            ['path' => '/plexus', 'back' => ['label' => 'Admin panel', 'url' => '/admin']],
            $this->pageConfig($this->get('/plexus')->assertOk()),
        );
    }

    public function test_a_way_back_by_a_path_is_under_the_applications_own_base(): void
    {
        config(['plexus.back' => ['label' => 'Admin panel', 'url' => '/admin']]);

        $response = $this->call('GET', '/app/plexus', server: [
            'SCRIPT_NAME' => '/app/index.php',
            'SCRIPT_FILENAME' => '/var/www/app/index.php',
        ]);

        $this->assertSame('/app/admin', $this->pageConfig($response->assertOk())['back']['url']);
    }

    public function test_a_way_back_may_be_a_whole_address_of_http_or_https(): void
    {
        foreach (['https://example.com/admin?tab=1', 'http://intranet.test/'] as $url) {
            config(['plexus.back' => ['label' => 'Admin panel', 'url' => $url]]);

            $this->assertSame($url, $this->pageConfig($this->get('/plexus')->assertOk())['back']['url']);
        }
    }

    public function test_a_way_back_half_named_or_to_an_address_that_is_neither_a_path_nor_http_is_left_out(): void
    {
        $unusable = [
            null,
            [],
            'Admin panel',
            ['label' => 'Admin panel'],
            ['url' => '/admin'],
            ['label' => 'Admin panel', 'url' => null],
            ['label' => null, 'url' => '/admin'],
            ['label' => '  ', 'url' => '/admin'],
            ['label' => 'Admin panel', 'url' => '  '],
            ['label' => ['Admin'], 'url' => '/admin'],
            ['label' => 'Admin panel', 'url' => ['/admin']],
            ['label' => 'Admin panel', 'url' => 'admin'],
            ['label' => 'Admin panel', 'url' => '//elsewhere.example/admin'],
            ['label' => 'Admin panel', 'url' => '/\\elsewhere.example'],
            ['label' => 'Admin panel', 'url' => 'javascript:alert(1)'],
            ['label' => 'Admin panel', 'url' => 'data:text/html,x'],
            ['label' => 'Admin panel', 'url' => 'ftp://example.com/'],
        ];

        foreach ($unusable as $back) {
            config(['plexus.back' => $back]);

            $this->assertSame(['path' => '/plexus'], $this->pageConfig($this->get('/plexus')->assertOk()), json_encode($back));
        }
    }

    public function test_a_way_backs_label_cannot_close_the_data_block(): void
    {
        config(['plexus.back' => ['label' => '</script><b>Admin', 'url' => '/admin']]);

        $response = $this->get('/plexus')->assertOk();

        $this->assertSame('</script><b>Admin', $this->pageConfig($response)['back']['label']);
        $this->assertStringNotContainsString('</script><b>', $response->getContent());
    }

    public function test_the_published_config_names_no_way_back(): void
    {
        $this->assertSame(['label' => null, 'url' => null], (require __DIR__.'/../../../config/plexus.php')['back']);
    }

    public function test_a_refused_viewer_gets_403(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->get('/plexus')->assertForbidden();
    }

    public function test_a_refused_viewer_gets_403_on_an_api_address_too(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->get('/plexus/api/nothing/here')->assertForbidden();
    }

    public function test_the_dashboards_routes_can_be_cached(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'plexus.'));

        $this->assertGreaterThanOrEqual(2, $routes->count());
        foreach ($routes as $route) {
            $this->assertIsString($route->getAction('uses'), $route->getName().' uses a Closure');
        }
    }

    public function test_every_route_of_the_dashboard_is_gated(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'plexus.'));

        $this->assertGreaterThanOrEqual(3, $routes->count());
        foreach ($routes as $route) {
            $gates = array_filter($route->gatherMiddleware(), fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'plexus.can:'));
            $this->assertNotEmpty($gates, $route->getName().' is not gated');
        }
    }

    public function test_unpublished_files_are_said_and_no_script_is_offered(): void
    {
        $this->get('/plexus')
            ->assertSee(self::UNPUBLISHED, false)
            ->assertDontSee('<script type="module"', false);
    }

    public function test_published_files_are_loaded_from_the_hosts_public_directory(): void
    {
        $this->bindAssets(self::MANIFEST);

        $this->get('/plexus')
            ->assertSee('vendor/plexus/assets/main-abc.js', false)
            ->assertSee('vendor/plexus/assets/main-abc.css', false)
            ->assertDontSee(self::UNPUBLISHED, false)
            ->assertDontSee(self::OLDER, false);
    }

    public function test_a_broken_manifest_is_said_as_unpublished_files_and_never_a_500(): void
    {
        $this->bindAssets('not json');

        $this->get('/plexus')
            ->assertOk()
            ->assertSee(self::UNPUBLISHED, false)
            ->assertDontSee('<script type="module"', false);
    }

    public function test_files_older_than_the_package_are_said_and_still_loaded(): void
    {
        $this->bindAssets('{"src/main.ts":{"file":"assets/main-old.js","css":[],"isEntry":true}}');

        $this->get('/plexus')
            ->assertSee(self::OLDER, false)
            ->assertSee('vendor/plexus/assets/main-old.js', false);
    }
}
