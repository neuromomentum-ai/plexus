<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Tests\Support\ReadsTheMark;
use NeuroMomentum\Plexus\Tests\TestCase;

class ShellTest extends TestCase
{
    use BindsAssets;
    use ReadsTheMark;

    private const UNPUBLISHED = "The dashboard's files are not published. Run php artisan plexus:install.";

    private const OLDER = "The dashboard's files are older than the package. Run php artisan plexus:install.";

    private const OLDER_MANIFEST = '{"src/main.ts":{"file":"assets/main-old.js","css":[],"isEntry":true}}';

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
            $this->assertSame(['path' => '/plexus'], $this->pageWithoutPerson($response));
        }
    }

    // Fails without: the person in the page's data block, the same for one user on two visits and another for another user
    public function test_the_page_says_a_person_that_is_the_same_for_one_user_and_another_for_another(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        $first = $this->pageConfig($this->get('/plexus')->assertOk())['person'];
        $again = $this->pageConfig($this->get('/plexus/runs/12')->assertOk())['person'];

        $this->actingAs(new GenericUser(['id' => 8]));
        $other = $this->pageConfig($this->get('/plexus')->assertOk())['person'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        $this->assertSame($first, $again);
        $this->assertNotSame($first, $other);
    }

    // Fails without: the person being a hash, so the block carries neither the user's id nor the email
    public function test_the_person_names_nobody(): void
    {
        $this->actingAs(new GenericUser(['id' => 7123, 'email' => 'ada@example.com']));

        $content = $this->get('/plexus')->assertOk()->getContent();

        $this->assertStringNotContainsString('ada@example.com', $content);
        $this->assertStringNotContainsString('7123', $content);
    }

    // Fails without: a person for a visitor with no user, the same for every such visitor
    public function test_with_no_user_the_person_is_one_for_everyone(): void
    {
        $first = $this->pageConfig($this->get('/plexus')->assertOk())['person'];
        $second = $this->pageConfig($this->get('/plexus')->assertOk())['person'];

        $this->actingAs(new GenericUser(['id' => 7]));
        $someone = $this->pageConfig($this->get('/plexus')->assertOk())['person'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        $this->assertSame($first, $second);
        $this->assertNotSame($first, $someone);
    }

    // Fails without: leaving the person out of the block where the setting is off
    public function test_with_unsaved_edits_off_the_page_says_no_person(): void
    {
        config(['plexus.unsaved_edits' => false]);
        $this->actingAs(new GenericUser(['id' => 7]));

        $this->assertArrayNotHasKey('person', $this->pageConfig($this->get('/plexus')->assertOk()));
    }

    // Fails without: the page's Cache-Control header, so a shared cache could hand one person's key to another
    public function test_the_page_is_not_stored_by_a_cache(): void
    {
        $response = $this->get('/plexus')->assertOk();

        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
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

        $this->assertSame(['path', 'person'], array_keys($this->pageConfig($response)));
        $this->assertStringNotContainsString('window.Plexus', $response->getContent());
        $this->assertSame(1, preg_match_all('/<script(?![^>]*type="module")/', $response->getContent()));
    }

    public function test_an_application_in_a_subdirectory_gets_its_own_base_in_the_path(): void
    {
        $response = $this->call('GET', '/app/plexus', server: [
            'SCRIPT_NAME' => '/app/index.php',
            'SCRIPT_FILENAME' => '/var/www/app/index.php',
        ]);

        $this->assertSame(['path' => '/app/plexus'], $this->pageWithoutPerson($response->assertOk()));
    }

    public function test_a_way_back_the_host_names_is_carried_with_its_label_and_address(): void
    {
        config(['plexus.back' => ['label' => '  Admin panel ', 'url' => ' /admin ']]);

        $this->assertSame(
            ['path' => '/plexus', 'back' => ['label' => 'Admin panel', 'url' => '/admin']],
            $this->pageWithoutPerson($this->get('/plexus')->assertOk()),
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

            $this->assertSame(['path' => '/plexus'], $this->pageWithoutPerson($this->get('/plexus')->assertOk()), json_encode($back));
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
        $this->bindAssets(self::OLDER_MANIFEST);

        $this->get('/plexus')
            ->assertSee(self::OLDER, false)
            ->assertSee('vendor/plexus/assets/main-old.js', false);
    }

    // Fails without: the mark, the name, the word and the late sentence the view writes inside #plexus where the files are the package's own
    public function test_the_window_holds_the_mark_when_the_files_are_published_and_current(): void
    {
        $this->bindAssets(self::MANIFEST);

        $window = $this->window();

        $this->assertStringStartsWith('<div class="plexus-window-reads plexus-wait" role="status">', $window);
        $this->assertSame(1, substr_count($window, '<svg'));
        $this->assertStringContainsString('<svg class="plexus-mark" aria-hidden="true" width="48" height="48" viewBox="0 0 22 22">', $window);
        $this->assertStringContainsString('<span aria-hidden="true">Plexus</span>', $window);
        $this->assertStringContainsString('<span class="sr-only">Reading…</span>', $window);
        $this->assertSame(1, substr_count($window, '<span class="plexus-window-late">Still loading. If nothing changes, reload the page.</span>'));
        $this->assertStringNotContainsString('style=', $window);
    }

    // Fails without: the view's condition, under which a window with no stylesheet for the mark, or an older one, stays empty
    public function test_the_window_holds_no_mark_without_current_files(): void
    {
        $this->assertSame('', $this->window());

        $this->bindAssets(self::OLDER_MANIFEST);

        $this->assertSame('', $this->window());
    }

    // Fails without: the view drawing the dashboard's paths, each of the three routes with the class and length that run it
    public function test_the_views_logo_is_the_dashboards_logo(): void
    {
        $this->bindAssets(self::MANIFEST);

        preg_match_all('/ d="([^"]+)"/', $this->window(), $drawn);

        $this->assertCount(4, $this->dashboardsMark());
        $this->assertSame($this->dashboardsMark(), $drawn[1]);
        $this->assertSame(3, preg_match_all('/<path class="plexus-mark-run" pathLength="1" d="/', $this->window()));
    }

    /** What the page holds inside `<div id="plexus">` before the dashboard starts. */
    private function window(): string
    {
        preg_match('#<div id="plexus">(.*)</div>\s*<script type="application/json" id="plexus-config">#s', $this->get('/plexus')->assertOk()->getContent(), $found);
        $this->assertArrayHasKey(1, $found, 'The page has no #plexus element.');

        return $found[1];
    }
}
