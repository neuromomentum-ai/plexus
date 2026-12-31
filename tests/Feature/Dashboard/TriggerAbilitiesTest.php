<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Mode;
use PHPUnit\Framework\Attributes\DataProvider;

/** The two trigger abilities, each asked by its own name, and what a flow's answer says of them and of who reads. */
class TriggerAbilitiesTest extends TestCase
{
    use ListeningFlow;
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
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table, in primary key order */
    private function rows(): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_'))->sort()->values();
        $this->assertNotEmpty($tables);

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    public function test_each_ability_is_asked_by_its_own_name_and_no_other_stands_in_for_it(): void
    {
        $this->scheduled([$this->entry('monday-morning', '0 8 * * 1')]);
        $this->app['env'] = 'testing';
        foreach (['changePlexus', 'editPlexus', 'exportPlexus', 'activatePlexus', 'evaluatePlexus', 'overrulePlexusJudge'] as $other) {
            Gate::define($other, fn (?Authenticatable $user) => true);
        }

        $this->assertSame(['run' => false, 'trigger' => false, 'fences' => false], $this->getJson('/plexus/api/flows/decide')->assertOk()->json('can'));

        Gate::define('runPlexus', fn (?Authenticatable $user) => true);
        $this->assertSame(['run' => true, 'trigger' => false, 'fences' => false], $this->getJson('/plexus/api/flows/decide')->json('can'));

        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        Gate::define('runPlexus', fn (?Authenticatable $user) => false);
        $this->assertSame(['run' => false, 'trigger' => true, 'fences' => false], $this->getJson('/plexus/api/flows/decide')->json('can'));
    }

    public function test_an_ability_no_gate_defines_is_open_in_local_only(): void
    {
        $this->scheduled([$this->entry()]);

        $this->app['env'] = 'testing';
        $this->assertSame(['run' => false, 'trigger' => false, 'fences' => false], $this->getJson('/plexus/api/flows/decide')->assertOk()->json('can'));

        $this->app['env'] = 'local';
        $this->assertSame(['run' => true, 'trigger' => true, 'fences' => true], $this->getJson('/plexus/api/flows/decide')->assertOk()->json('can'));
    }

    public function test_a_defined_gate_decides_for_the_user(): void
    {
        $this->scheduled([$this->entry()]);
        $this->app['env'] = 'local';
        Gate::define('runPlexus', fn (?Authenticatable $user) => $user?->email === 'a@example.test');

        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'a@example.test']));
        $this->assertTrue($this->getJson('/plexus/api/flows/decide')->assertOk()->json('can.run'));

        $this->actingAs(new GenericUser(['id' => 2, 'email' => 'b@example.test']));
        $this->assertFalse($this->getJson('/plexus/api/flows/decide')->assertOk()->json('can.run'));

        $this->app['auth']->forgetGuards();
        $this->assertFalse($this->getJson('/plexus/api/flows/decide')->assertOk()->json('can.run'));
    }

    public function test_the_answer_says_who_is_credited_and_never_refuses_for_it(): void
    {
        $this->scheduled([$this->entry()]);

        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->assertSame('ada@example.com', $this->getJson('/plexus/api/flows/decide')->assertOk()->json('actor'));

        Exceptions::fake();
        $this->app->make(Plexus::class)->actor(fn () => throw new \RuntimeException('The directory of users is down.'));
        $this->assertNull($this->getJson('/plexus/api/flows/decide')->assertOk()->json('actor'));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The directory of users is down.');
    }

    public function test_a_read_asks_the_resolver_once_and_the_gate_to_run_once(): void
    {
        $this->scheduled([$this->entry()]);
        $names = 0;
        $runs = 0;
        $this->app->make(Plexus::class)->actor(function () use (&$names) {
            $names++;

            return 'ada@example.com';
        });
        Gate::define('runPlexus', function (?Authenticatable $user) use (&$runs) {
            $runs++;

            return true;
        });

        $answer = $this->getJson('/plexus/api/flows/decide')->assertOk();

        $this->assertSame('ada@example.com', $answer->json('actor'));
        $this->assertTrue($answer->json('can.run'));
        $this->assertNotNull($answer->json('run_now'));
        $this->assertSame([1, 1], [$names, $runs]);
    }

    public function test_nobody_is_named_when_there_is_no_resolver_and_no_user(): void
    {
        $this->scheduled([$this->entry()]);

        $this->assertNull($this->getJson('/plexus/api/flows/decide')->assertOk()->json('actor'));
    }

    public function test_the_answer_keeps_the_keys_it_had_and_gains_can_and_actor_after_them(): void
    {
        $this->scheduled([$this->entry()]);

        $this->assertSame(
            ['flow', 'trigger', 'can', 'fences', 'actor', 'run_now', 'cases_box', 'threads_box', 'tool'],
            array_keys($this->getJson('/plexus/api/flows/decide')->assertOk()->json()),
        );
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: array, 3: ?string}> each route of the slice, added by the task that
     *                                                                            adds it, with the one ability it asks
     *                                                                            (a task that adds none leaves the test reading `can` alone, then skipping)
     */
    public static function routes(): array
    {
        return [
            'run now' => ['POST', '/plexus/api/flows/decide/runs', ['input' => ['text' => 'Hello']], 'runPlexus'],
            'save the times' => ['PUT', '/plexus/api/flows/decide/schedules', ['schedules' => [], 'stamp' => '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef'], 'triggerPlexus'],
            'check a typed time' => ['POST', '/plexus/api/schedules/check', ['cron' => '0 8 * * 1', 'timezone' => 'Europe/Vilnius'], 'triggerPlexus'],
            'save the fences' => ['PUT', '/plexus/api/flows/decide/fences', ['fences' => [], 'stamp' => '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef'], 'fencePlexus'],
            'make a token' => ['POST', '/plexus/api/flows/decide/hook-tokens', ['name' => 'crm'], 'triggerPlexus'],
            'delete a token' => ['DELETE', '/plexus/api/flows/decide/hook-tokens/1', [], 'triggerPlexus'],
            'offer a tool' => ['PUT', '/plexus/api/flows/decide/tool',
                ['tool' => null, 'stamp' => 'x'], 'triggerPlexus'],
            'make an agent token' => ['POST', '/plexus/api/agent-tokens', ['name' => 'desk'], 'triggerPlexus'],
            'delete an agent token' => ['DELETE', '/plexus/api/agent-tokens/1', [], 'triggerPlexus'],
        ];
    }

    #[DataProvider('routes')]
    public function test_a_reader_without_the_abilities_is_answered_neither_and_is_refused_every_write(?string $method = null, ?string $uri = null, array $body = [], ?string $ability = null): void
    {
        $this->scheduled([$this->entry()]);
        Queue::fake();
        Gate::define('runPlexus', fn (?Authenticatable $user) => false);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => false);

        $this->assertSame(['run' => false, 'trigger' => false, 'fences' => false], $this->getJson('/plexus/api/flows/decide')->assertOk()->json('can'));

        if ($method === null) {
            $this->markTestSkipped('No route of the slice exists yet: each task that adds one adds it to the provider.');
        }

        // Every other ability of the package is open, the viewing one too, so that only the row's own can refuse: a route
        // behind another ability would not answer 403 here.
        foreach (['viewPlexus', 'changePlexus', 'editPlexus', 'exportPlexus', 'activatePlexus', 'evaluatePlexus', 'overrulePlexusJudge', 'runPlexus', 'triggerPlexus', 'fencePlexus', 'casePlexus'] as $other) {
            Gate::define($other, fn (?Authenticatable $user) => true);
        }

        // The viewing gate closed and the row's own ability open: the route is 403 still, and nothing is written.
        $before = $this->rows();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        Gate::define($ability, fn (?Authenticatable $user) => true);
        $this->json($method, $uri, $body)->assertForbidden();
        $this->assertSame($before, $this->rows());
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        // Its own gate closed, for a signed-in viewer whom its closure refuses and for a guest whom Laravel's own rule refuses
        // (a gate that asks for a user is never called for none): the route is 403 and nothing is written.
        $before = $this->rows();
        $viewer = new GenericUser(['id' => 1, 'email' => 'a@example.test']);

        $this->actingAs($viewer);
        Gate::define($ability, fn (?Authenticatable $user) => false);
        $this->json($method, $uri, $body)->assertForbidden();
        $this->assertSame('a@example.test', $this->getJson('/plexus/api/flows/decide')->assertOk()->json('actor'), 'This one is signed in.');
        $this->assertSame($before, $this->rows());

        $this->app['auth']->forgetGuards();
        Gate::define($ability, fn (Authenticatable $user) => true);
        $this->json($method, $uri, $body)->assertForbidden();
        $this->assertNull($this->getJson('/plexus/api/flows/decide')->assertOk()->json('actor'), 'This one is a guest, not the viewer before him.');
        $this->assertSame($before, $this->rows());

        // Open, the same request is not refused by it. The queue is faked: a run asked for here is counted, never handed to a worker.
        Gate::define($ability, fn (?Authenticatable $user) => true);
        $this->assertNotSame(403, $this->json($method, $uri, $body)->getStatusCode());
        $ability === 'runPlexus' ? Queue::assertPushed(RunQueued::class, 1) : Queue::assertNothingPushed();
    }

    // Fails without: a mail trigger's mode set by triggerPlexus alone, as every trigger's is.
    public function test_a_mail_triggers_mode_is_changed_under_the_same_ability(): void
    {
        $this->listeningToMail(mode: 'off');
        $this->app['env'] = 'testing';
        $on = fn () => $this->putJson('/plexus/api/flows/mailed/trigger', ['mode' => 'on', 'stamp' => $this->getJson('/plexus/api/flows/mailed')->json('trigger.listener.stamp')]);

        Gate::define('triggerPlexus', fn (?Authenticatable $user) => false);
        $on()->assertForbidden();

        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        $on()->assertOk();
    }

    // Fails without: a mail trigger whose mailbox is gone refused `on`.
    public function test_a_mail_triggers_mailbox_gone_is_refused_on(): void
    {
        $this->listeningToMail(mode: 'off');
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        $this->app->forgetInstance(Registry::class);
        $stamp = $this->getJson('/plexus/api/flows/mailed')->assertOk()->json('trigger.listener.stamp');

        $this->putJson('/plexus/api/flows/mailed/trigger', ['mode' => 'on', 'stamp' => $stamp])
            ->assertStatus(422)->assertJsonPath('message', Mode::FIXED);
    }
}
