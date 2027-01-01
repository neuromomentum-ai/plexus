<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class AuthorizeTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function guard(string $ability = 'viewPlexus', string $uri = '/_plexus_gate'): void
    {
        Route::get($uri, fn () => 'in')->middleware('plexus.can:'.$ability);
    }

    public function test_an_undefined_gate_lets_nobody_in_outside_local(): void
    {
        $this->app['env'] = 'testing';
        $this->guard();

        $this->get('/_plexus_gate')->assertForbidden();
    }

    public function test_an_undefined_gate_is_open_in_local(): void
    {
        $this->app['env'] = 'local';
        $this->guard();

        $this->get('/_plexus_gate')->assertOk()->assertSee('in');
    }

    public function test_a_defined_gate_decides_for_the_user(): void
    {
        Gate::define('viewPlexus', fn ($user) => $user->email === 'a@example.test');
        $this->guard();

        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'a@example.test']))
            ->get('/_plexus_gate')->assertOk();
        $this->actingAs(new GenericUser(['id' => 2, 'email' => 'b@example.test']))
            ->get('/_plexus_gate')->assertForbidden();
    }

    public function test_a_guest_is_refused_by_a_gate_that_needs_a_user_and_never_errors(): void
    {
        $this->app['env'] = 'local';
        Gate::define('viewPlexus', fn ($user) => true);
        $this->guard();

        $this->get('/_plexus_gate')->assertForbidden();
    }

    public function test_a_gate_that_accepts_no_user_can_let_a_guest_in(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->guard();

        $this->get('/_plexus_gate')->assertOk();
    }

    public function test_abilities_answer_the_rule_the_gate_applies(): void
    {
        $request = Request::create('/');
        $this->app['env'] = 'testing';
        $this->assertFalse(Abilities::allows($request, 'changePlexus'));

        $this->app['env'] = 'local';
        $this->assertTrue(Abilities::allows($request, 'changePlexus'));

        Gate::define('changePlexus', fn (?Authenticatable $user) => $user !== null);
        $this->assertFalse(Abilities::allows($request, 'changePlexus'));
        $request->setUserResolver(fn () => new GenericUser(['id' => 1]));
        $this->assertTrue(Abilities::allows($request, 'changePlexus'));
    }

    public function test_each_ability_is_asked_by_its_own_name(): void
    {
        $this->app['env'] = 'testing';
        Gate::define('changePlexus', fn ($user) => true);
        $this->guard('viewPlexus', '/_plexus_view');
        $this->guard('changePlexus', '/_plexus_change');
        $this->guard('overrulePlexusJudge', '/_plexus_overrule');

        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'a@example.test']));
        $this->get('/_plexus_change')->assertOk();
        $this->get('/_plexus_view')->assertForbidden();
        $this->get('/_plexus_overrule')->assertForbidden();
    }

    private const WRITING = ['plexus.can:changePlexus', 'plexus.can:editPlexus', 'plexus.can:overrulePlexusJudge', 'plexus.can:activatePlexus', 'plexus.can:evaluatePlexus', 'plexus.can:runPlexus', 'plexus.can:triggerPlexus', 'plexus.can:fencePlexus', 'plexus.can:casePlexus', 'plexus.can:configurePlexus', 'plexus.can:approvePlexus'];

    /**
     * The routes sent a body that write nothing and are read under one ability or another, which their controller asks,
     * each by its own name: no single ability in front of them could say "or".
     */
    private const READ_BY_EITHER = ['plexus.api.flows.cases.try'];

    /** The routes that write under an ability which depends on the row, so their controller asks it. */
    private const ASKED_BY_THE_ROW = ['plexus.api.runs.go-on'];

    /** @return list<string> what is wrong with the dashboard's routes that write, one sentence each */
    private function writingRoutesThatBreakTheRule(): array
    {
        // The walk below takes the routes behind viewPlexus, so a route of the dashboard's API outside that group would
        // pass unseen: none is.
        $api = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'plexus/api/'));
        $this->assertNotEmpty($api, 'the dashboard has an API');
        $outside = $api
            ->reject(fn ($route) => in_array('plexus.can:viewPlexus', $route->gatherMiddleware(), true))
            ->map(fn ($route) => $route->uri());
        $this->assertSame([], $outside->values()->all(), 'every route of the dashboard\'s API is behind viewPlexus');

        $writing = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('plexus.can:viewPlexus', $route->gatherMiddleware(), true))
            ->filter(fn ($route) => array_diff($route->methods(), ['GET', 'HEAD']) !== [])
            ->reject(fn ($route) => in_array($route->getName(), [...self::READ_BY_EITHER, ...self::ASKED_BY_THE_ROW], true));

        $this->assertNotEmpty($writing, 'the dashboard has a route that writes');

        $wrong = [];
        foreach ($writing as $route) {
            $label = implode('|', $route->methods()).' '.$route->uri();
            $middleware = array_values($route->gatherMiddleware());
            $view = array_search('plexus.can:viewPlexus', $middleware, true);
            $abilities = array_keys(array_intersect($middleware, self::WRITING));

            if (! str_starts_with((string) $route->getName(), 'plexus.')) {
                $wrong[] = "{$label} must be named plexus.*";
            }
            if (count($abilities) !== 1) {
                $wrong[] = "{$label} writes, so it must carry exactly one of ".implode(', ', self::WRITING);
            } elseif ($view === false || $view > $abilities[0]) {
                $wrong[] = "{$label} must ask viewPlexus before it asks an ability to write";
            }
        }

        return $wrong;
    }

    /** Every route of the dashboard's group, named or not, is found by the gate the group gives it. */
    public function test_every_route_of_the_dashboard_that_writes_is_named_and_asks_viewplexus_then_exactly_one_ability_to_write(): void
    {
        $this->assertSame([], $this->writingRoutesThatBreakTheRule());
    }

    /**
     * The writes of a flow's runs, times, tokens, fences, trigger's mode, offer and cases, of agents' tokens, and the
     * read of a version's run,
     * by name: methods, URI, ability.
     *
     * @var array<string, array{0: list<string>, 1: string, 2: string}>
     */
    private const ROUTES_OF_THE_SLICE = [
        'plexus.api.flows.runs.store' => [['POST'], 'plexus/api/flows/{slug}/runs', 'runPlexus'],
        'plexus.api.versions.run.show' => [['GET', 'HEAD'], 'plexus/api/versions/{id}/run', 'runPlexus'],
        'plexus.api.flows.schedules.update' => [['PUT'], 'plexus/api/flows/{slug}/schedules', 'triggerPlexus'],
        'plexus.api.flows.fences.update' => [['PUT'], 'plexus/api/flows/{slug}/fences', 'fencePlexus'],
        'plexus.api.flows.trigger.update' => [['PUT'], 'plexus/api/flows/{slug}/trigger', 'triggerPlexus'],
        'plexus.api.schedules.check' => [['POST'], 'plexus/api/schedules/check', 'triggerPlexus'],
        'plexus.api.flows.hook-tokens.store' => [['POST'], 'plexus/api/flows/{slug}/hook-tokens', 'triggerPlexus'],
        'plexus.api.flows.hook-tokens.destroy' => [['DELETE'], 'plexus/api/flows/{slug}/hook-tokens/{id}', 'triggerPlexus'],
        'plexus.api.flows.tool.update' => [['PUT'], 'plexus/api/flows/{slug}/tool', 'triggerPlexus'],
        'plexus.api.agent-tokens.store' => [['POST'], 'plexus/api/agent-tokens', 'triggerPlexus'],
        'plexus.api.agent-tokens.destroy' => [['DELETE'], 'plexus/api/agent-tokens/{id}', 'triggerPlexus'],
        'plexus.api.flows.cases.store' => [['POST'], 'plexus/api/flows/{slug}/cases', 'casePlexus'],
        'plexus.api.flows.cases.update' => [['PUT'], 'plexus/api/flows/{slug}/cases/{id}', 'casePlexus'],
        'plexus.api.flows.cases.destroy' => [['DELETE'], 'plexus/api/flows/{slug}/cases/{id}', 'casePlexus'],
        'plexus.api.flows.cases-set.update' => [['PUT'], 'plexus/api/flows/{slug}/cases-set', 'casePlexus'],
    ];

    public function test_each_write_of_the_slice_sits_in_the_viewplexus_group_then_behind_exactly_its_own_ability(): void
    {
        foreach (self::ROUTES_OF_THE_SLICE as $name => [$methods, $uri, $ability]) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertSame($methods, $route->methods(), $name);
            $this->assertSame($uri, $route->uri(), $name);
            $this->assertSame(
                ['plexus.can:viewPlexus', 'plexus.can:'.$ability],
                array_values(array_filter($route->gatherMiddleware(), fn ($one) => is_string($one) && str_starts_with($one, 'plexus.can:'))),
                "{$name} is behind viewPlexus, then {$ability} alone.",
            );
        }
    }

    // Fails without: both routes inside the viewPlexus group and behind approvePlexus alone, and no parameter a host binds to 404.
    public function test_the_answer_and_the_stop_carry_the_ability_to_approve_after_viewplexus_and_no_other(): void
    {
        foreach (['plexus.api.waits.answer' => 'plexus/api/waits/{id}/answer', 'plexus.api.runs.stop' => 'plexus/api/runs/{id}/stop'] as $name => $uri) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertSame(['POST'], $route->methods(), $name);
            $this->assertSame($uri, $route->uri(), $name);
            $this->assertSame(
                ['plexus.can:viewPlexus', 'plexus.can:approvePlexus'],
                array_values(array_filter($route->gatherMiddleware(), fn ($one) => is_string($one) && str_starts_with($one, 'plexus.can:'))),
                $name,
            );
        }

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'plexus/')) {
                $this->assertSame([], array_intersect($route->parameterNames(), ['export', 'import']), $route->uri());
            }
        }
    }

    public function test_a_try_of_a_case_is_behind_viewplexus_alone_and_its_controller_asks_export_or_case(): void
    {
        $route = Route::getRoutes()->getByName('plexus.api.flows.cases.try');
        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame('plexus/api/flows/{slug}/cases/try', $route->uri());
        $this->assertSame(['plexus.can:viewPlexus'], array_values(array_filter($route->gatherMiddleware(), fn ($one) => is_string($one) && str_starts_with($one, 'plexus.'))));

        $read = Route::getRoutes()->getByName('plexus.api.flows.cases');
        $this->assertNotNull($read);
        $this->assertSame(['GET', 'HEAD'], $read->methods());
        $this->assertSame('plexus/api/flows/{slug}/cases', $read->uri());
        $this->assertSame(['plexus.can:viewPlexus'], array_values(array_filter($read->gatherMiddleware(), fn ($one) => is_string($one) && str_starts_with($one, 'plexus.'))));
    }

    // Fails without: the route of the read among those of the viewPlexus group, with no ability of its own
    public function test_the_read_of_every_trigger_is_behind_viewplexus_alone(): void
    {
        $read = Route::getRoutes()->getByName('plexus.api.triggers');
        $this->assertNotNull($read);
        $this->assertSame(['GET', 'HEAD'], $read->methods());
        $this->assertSame('plexus/api/triggers', $read->uri());
        $this->assertSame(['plexus.can:viewPlexus'], array_values(array_filter($read->gatherMiddleware(), fn ($one) => is_string($one) && str_starts_with($one, 'plexus.'))));
    }

    public function test_no_other_route_carries_the_ability_to_run_or_to_trigger(): void
    {
        $others = collect(Route::getRoutes()->getRoutes())
            ->reject(fn ($route) => isset(self::ROUTES_OF_THE_SLICE[$route->getName()]))
            ->filter(fn ($route) => array_intersect($route->gatherMiddleware(), ['plexus.can:runPlexus', 'plexus.can:triggerPlexus']) !== [])
            ->map(fn ($route) => implode('|', $route->methods()).' '.$route->uri())
            ->values()->all();

        $this->assertSame([], $others);
    }

    /**
     * The host's check against forged requests runs before the gates: a write sent without the token is answered 419,
     * as docs/guides/dashboard.md says, whoever sends it, one whom the ability refuses included; nothing is written either way.
     */
    public function test_every_route_that_writes_answers_a_request_without_the_token_419_before_its_ability_is_asked(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        foreach (self::WRITING as $ability) {
            Gate::define(substr($ability, strlen('plexus.can:')), fn (?Authenticatable $user) => false);
        }
        // Laravel skips the CSRF check only in the testing environment.
        $this->app['env'] = 'production';

        $writing = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('plexus.can:viewPlexus', $route->gatherMiddleware(), true))
            ->filter(fn ($route) => array_diff($route->methods(), ['GET', 'HEAD']) !== []);
        $this->assertGreaterThanOrEqual(10, $writing->count());

        $sent = $writing->map(fn ($route) => [array_values(array_diff($route->methods(), ['GET', 'HEAD']))[0], '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri())]);

        foreach ($sent as [$method, $uri]) {
            $this->json($method, $uri, ['note' => 'x'])->assertStatus(419);
        }

        // The same requests with the check let through are refused by the ability: it was the check that answered.
        $this->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\ValidateCsrfToken', 'Illuminate\Foundation\Http\Middleware\PreventRequestForgery']);
        foreach ($sent as [$method, $uri]) {
            $this->json($method, $uri, ['note' => 'x'])->assertForbidden();
        }
    }

    public function test_the_rule_over_the_routes_that_write_sees_one_with_no_ability_to_write_or_with_two(): void
    {
        $this->assertSame([], $this->writingRoutesThatBreakTheRule());

        Route::post('/plexus/api/_none', fn () => 'in')->name('plexus.api.none')->middleware('plexus.can:viewPlexus');
        Route::post('/plexus/api/_two', fn () => 'in')->name('plexus.api.two')
            ->middleware(['plexus.can:viewPlexus', 'plexus.can:changePlexus', 'plexus.can:editPlexus']);
        Route::post('/plexus/api/_unnamed', fn () => 'in')
            ->middleware(['plexus.can:viewPlexus', 'plexus.can:editPlexus']);
        Route::post('/plexus/api/_first', fn () => 'in')->name('plexus.api.first')
            ->middleware(['plexus.can:editPlexus', 'plexus.can:viewPlexus']);
        Route::post('/plexus/api/_fine', fn () => 'in')->name('plexus.api.fine')
            ->middleware(['plexus.can:viewPlexus', 'plexus.can:editPlexus']);

        $wrong = $this->writingRoutesThatBreakTheRule();

        $this->assertCount(4, $wrong, implode("\n", $wrong));
        $this->assertStringContainsString('_none', $wrong[0]);
        $this->assertStringContainsString('_two', $wrong[1]);
        $this->assertStringContainsString('_unnamed', $wrong[2]);
        $this->assertStringContainsString('_first', $wrong[3]);
    }

    public function test_edit_is_refused_when_undefined_outside_local_and_allowed_in_local(): void
    {
        $request = Request::create('/');

        $this->app['env'] = 'testing';
        $this->assertFalse(Abilities::allows($request, 'editPlexus'));

        $this->app['env'] = 'local';
        $this->assertTrue(Abilities::allows($request, 'editPlexus'));

        // Defined, it decides in every environment, and changePlexus does not stand in for it.
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
        $this->app['env'] = 'production';
        $this->assertFalse(Abilities::allows($request, 'editPlexus'));
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->assertTrue(Abilities::allows($request, 'editPlexus'));
    }

    public function test_the_export_needs_its_own_ability(): void
    {
        $version = $this->app->make(Plexus::class)
            ->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
        $url = '/plexus/api/versions/'.$version->getKey().'/export';
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        Gate::define('exportPlexus', fn (?Authenticatable $user) => false);
        $this->get($url)->assertForbidden();

        Gate::define('exportPlexus', fn (?Authenticatable $user) => true);
        $this->get($url)->assertOk()->assertJsonPath('flow.slug', 'decide');

        // Not defined: open in local, closed anywhere else, whatever viewPlexus says.
        $this->app->forgetInstance(GateContract::class);
        Gate::clearResolvedInstance(GateContract::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->app['env'] = 'local';
        $this->get($url)->assertOk();
        $this->app['env'] = 'production';
        $this->get($url)->assertForbidden();
    }

    public function test_one_who_may_not_export_is_refused_before_the_version_is_looked_for(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('exportPlexus', fn (?Authenticatable $user) => false);

        $this->get('/plexus/api/versions/9999/export')->assertForbidden();
        $this->get('/plexus/api/versions/abc/export')->assertForbidden();
    }

    public function test_every_export_route_carries_the_export_ability(): void
    {
        $exports = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_ends_with((string) $route->getName(), '.export'));

        $this->assertNotEmpty($exports, 'the dashboard has an export route');
        foreach ($exports as $route) {
            $middleware = array_values($route->gatherMiddleware());
            $export = array_search('plexus.can:exportPlexus', $middleware, true);

            $this->assertNotFalse($export, "{$route->uri()} carries plexus.can:exportPlexus");
            $view = array_search('plexus.can:viewPlexus', $middleware, true);
            $this->assertNotFalse($view, "{$route->uri()} carries plexus.can:viewPlexus");
            $this->assertLessThan($export, $view, "{$route->uri()} asks viewPlexus first");
        }
    }

    public function test_the_overrule_its_foresight_and_its_withdrawal_carry_the_ability_to_overrule_after_viewplexus_and_no_other(): void
    {
        $methods = [
            'plexus.api.evaluations.overrule.foresee' => ['GET', 'HEAD'],
            'plexus.api.evaluations.overrule' => ['POST'],
            'plexus.api.evaluations.overrule.withdraw' => ['DELETE'],
        ];
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => isset($methods[$route->getName()]))->keyBy(fn ($route) => $route->getName());

        $this->assertEqualsCanonicalizing(array_keys($methods), $routes->keys()->all());
        foreach ($routes as $name => $route) {
            $this->assertSame($methods[$name], $route->methods(), $name);
            $this->assertSame('plexus/api/evaluations/{id}/results/{result}/overrule', $route->uri(), $name);
            $middleware = array_values($route->gatherMiddleware());

            // viewPlexus first, then the ability to overrule, and no other: evaluating or activating does not stand in for it.
            $this->assertSame(['plexus.can:viewPlexus', 'plexus.can:overrulePlexusJudge'], array_values(array_filter($middleware, fn ($one) => str_starts_with($one, 'plexus.can:'))), $name);
        }
    }

    /** The press that drafts with the current documents is a write like a save: among those the rules above find. */
    public function test_drafting_with_the_current_documents_is_a_write_behind_viewplexus_then_editplexus_and_no_other(): void
    {
        $route = Route::getRoutes()->getByName('plexus.api.versions.documents');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame('plexus/api/versions/{id}/documents', $route->uri());
        $this->assertSame(['plexus.can:viewPlexus', 'plexus.can:editPlexus'], array_values(array_filter($route->gatherMiddleware(), fn ($one) => str_starts_with($one, 'plexus.can:'))));
    }

    /**
     * The writes of the library are among the routes the rules above find, so each is named, asks viewPlexus then
     * editPlexus, answers 419 without the token and 403 without the ability.
     */
    public function test_the_writes_of_the_library_are_among_the_routes_that_write_behind_viewplexus_then_editplexus(): void
    {
        $writes = [
            'plexus.api.skills.store' => [['POST'], 'plexus/api/skills'],
            'plexus.api.skills.update' => [['PUT'], 'plexus/api/skills/{name}'],
            'plexus.api.skills.destroy' => [['DELETE'], 'plexus/api/skills/{name}'],
            'plexus.api.knowledge.store' => [['POST'], 'plexus/api/knowledge'],
            'plexus.api.knowledge.update' => [['PUT'], 'plexus/api/knowledge/{name}'],
            'plexus.api.knowledge.destroy' => [['DELETE'], 'plexus/api/knowledge/{name}'],
            'plexus.api.knowledge.documents.store' => [['POST'], 'plexus/api/knowledge/{name}/documents'],
            'plexus.api.knowledge.documents.update' => [['PUT'], 'plexus/api/knowledge/{name}/documents/{id}'],
            'plexus.api.knowledge.documents.destroy' => [['DELETE'], 'plexus/api/knowledge/{name}/documents/{id}'],
            'plexus.api.knowledge.order' => [['PUT'], 'plexus/api/knowledge/{name}/order'],
        ];

        foreach ($writes as $name => [$methods, $uri]) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertSame($methods, $route->methods(), $name);
            $this->assertSame($uri, $route->uri(), $name);
            $this->assertSame(['plexus.can:viewPlexus', 'plexus.can:editPlexus'], array_values(array_filter($route->gatherMiddleware(), fn ($one) => str_starts_with($one, 'plexus.can:'))), $name);
        }
    }

    /** The library and one skill are read by everyone who may view, as a node's prompt is, and by no one else. */
    public function test_the_skills_and_one_skill_are_reads_behind_viewplexus_alone_and_refused_without_it(): void
    {
        foreach (['plexus.api.skills' => 'plexus/api/skills', 'plexus.api.skills.show' => 'plexus/api/skills/{name}'] as $name => $uri) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $this->assertSame($uri, $route->uri());
            $this->assertSame(['plexus.can:viewPlexus'], array_values(array_filter($route->gatherMiddleware(), fn ($one) => str_starts_with($one, 'plexus.can:'))));
        }

        $this->app['env'] = 'testing';
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        $this->getJson('/plexus/api/skills')->assertForbidden();
        $this->getJson('/plexus/api/skills/draft-message')->assertForbidden();
        $this->getJson('/plexus/api/skills/Not_A_Name')->assertForbidden();
    }

    /**
     * The library of knowledge is read by everyone who may view, whole, and by no one else (a document alone too); what writes it is the nine
     * routes that ask editPlexus after it, each taking its one method.
     */
    public function test_the_knowledge_reads_are_behind_viewplexus_alone_and_refused_without_it_whatever_the_name(): void
    {
        $knowledge = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'plexus/api/knowledge'))
            ->keyBy(fn ($route) => (string) $route->getName());
        // Asked of the router: exactly the three reads, taking GET and HEAD alone, and the nine writes, each its one method.
        $reads = ['plexus.api.knowledge' => 'plexus/api/knowledge', 'plexus.api.knowledge.show' => 'plexus/api/knowledge/{name}', 'plexus.api.knowledge.documents.show' => 'plexus/api/knowledge/{name}/documents/{id}'];
        $writes = [
            'plexus.api.knowledge.store' => [['POST'], 'plexus/api/knowledge'],
            'plexus.api.knowledge.update' => [['PUT'], 'plexus/api/knowledge/{name}'],
            'plexus.api.knowledge.destroy' => [['DELETE'], 'plexus/api/knowledge/{name}'],
            'plexus.api.knowledge.documents.store' => [['POST'], 'plexus/api/knowledge/{name}/documents'],
            'plexus.api.knowledge.documents.update' => [['PUT'], 'plexus/api/knowledge/{name}/documents/{id}'],
            'plexus.api.knowledge.documents.destroy' => [['DELETE'], 'plexus/api/knowledge/{name}/documents/{id}'],
            'plexus.api.knowledge.order' => [['PUT'], 'plexus/api/knowledge/{name}/order'],
            'plexus.api.knowledge-rows.name' => [['PUT'], 'plexus/api/knowledge-rows/{id}/name'],
            'plexus.api.knowledge-rows.destroy' => [['DELETE'], 'plexus/api/knowledge-rows/{id}'],
        ];
        $this->assertEqualsCanonicalizing([...array_keys($reads), ...array_keys($writes)], $knowledge->keys()->all());
        $gates = fn ($route) => array_values(array_filter($route->gatherMiddleware(), fn ($one) => str_starts_with($one, 'plexus.can:')));
        foreach ($reads as $name => $uri) {
            $this->assertSame(['GET', 'HEAD'], $knowledge[$name]->methods(), $name);
            $this->assertSame($uri, $knowledge[$name]->uri(), $name);
            $this->assertSame(['plexus.can:viewPlexus'], $gates($knowledge[$name]), $name);
        }
        foreach ($writes as $name => [$methods, $uri]) {
            $this->assertSame($methods, $knowledge[$name]->methods(), $name);
            $this->assertSame($uri, $knowledge[$name]->uri(), $name);
            $this->assertSame(['plexus.can:viewPlexus', 'plexus.can:editPlexus'], $gates($knowledge[$name]), $name);
        }
        // No parameter of these routes is named for a model the site binds.
        foreach ($knowledge as $route) {
            $this->assertSame([], array_intersect($route->parameterNames(), ['export', 'import']), $route->uri());
        }

        $base = KnowledgeBase::create(['name' => 'faq']);
        KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => 0, 'name' => 'a.txt', 'text' => 'A text only a viewer may read.', 'bytes' => 30]);

        // One who may view and may neither edit nor export reads them.
        $this->app['env'] = 'testing';
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        Gate::define('exportPlexus', fn (?Authenticatable $user) => false);
        $this->getJson('/plexus/api/knowledge')->assertOk();
        $this->getJson('/plexus/api/knowledge/faq')->assertOk()->assertJsonPath('base.contents.0.text', 'A text only a viewer may read.');
        $this->getJson('/plexus/api/knowledge/faq/documents/'.$base->documents()->value('id'))->assertOk()->assertJsonPath('document.text', 'A text only a viewer may read.');

        // One who may not gets a 403 whatever the name: sound, unsound or unknown, never a text.
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        foreach (['/plexus/api/knowledge', '/plexus/api/knowledge/faq', '/plexus/api/knowledge/faq/documents/1', '/plexus/api/knowledge/Not_A_Name', '/plexus/api/knowledge/nothing-here'] as $path) {
            $response = $this->getJson($path)->assertForbidden();
            $this->assertStringNotContainsString('A text only', $response->getContent());
        }
    }
}
