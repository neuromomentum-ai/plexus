<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A settings change says whether the dashboard, Plexus's console or the host's code made it, and for the dashboard who. */
class SettingsCreditTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

    private string $path = '';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['viewPlexus', 'triggerPlexus', 'editPlexus'] as $ability) {
            Gate::define($ability, fn (?Authenticatable $user) => true);
        }
    }

    protected function tearDown(): void
    {
        if ($this->path !== '') {
            @unlink($this->path);
        }
        parent::tearDown();
    }

    private function file(array $settings): string
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow']['settings'] = $settings;
        $this->path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($this->path, json_encode($file));

        return $this->path;
    }

    public function test_a_time_saved_from_the_dashboard_is_credited_to_its_actor(): void
    {
        $this->app->make(Plexus::class)->actor(fn (Request $request) => 'ada@example.com');
        $this->scheduled([$this->entry()]);
        $stamp = $this->getJson('/plexus/api/flows/decide')->json('trigger.stamp');

        $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [$this->entry(on: false)], 'stamp' => $stamp])->assertOk();

        $change = $this->flow->settingsChanges()->first();
        $this->assertSame(['dashboard', 'ada@example.com'], [$change->via, $change->actor]);
        $this->assertSame('code', SettingsAuthor::current()['via'], 'The mark is put back after the request.');
    }

    public function test_a_flow_imported_or_made_from_the_dashboard_is_credited_to_the_dashboard(): void
    {
        $this->app->make(Plexus::class)->actor(fn (Request $request) => 'ada@example.com');
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow']['settings'] = ['time_limit' => 30];

        $this->postJson('/plexus/api/flows/import', $file)->assertSuccessful();

        $change = Flow::bySlug('decide')->settingsChanges()->first();
        $this->assertSame(['dashboard', 'ada@example.com'], [$change->via, $change->actor]);
    }

    public function test_a_write_its_gate_refuses_never_asks_who_acts(): void
    {
        // plexus.credits stands after plexus.can on each of the four credited writes: a refused request reaches no resolver.
        $asked = 0;
        $this->app->make(Plexus::class)->actor(function (Request $request) use (&$asked) {
            $asked++;

            return 'ada@example.com';
        });
        $this->scheduled([$this->entry()]);
        foreach (['editPlexus', 'triggerPlexus', 'fencePlexus'] as $ability) {
            Gate::define($ability, fn (?Authenticatable $user) => false);
        }
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow'] = ['slug' => 'other', 'name' => 'Other', 'settings' => ['time_limit' => 30]];

        $this->postJson('/plexus/api/flows', ['slug' => 'made', 'name' => 'Made'])->assertForbidden();
        $this->postJson('/plexus/api/flows/import', $file)->assertForbidden();
        $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [], 'stamp' => TriggerResource::stamp($this->flow)])->assertForbidden();
        $this->putJson('/plexus/api/flows/decide/fences', ['fences' => ['time_limit' => 30], 'stamp' => FenceWriting::stamp($this->flow)])->assertForbidden();

        $this->assertSame(0, $asked, 'No refused write asks the resolver who acts.');
    }

    public function test_a_resolver_that_throws_is_reported_and_a_time_is_still_saved_credited_to_nobody(): void
    {
        Exceptions::fake();
        $this->app->make(Plexus::class)->actor(fn (Request $request) => throw new \RuntimeException('The directory is down.'));
        $this->scheduled([$this->entry()]);

        $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [$this->entry(on: false)], 'stamp' => TriggerResource::stamp($this->flow)])->assertOk();

        $change = $this->flow->settingsChanges()->first();
        $this->assertSame(['dashboard', null], [$change->via, $change->actor]);
        $this->assertSameStored([$this->entry(on: false)], $this->flow->fresh()->settings['schedules']);
        Exceptions::assertReported(fn (\RuntimeException $thrown) => $thrown->getMessage() === 'The directory is down.');
    }

    public function test_plexus_import_of_a_flow_that_exists_records_no_change_of_its_settings(): void
    {
        $flow = $this->scheduled([$this->entry()], ['time_limit' => 30]);
        $settings = $flow->settings;
        $changes = $flow->settingsChanges()->count();
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow']['settings'] = ['time_limit' => 90];
        $this->path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($this->path, json_encode($file));

        $this->artisan('plexus:import', ['file' => $this->path])->assertExitCode(0);

        $this->assertSame($settings, $flow->fresh()->settings, 'A flow that exists keeps its own settings.');
        $this->assertSame($changes, $flow->settingsChanges()->count(), 'An import of a flow that exists records no change.');
    }

    public function test_plexus_settings_is_credited_to_the_console(): void
    {
        $flow = $this->scheduled([]);

        $this->artisan('plexus:settings', ['flow' => 'decide', 'file' => $this->settingsFile(['time_limit' => 45])])->assertExitCode(0);

        $change = $flow->settingsChanges()->first();
        $this->assertSame(['console', null], [$change->via, $change->actor]);
        $this->assertSame('code', SettingsAuthor::current()['via']);
    }

    private function settingsFile(array $settings): string
    {
        $this->path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($this->path, json_encode($settings));

        return $this->path;
    }

    public function test_plexus_import_of_a_new_flow_is_credited_to_the_console(): void
    {
        $this->artisan('plexus:import', ['file' => $this->file(['time_limit' => 30])])->assertExitCode(0);

        $change = Flow::bySlug('decide')->settingsChanges()->first();
        $this->assertSame(['console', null], [$change->via, $change->actor]);
        $this->assertSame('code', SettingsAuthor::current()['via']);
    }

    public function test_a_save_from_a_host_s_own_code_is_code_even_in_the_console(): void
    {
        $flow = $this->scheduled([]);

        $flow->update(['settings' => ['time_limit' => 50]]);

        $change = $flow->settingsChanges()->first();
        $this->assertSame(['code', null], [$change->via, $change->actor]);
    }
}
