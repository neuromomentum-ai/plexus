<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Dashboard\ScheduleWriting;
use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\SettingsChange;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\Pending;
use NeuroMomentum\Plexus\Triggers\Trigger;
use PHPUnit\Framework\Attributes\DataProvider;

/** The mode of a flow's trigger: a setting of the flow that counts only for the trigger it was given to. */
class TriggerModeTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;
    use WithoutChainMigration;

    private const MARK = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private string $path = '';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function tearDown(): void
    {
        if ($this->path !== '') {
            @unlink($this->path);
        }
        parent::tearDown();
    }

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** The trigger of the flow's active version, as stored. */
    private function trigger(Flow $flow): Trigger
    {
        return Trigger::of($flow->fresh()->activeVersion);
    }

    /** @return array{?string, string} the mode given to the flow's trigger, and the one it reads as */
    private function modes(Flow $flow): array
    {
        $flow = $flow->fresh();
        $trigger = $this->trigger($flow);

        return [Mode::given($flow, $trigger), Mode::of($flow, $trigger, $this->registry())];
    }

    /** The application registers one field fewer than the flow's version was made with. */
    private function otherFields(): void
    {
        $this->registry()->record('orders', Order::class, ['id', 'status']);
    }

    /** @param  list<string>  $on */
    private function draftAnother(Flow $flow, array $on = ['created', 'updated']): Version
    {
        return Version::draft($flow->fresh(), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => $on]],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'The next version.']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]], $this->registry()));
    }

    /** The flow's row as it is once seven firings were recorded since 1 December. */
    private function sevenWatched(Flow $flow): void
    {
        Listener::query()->where('flow_id', $flow->getKey())->update(['watched' => 7, 'watched_since' => '2026-12-01 08:00:00']);
    }

    /** @return array{int, string} the counter of the flow's row and its moment */
    private function watched(Flow $flow): array
    {
        $row = Listener::query()->where('flow_id', $flow->getKey())->sole();

        return [$row->watched, $row->watched_since->toDateTimeString()];
    }

    private function tmp(array $content): string
    {
        $this->path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($this->path, json_encode($content));

        return $this->path;
    }

    /**
     * @param  array<string, string>  $arguments
     * @return array{int, string} the command's exit code and what it printed
     */
    private function command(array $arguments, string $flow = 'follow-up'): array
    {
        $code = Artisan::call('plexus:settings', ['flow' => $flow] + $arguments);

        return [$code, trim(Artisan::output())];
    }

    // Fails without: Mode::of() answering trial where given() finds none.
    public function test_a_trigger_nobody_set_reads_as_trial(): void
    {
        $flow = $this->listening(mode: null);

        $this->assertSame([null, 'trial'], $this->modes($flow));
    }

    /** @return array<string, array{string}> */
    public static function everyMode(): array
    {
        return ['on' => ['on'], 'off' => ['off'], 'trial' => ['trial']];
    }

    // Fails without: given() reading settings.trigger, and of() answering what it found.
    #[DataProvider('everyMode')]
    public function test_a_mode_given_to_this_trigger_is_read(string $mode): void
    {
        $flow = $this->listening(mode: null);

        Mode::set($flow, $this->trigger($flow), $mode);

        $this->assertSame([$mode, $mode], $this->modes($flow));
    }

    // Fails without: given() comparing the setting's mark with the trigger's.
    public function test_a_mode_given_to_another_trigger_reads_as_trial(): void
    {
        $flow = $this->listening(mode: null);
        $flow->update(['settings' => ['trigger' => ['listens' => self::MARK, 'mode' => 'on']]]);

        $this->assertSame([null, 'trial'], $this->modes($flow));
    }

    /** @return array<string, array{string}> */
    public static function unreadableSettings(): array
    {
        return [
            'null' => ['null'],
            'settings that are a string' => ['"on"'],
            'settings that are a list' => ['["on"]'],
            'null for the trigger' => ['{"trigger":null}'],
            'a string' => ['{"trigger":"on"}'],
            'a list' => ['{"trigger":["MARK","on"]}'],
            'no keys' => ['{"trigger":{}}'],
            'no mark' => ['{"trigger":{"mode":"on"}}'],
            'a mark that is a list' => ['{"trigger":{"listens":["MARK"],"mode":"on"}}'],
            'no mode' => ['{"trigger":{"listens":"MARK"}}'],
            'a mode that is a list' => ['{"trigger":{"listens":"MARK","mode":["on"]}}'],
            'a mode that is true' => ['{"trigger":{"listens":"MARK","mode":true}}'],
            'an unknown mode' => ['{"trigger":{"listens":"MARK","mode":"later"}}'],
        ];
    }

    // Fails without: given() asking the shape of the setting as stored, each key of it and the mode among Mode::ALL.
    #[DataProvider('unreadableSettings')]
    public function test_a_stored_setting_that_cannot_be_read_gives_no_mode(string $stored): void
    {
        $flow = $this->listening(mode: null);
        $mark = $this->trigger($flow)->mark();
        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['settings' => str_replace('MARK', $mark, $stored)]);

        $this->assertSame([null, 'trial'], $this->modes($flow));
    }

    // Fails without: given() comparing the trigger's mark alone, and nothing else of the version.
    public function test_a_new_version_with_the_same_trigger_stays_on(): void
    {
        $flow = $this->listening();

        $this->draftAnother($flow)->activate();

        $this->assertNotSame($this->version->getKey(), $flow->fresh()->active_version_id);
        $this->assertSame(['on', 'on'], $this->modes($flow));
    }

    // Fails without: given() comparing the setting's mark with the new trigger's, which holds one more event.
    public function test_a_new_version_whose_trigger_differs_watches_again(): void
    {
        $flow = $this->listening();

        $this->draftAnother($flow, ['created', 'updated', 'deleted'])->activate();

        $this->assertSame([null, 'trial'], $this->modes($flow));
    }

    /** @return array{Flow, Version} a flow whose active version listens otherwise, and the one whose trigger was on */
    private function givenWay(?string $mode = 'on'): array
    {
        $flow = $this->listening(mode: $mode);
        $first = $flow->activeVersion;
        $this->draftAnother($flow, ['deleted'])->activate();

        return [$flow->fresh(), $first->fresh()];
    }

    // Fails without: Mode::comesOn(), on for a trigger that was given `on` and gave way to another
    public function test_an_earlier_version_whose_trigger_was_on_comes_on_at_its_activation(): void
    {
        [$flow, $first] = $this->givenWay();

        $this->assertTrue(Mode::comesOn($flow, $first, $this->registry()));
        $first->activate();
        $this->assertSame(['on', 'on'], $this->modes($flow));
        $flow->fresh()->forceFill(['active_version_id' => null])->save();
        $this->assertTrue(Mode::comesOn($flow->fresh(), $first->fresh(), $this->registry()));
    }

    // Fails without: the active version's mark compared in comesOn(), for a trigger that is on already
    public function test_a_version_with_the_trigger_that_is_on_already_does_not_come_on(): void
    {
        $flow = $this->listening();
        $next = $this->draftAnother($flow);

        $this->assertFalse(Mode::comesOn($flow->fresh(), $next, $this->registry()));
        $this->assertFalse(Mode::comesOn($flow->fresh(), $flow->activeVersion, $this->registry()));
    }

    // Fails without: Mode::of() asked by comesOn(), which reads off, trial, none and a source that differs
    public function test_a_version_whose_trigger_would_not_be_on_does_not_come_on(): void
    {
        foreach (['off', 'trial', null] as $mode) {
            [$flow, $first] = $this->givenWay($mode);
            $this->assertFalse(Mode::comesOn($flow, $first, $this->registry()), (string) $mode);
            $flow->delete();
        }

        [$flow, $first] = $this->givenWay();
        $this->assertFalse(Mode::comesOn($flow, $flow->activeVersion, $this->registry()));
        $this->otherFields();
        $this->assertFalse(Mode::comesOn($flow, $first, $this->registry()));
    }

    // Fails without: comesOn() answering for the active version by its id, before the migration and that version are read
    public function test_that_the_active_version_does_not_come_on_is_told_with_no_statement(): void
    {
        $flow = $this->listening()->fresh();
        $active = Version::query()->find($flow->active_version_id);
        $sent = 0;
        DB::listen(function () use (&$sent) {
            $sent++;
        });

        $this->assertFalse(Mode::comesOn($flow, $active, $this->registry()));
        $this->assertSame(0, $sent);
    }

    // Fails without: Listener::migrated() asked by comesOn()
    public function test_without_the_migration_no_version_comes_on(): void
    {
        [$flow, $first] = $this->givenWay();

        $this->assertFalse($this->withoutChainMigration(fn () => Mode::comesOn($flow, $first, $this->registry())));
    }

    // Fails without: plexus:activate asking comesOn() before it activates
    public function test_the_activating_command_says_that_the_trigger_is_on_where_it_comes_on(): void
    {
        $this->givenWay();
        $said = 'Its trigger is on: it starts runs from now on.';

        $this->artisan('plexus:activate', ['flow' => 'follow-up', 'version' => 1])->expectsOutput($said)->assertExitCode(0);
        $this->artisan('plexus:activate', ['flow' => 'follow-up', 'version' => 1])->doesntExpectOutput($said)->assertExitCode(0);
        $this->artisan('plexus:activate', ['flow' => 'follow-up', 'version' => 2])->doesntExpectOutput($said)->assertExitCode(0);
    }

    // Fails without: the queue asked before the console promises runs
    public function test_activating_where_the_queue_starts_no_run_says_so_and_starts_none(): void
    {
        Queue::fake();
        $this->givenWay();
        config(['plexus.queue.connection' => 'sync']);

        $this->artisan('plexus:activate', ['flow' => 'follow-up', 'version' => 1])
            ->expectsOutput('Its trigger is on. '.Mode::NO_RUNS)
            ->doesntExpectOutputToContain('it starts runs from now on')
            ->assertExitCode(0);

        Order::create(['status' => 'new', 'total' => 129.5]);
        $this->assertSame(0, Run::count());
        // The trigger is on all the while, so the first event after the queue is mended starts a run.
        config(['plexus.queue.connection' => 'database']);
        Order::create(['status' => 'new', 'total' => 129.5]);
        $this->assertSame(1, Run::count());
    }

    // Fails without: plexus:activate handing the kind of the version's trigger to Mode::noRuns().
    public function test_activating_a_flow_trigger_where_the_queue_starts_no_run_says_the_flows_sentence(): void
    {
        Flow::create(['slug' => 'first', 'name' => 'First']);
        $flow = $this->listeningToFlow();
        Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'By hand.']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]], $this->registry()))->activate();
        config(['plexus.queue.connection' => 'sync']);

        $this->artisan('plexus:activate', ['flow' => 'after', 'version' => 1])
            ->expectsOutput('Its trigger is on. '.Mode::NO_RUNS_FLOW)
            ->assertExitCode(0);
    }

    // Fails without: the old line kept for a queue that works
    public function test_the_console_promises_runs_where_the_queue_starts_them(): void
    {
        $this->givenWay();

        $this->artisan('plexus:activate', ['flow' => 'follow-up', 'version' => 1])
            ->expectsOutput('Its trigger is on: it starts runs from now on.')
            ->doesntExpectOutputToContain(Mode::NO_RUNS)
            ->assertExitCode(0);
    }

    // Fails without: the active version told by its id in staysOff()
    public function test_that_the_active_version_does_not_stay_off_is_told_with_no_statement(): void
    {
        $flow = $this->listening(mode: 'off')->fresh();
        $active = Version::query()->find($flow->active_version_id);
        $sent = 0;
        DB::listen(function () use (&$sent) {
            $sent++;
        });

        $this->assertFalse(Mode::staysOff($flow, $active));
        $this->assertSame(0, $sent);
    }

    // Fails without: Listener::migrated() asked by staysOff()
    public function test_without_the_migration_no_version_stays_off(): void
    {
        [$flow, $first] = $this->givenWay('off');

        $this->assertTrue(Mode::staysOff($flow, $first));
        $this->assertFalse($this->withoutChainMigration(fn () => Mode::staysOff($flow, $first)));
    }

    /** @return array<string, array{?string, string}> the mode given, and the one read while the source differs */
    public static function modesWhileTheSourceDiffers(): array
    {
        return ['on' => ['on', 'trial'], 'off' => ['off', 'off'], 'trial' => ['trial', 'trial'], 'none given' => [null, 'trial']];
    }

    // Fails without: of() asking Trigger::differs() of a trigger that is on, and of no other.
    #[DataProvider('modesWhileTheSourceDiffers')]
    public function test_other_registered_fields_return_a_trigger_that_is_on_to_trial_and_leave_one_that_is_off(?string $mode, string $read): void
    {
        $flow = $this->listening(mode: $mode);

        $this->otherFields();

        $this->assertSame([$mode, $read], $this->modes($flow));
    }

    /** @return array<string, array{?string, ?string, string}> the version declared, the one later, the mode read */
    public static function eventVersions(): array
    {
        return ['another version' => ['1', '2', 'trial'], 'the same version' => ['1', '1', 'on'], 'none declared' => [null, null, 'on']];
    }

    // Fails without: an event's version being the one declared alone, which of() compares through Trigger::differs().
    #[DataProvider('eventVersions')]
    public function test_an_event_registered_otherwise_reads_as_trial_only_where_its_declared_version_differs(?string $version, ?string $later, string $mode): void
    {
        $flow = $this->listeningToEvent(version: $version);

        $this->registry()->event('order-paid', Order::class, fn () => ['other' => 1], $later);

        $this->assertSame(['on', $mode], $this->modes($flow));
    }

    // Fails without: whyNot() refusing on, and on alone, while the source differs.
    public function test_on_cannot_be_set_then_and_off_and_trial_can(): void
    {
        $trigger = $this->trigger($this->listening());
        $why = fn () => array_map(fn (string $mode) => Mode::whyNot($trigger, $mode, $this->registry()), Mode::ALL);
        $this->assertSame([null, null, null], $why());

        $this->otherFields();

        $this->assertSame([Mode::FIXED, null, null], $why());
    }

    /** @return array<string, array{mixed, list<string>}> */
    public static function unsoundSettings(): array
    {
        $object = 'settings.trigger must be an object';
        $mark = 'settings.trigger.listens must be 64 hexadecimal characters';
        $mode = 'settings.trigger.mode must be on, off or trial';

        return [
            'null' => [null, [$object]],
            'a string' => ['on', [$object]],
            'a list' => [[self::MARK, 'on'], [$object]],
            'nothing in it' => [[], [$mark, $mode]],
            'another key' => [['listens' => self::MARK, 'mode' => 'on', 'since' => 1], ['settings.trigger.since is not a known key']],
            'no mark' => [['mode' => 'on'], [$mark]],
            'a mark that is a number' => [['listens' => 64, 'mode' => 'on'], [$mark]],
            'a mark that is a list' => [['listens' => [self::MARK], 'mode' => 'on'], [$mark]],
            'a mark one short' => [['listens' => substr(self::MARK, 1), 'mode' => 'on'], [$mark]],
            'a mark in capitals' => [['listens' => strtoupper(self::MARK), 'mode' => 'on'], [$mark]],
            'a mark with a line end' => [['listens' => self::MARK."\n", 'mode' => 'on'], [$mark]],
            'no mode' => [['listens' => self::MARK], [$mode]],
            'another mode' => [['listens' => self::MARK, 'mode' => 'later'], [$mode]],
            'a mode that is true' => [['listens' => self::MARK, 'mode' => true], [$mode]],
        ];
    }

    // Fails without: Settings::problems() asking the trigger's shape, its keys, its mark and its mode.
    #[DataProvider('unsoundSettings')]
    public function test_an_unsound_setting_is_refused_with_its_sentences(mixed $trigger, array $problems): void
    {
        $this->assertSame($problems, Settings::problems(['trigger' => $trigger]));
    }

    // Fails without: trigger among the keys Settings knows.
    public function test_a_sound_setting_is_saved_and_written_as_an_object(): void
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support', 'settings' => ['time_limit' => 30]]);

        $flow->update(['settings' => ['time_limit' => 30, 'trigger' => ['listens' => self::MARK, 'mode' => 'off']]]);

        $said = '{"time_limit":30,"trigger":{"listens":"'.self::MARK.'","mode":"off"}}';
        $this->assertSameStored($said, DB::table('plexus_flows')->where('id', $flow->getKey())->value('settings'));
        $this->assertSameStored($said, json_encode(Settings::written($flow->fresh()->settings)));
    }

    // Fails without: each save merging its own keys into the settings as stored, and each stamp hashing its keys alone.
    public function test_a_save_of_the_times_and_a_save_of_the_fences_keep_the_mode(): void
    {
        $flow = $this->listening(mode: null);
        $time = ['name' => 'monday', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => ['text' => 'Hi'], 'on' => true];
        $budget = ['day' => 1.0, 'month' => 10.5, 'usd_rate' => 1, 'currency' => 'EUR'];
        $flow->update(['settings' => ['budget' => $budget, 'schedules' => [$time]]]);
        $stamps = fn () => [TriggerResource::stamp($flow->fresh()), FenceWriting::stamp($flow->fresh())];
        [$times, $fences] = $before = $stamps();

        Mode::set($flow->fresh(), $this->trigger($flow), 'on');
        $given = $flow->fresh()->setting('trigger');

        $this->assertSame($before, $stamps());
        $this->assertSame(200, (new ScheduleWriting)->save($flow, [['on' => false] + $time], $times)[0]);
        $this->assertSame(200, (new FenceWriting)->save($flow, ['budget' => $budget, 'time_limit' => 60], $fences)[0]);
        $flow = $flow->fresh();
        $this->assertSame([false, 60], [$flow->setting('schedules.0.on'), $flow->setting('time_limit')]);
        $this->assertSame($given, $flow->setting('trigger'));
        $this->assertSame(['on', 'on'], $this->modes($flow));
    }

    // Fails without: the command putting the file's settings in place of the whole object, the mode included.
    public function test_a_settings_file_without_the_key_returns_the_trigger_to_watching(): void
    {
        $flow = $this->listening();

        $this->assertSame([0, 'follow-up settings replaced.'], $this->command(['file' => $this->tmp(['time_limit' => 60])]));

        $this->assertSame(['time_limit' => 60], $flow->fresh()->settings);
        $this->assertSame([null, 'trial'], $this->modes($flow));
    }

    // Fails without: Mode::set() saving through the model, whose save asks the host's checks.
    public function test_the_hosts_settings_check_is_asked_of_a_mode_change_and_its_refusal_keeps_the_mode(): void
    {
        $flow = $this->listening(mode: 'off');
        $asked = [];
        $this->plexus()->settingsCheck(function (array $settings) use (&$asked) {
            $asked[] = $settings['trigger']['mode'];

            return ['No trigger may be on here.'];
        });

        try {
            Mode::set($flow, $this->trigger($flow), 'on');
            $this->fail('The refused mode was saved.');
        } catch (HostRefusedSettings $refused) {
            $this->assertSame(['No trigger may be on here.'], $refused->problems());
        }

        $this->assertSame(['on'], $asked);
        $this->assertSame(['off', 'off'], $this->modes($flow));
    }

    // Fails without: Mode::set() saving through the model, and trigger among the keys FenceResource tells of.
    public function test_setting_the_mode_is_in_the_history_with_who_made_it(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $flow = $this->listening(mode: null);
        $flow->update(['settings' => ['time_limit' => 30]]);
        SettingsChange::query()->delete();
        $trigger = $this->trigger($flow);
        $given = ['listens' => $trigger->mark(), 'mode' => 'on'];

        SettingsAuthor::as('dashboard', 'ona', fn () => Mode::set($flow, $trigger, 'on'));

        $change = SettingsChange::query()->sole();
        $this->assertSame(['dashboard', 'ona'], [$change->via, $change->actor]);
        $this->assertSameStored([['time_limit' => 30], ['time_limit' => 30, 'trigger' => $given]], [$change->before, $change->after]);
        $this->assertSameStored(
            [['key' => 'trigger', 'was' => null, 'became' => $given]],
            $this->getJson('/plexus/api/flows/follow-up/settings-changes')->assertOk()->json('data.0.changes'),
        );
    }

    // Fails without: the saved hook calling Listeners::watchAgain() for a mode that became trial.
    public function test_the_mode_becoming_trial_starts_the_counter_again(): void
    {
        $this->freezeSecond();
        $flow = $this->listening();
        $this->sevenWatched($flow);

        Mode::set($flow, $this->trigger($flow), 'trial');

        $this->assertSame([0, now()->toDateTimeString()], $this->watched($flow));
    }

    /** @return array<string, array{?array<string, mixed>}> */
    public static function settingsThatNoLongerCount(): array
    {
        return [
            'no settings' => [null],
            'the key taken away' => [['time_limit' => 60]],
            'on, for another trigger' => [['trigger' => ['listens' => self::MARK, 'mode' => 'on']]],
            'off, for another trigger' => [['trigger' => ['listens' => self::MARK, 'mode' => 'off']]],
        ];
    }

    // Fails without: the saved hook asking Mode::given() of the active version's trigger, whatever mode is stored.
    #[DataProvider('settingsThatNoLongerCount')]
    public function test_a_setting_that_no_longer_counts_for_the_trigger_starts_the_counter_again(?array $settings): void
    {
        $this->freezeSecond();
        $flow = $this->listening();
        $this->sevenWatched($flow);

        $flow->update(['settings' => $settings]);

        $this->assertSame([0, now()->toDateTimeString()], $this->watched($flow));
    }

    // Fails without: the saved hook asking whether settings.trigger changed, and whether the mode given is on or off.
    public function test_turning_on_keeps_the_kept_firings_and_the_counter(): void
    {
        $flow = $this->listening(mode: 'trial');
        $this->sevenWatched($flow);
        Firing::create([
            'flow_id' => $flow->getKey(), 'version_id' => $this->version->getKey(), 'kind' => 'record', 'source' => 'orders',
            'event' => 'created', 'input' => ['id' => 1], 'state' => Firing::TRIAL,
        ]);

        // The same trigger and mode given again, its keys in another order, is no change of it.
        $flow->update(['settings' => ['time_limit' => 30, 'trigger' => array_reverse($flow->setting('trigger'), true)]]);
        foreach (['on', 'off', 'on'] as $mode) {
            Mode::set($flow, $this->trigger($flow), $mode);
            $this->assertSame([7, '2026-12-01 08:00:00'], $this->watched($flow), $mode);
        }

        $this->assertSame(1, Firing::query()->where('flow_id', $flow->getKey())->count());
    }

    // Fails without: the saved hook asking whether settings.trigger changed ahead of the version and of the migration.
    public function test_only_a_change_of_the_trigger_reads_the_active_version_and_asks_for_the_migration(): void
    {
        $listens = $this->listening(mode: 'trial');
        $plain = Flow::create(['slug' => 'plain', 'name' => 'Plain', 'settings' => ['time_limit' => 30]]);
        $asked = 0;
        $this->app->bind(Listener::MIGRATED, function () use (&$asked) {
            $asked++;

            return true;
        });
        $sent = [];
        DB::listen(function ($query) use (&$sent) {
            $sent[] = preg_replace('/^(\w+).*?(plexus_\w+).*$/s', '$1 $2', $query->sql);
        });

        Flow::create(['slug' => 'new', 'name' => 'New', 'settings' => ['time_limit' => 30]]);
        $plain->update(['settings' => ['time_limit' => 60]]);
        $plain->update(['settings' => null]);
        $listens->update(['settings' => ['time_limit' => 60] + $listens->settings]);
        $plain->update(['settings' => ['trigger' => ['listens' => self::MARK, 'mode' => 'trial']]]);

        $save = ['update plexus_flows', 'insert plexus_settings_changes'];
        $this->assertSame(['insert plexus_flows', 'insert plexus_settings_changes', ...$save, ...$save, ...$save, ...$save], $sent);
        $this->assertSame(0, $asked);

        $sent = [];
        $listens->update(['settings' => ['trigger' => ['mode' => 'on'] + $listens->setting('trigger')]]);
        $this->assertSame([0, [...$save, 'select plexus_versions']], [$asked, $sent]);

        $sent = [];
        $listens->update(['settings' => ['trigger' => ['mode' => 'trial'] + $listens->setting('trigger')]]);
        $this->assertSame([1, [...$save, 'select plexus_versions', 'update plexus_listeners']], [$asked, $sent]);
    }

    // Fails without: Listener::migrated() asked before the saved hook writes to plexus_listeners, and before what waits is read.
    public function test_without_the_migration_a_mode_that_becomes_trial_is_saved(): void
    {
        Exceptions::fake();
        $this->registry()->record('orders', Order::class, ['id']);

        $modes = $this->withoutChainMigration(function () {
            $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
            $version = $this->draftAnother($flow);
            // By its id alone: activate() refuses such a version here.
            $flow->update(['active_version_id' => $version->getKey()]);
            Mode::set($flow, Trigger::of($version), 'trial');

            return $this->modes($flow);
        });

        Exceptions::assertNothingReported();
        $this->assertSame(['trial', 'trial'], $modes);
    }

    // Fails without: a file's settings holding the mode, which counts here only for a trigger of the same mark.
    public function test_a_flow_file_carries_the_mode_and_an_import_that_makes_the_flow_takes_it(): void
    {
        $flow = $this->listening();
        $file = json_decode(json_encode($this->plexus()->export($flow->activeVersion)), true);
        $this->assertSameStored(['listens' => $this->trigger($flow)->mark(), 'mode' => 'on'], $file['flow']['settings']['trigger']);
        $imported = function (string $slug) use ($file): Flow {
            $version = $this->plexus()->import(['flow' => ['slug' => $slug] + $file['flow']] + $file);
            $version->activate();

            return $version->flow;
        };

        $this->assertSame(['on', 'on'], $this->modes($imported('same-fields')));

        $this->otherFields();
        $this->assertSame([null, 'trial'], $this->modes($imported('other-fields')));
    }

    // Fails without: an import asking Settings::problems() of the trigger too.
    public function test_a_file_with_an_unsound_mode_is_refused_with_its_sentence(): void
    {
        $file = json_decode(json_encode($this->plexus()->export($this->listening()->activeVersion)), true);
        $file['flow']['slug'] = 'second';
        $file['flow']['settings']['trigger']['mode'] = 'later';

        try {
            $this->plexus()->import($file);
            $this->fail('The unsound mode was taken.');
        } catch (InvalidGraph $refused) {
            $this->assertSame(['settings.trigger.mode must be on, off or trial'], $refused->problems());
        }

        $this->assertNull(Flow::bySlug('second'));
    }

    // Fails without: the command's --trigger, which sets the mode as the console and says so.
    #[DataProvider('everyMode')]
    public function test_the_command_sets_the_mode_and_says_so(string $mode): void
    {
        $flow = $this->listening(mode: null);

        $this->assertSame([0, "The trigger of follow-up is {$mode}."], $this->command(['--trigger' => $mode]));

        $this->assertSame([$mode, $mode], $this->modes($flow));
        $change = SettingsChange::query()->sole();
        $this->assertSame(['console', null], [$change->via, $change->actor]);
    }

    // Fails without: what waits settled as the command sets the mode, once the flow's row is let go
    public function test_the_command_settles_what_waits_as_it_sets_the_mode(): void
    {
        $flow = $this->listening(coalesce: 30);
        $outside = DB::connection()->transactionLevel();
        $states = $levels = [];
        DB::beforeExecuting(function (string $sql) use (&$levels) {
            // What settles them: a delete, or the update that records them. An event's own update of the one that waits
            // sets its version first.
            if (preg_match('/^(delete) .*plexus_firings|^(update) .*plexus_firings. set .state./', $sql, $verb) === 1) {
                $levels[$verb[1] ?: $verb[2]][] = DB::connection()->transactionLevel();
            }
        });
        foreach (['trial', 'off'] as $mode) {
            $this->command(['--trigger' => 'on']);
            Order::create(['status' => 'open', 'total' => 1]);
            $this->command(['--trigger' => $mode]);
            $states[$mode] = Firing::query()->orderBy('id')->pluck('state')->all();
        }

        $this->assertSame(['trial' => ['trial'], 'off' => ['trial']], $states);
        // The update of those recorded goes in a transaction of its own that holds the flow's row first, but on SQLite.
        $held = DB::connection()->getDriverName() === 'sqlite' ? 0 : 1;
        $this->assertSame(['update' => [$outside + $held], 'delete' => [$outside]], array_map(fn (array $at) => array_values(array_unique($at)), $levels));
        $this->assertSame(1, $this->watched($flow)[0]);

        $this->command(['--trigger' => 'on']);
        $this->travel(31)->seconds();
        $this->assertSame([], array_filter($this->app->make(Pending::class)->sweep()));
        $this->assertSame(0, Run::query()->count());
    }

    // Fails without: of() answering trial for a flow trigger nobody set, and reading a mode given to it.
    public function test_a_flow_triggers_mode_is_trial_until_one_is_given(): void
    {
        Flow::create(['slug' => 'first', 'name' => 'First']);
        $flow = $this->listeningToFlow(mode: null);
        $read = [$this->modes($flow)];

        foreach (Mode::ALL as $mode) {
            Mode::set($flow->fresh(), $this->trigger($flow), $mode);
            $read[] = $this->modes($flow);
        }

        $this->assertSame([[null, 'trial'], ['on', 'on'], ['off', 'off'], ['trial', 'trial']], $read);
    }

    // Fails without: whyNot() answering GONE for `on`, and for `on` alone, while no flow has the slug.
    public function test_on_cannot_be_set_while_the_flow_is_gone_and_off_and_trial_can(): void
    {
        $trigger = $this->trigger($this->listeningToFlow(mode: null));

        $this->assertSame([Mode::GONE, null, null], array_map(fn (string $mode) => Mode::whyNot($trigger, $mode, $this->registry()), Mode::ALL));
        $flow = Flow::query()->where('slug', 'after')->sole();
        foreach (['on' => 'trial', 'off' => 'off'] as $given => $read) {
            Mode::set($flow->fresh(), $trigger, $given);
            $this->assertSame([$given, $read], $this->modes($flow));
        }
    }

    // Fails without: a flow trigger's difference asked of the flows as they are now.
    public function test_a_flow_made_again_under_the_slug_lets_it_be_turned_on(): void
    {
        $trigger = $this->trigger($this->listeningToFlow(mode: null));
        $this->assertSame(Mode::GONE, Mode::whyNot($trigger, Mode::ON, $this->registry()));

        Flow::create(['slug' => 'first', 'name' => 'First']);
        $this->app->forgetScopedInstances();

        $this->assertNull(Mode::whyNot($trigger, Mode::ON, $this->registry()));
    }

    // Fails without: the command taking a flow trigger as it takes a record's.
    public function test_the_command_sets_and_says_the_mode_of_a_flow_trigger(): void
    {
        Flow::create(['slug' => 'first', 'name' => 'First']);
        $flow = $this->listeningToFlow(mode: null);

        $this->assertSame([0, 'The trigger of after is on.'], $this->command(['--trigger' => 'on'], 'after'));
        $this->assertSame(['on', 'on'], $this->modes($flow));
    }

    // Fails without: the sentence of the flow's kind, which names the process that ended the run.
    public function test_a_flow_trigger_on_a_queue_that_plays_at_once_says_its_own_sentence(): void
    {
        config(['plexus.queue.connection' => 'sync']);

        $this->assertSame([
            'The trigger cannot start a run on this host: its queue would play the run inside the process that ended the run it listens to.',
            Mode::NO_RUNS,
        ], [Mode::noRuns('flow'), Mode::noRuns('record')]);
    }

    // Fails without: noRuns() answering null for a mail before it asks whether a worker plays the queue.
    public function test_a_mail_trigger_names_no_reason_on_a_host_with_no_worker(): void
    {
        config(['plexus.queue.connection' => 'sync']);

        $this->assertSame([null, Mode::NO_RUNS], [Mode::noRuns('mail'), Mode::noRuns('record')]);
    }

    // Fails without: the mail's row in Trigger::KINDS, which gives whyNot() a trigger to refuse.
    public function test_a_mail_trigger_whose_mailbox_is_gone_cannot_be_turned_on(): void
    {
        $trigger = $this->trigger($this->listeningToMail(mode: null));
        $this->app->forgetInstance(Registry::class);

        $this->assertSame([Mode::FIXED, null, null], array_map(fn (string $mode) => Mode::whyNot($trigger, $mode, $this->registry()), Mode::ALL));
    }

    // Fails without: differs() reading the registry as it is now for a mail.
    public function test_a_mail_trigger_can_be_turned_on_once_its_mailbox_is_registered_again(): void
    {
        $trigger = $this->trigger($this->listeningToMail(mode: null));
        $this->app->forgetInstance(Registry::class);
        $this->assertSame(Mode::FIXED, Mode::whyNot($trigger, Mode::ON, $this->registry()));

        $this->registry()->mailbox('support');

        $this->assertNull(Mode::whyNot($trigger, Mode::ON, $this->registry()));
    }

    // Fails without: each refusal of --trigger ahead of the save.
    public function test_the_command_refuses_what_cannot_be_set_and_changes_nothing(): void
    {
        $flow = $this->listening(mode: 'off');
        Flow::create(['slug' => 'empty', 'name' => 'Empty']);
        $this->flowAt(['type' => 'trigger.manual'], null, 'by-hand');
        $file = $this->tmp(['time_limit' => 60]);
        $none = " has no active version that starts at a record, an event, the end of a flow's run or a mail.";

        $this->assertSame([1, 'Give a file or --trigger, not both.'], $this->command(['file' => $file, '--trigger' => 'on']));
        $this->assertSame([1, '--trigger takes on, off or trial.'], $this->command(['--trigger' => 'ON']));
        $this->assertSame([1, '--trigger takes on, off or trial.'], $this->command(['--trigger' => '']));
        $this->assertSame([1, 'empty'.$none], $this->command(['--trigger' => 'on'], 'empty'));
        $this->assertSame([1, 'by-hand'.$none], $this->command(['--trigger' => 'on'], 'by-hand'));
        $this->otherFields();
        $this->assertSame([1, Mode::FIXED], $this->command(['--trigger' => 'on']));

        $this->assertSame('off', $this->modes($flow)[0]);
        $this->assertSame(1, SettingsChange::query()->count());
    }

    /** Runs $change once the command has read the flow, as another process would between its read and its save. */
    private function betweenTheReadAndTheSave(callable $change): void
    {
        $read = false;
        Flow::retrieved(function () use (&$read, $change) {
            if (! $read) {
                $read = true;
                $change();
            }
        });
    }

    // Fails without: the command reading the flow's row again in its transaction, and saving that row.
    public function test_the_command_keeps_what_was_saved_after_it_read_the_flow(): void
    {
        $flow = $this->listening(mode: 'off');
        $trigger = $flow->setting('trigger');
        $this->betweenTheReadAndTheSave(fn () => DB::table('plexus_flows')->where('id', $flow->getKey())
            ->update(['settings' => json_encode(['time_limit' => 60, 'trigger' => $trigger])]));

        $this->assertSame([0, 'The trigger of follow-up is on.'], $this->command(['--trigger' => 'on']));

        $this->assertSameStored(['time_limit' => 60, 'trigger' => ['listens' => $trigger['listens'], 'mode' => 'on']], $flow->fresh()->settings);
    }

    // Fails without: the command asking the refusals of the row it read again, and of that row's active version.
    public function test_the_command_refuses_by_the_version_that_is_active_at_its_save(): void
    {
        $flow = $this->listening(mode: 'off');
        $this->betweenTheReadAndTheSave(fn () => DB::table('plexus_flows')->where('id', $flow->getKey())->update(['active_version_id' => null]));

        $this->assertSame(
            [1, "follow-up has no active version that starts at a record, an event, the end of a flow's run or a mail."],
            $this->command(['--trigger' => 'on']),
        );

        $this->assertSame('off', $flow->fresh()->setting('trigger.mode'));
    }

    // Fails without: the command printing the problems of a save that is refused, the host's and the package's alike.
    public function test_the_command_prints_why_a_mode_was_not_saved(): void
    {
        $flow = $this->listening(mode: 'off');
        $this->plexus()->settingsCheck(fn () => ['Nobody sets a trigger here.', 'Ask Ona.']);
        $this->assertSame([1, "Nobody sets a trigger here.\nAsk Ona."], $this->command(['--trigger' => 'on']));

        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['settings' => '{"mystery":1}']);
        $this->assertSame([1, 'settings.mystery is not a known key'], $this->command(['--trigger' => 'on']));
    }

    // Fails without: the command asking whether --trigger was given, since one with no value reads as null.
    public function test_the_command_refuses_the_option_without_a_mode_and_keeps_the_settings(): void
    {
        $flow = $this->listening();
        $file = $this->tmp(['time_limit' => 60]);
        $refused = fn (string $line) => [Artisan::call($line), trim(Artisan::output())];

        $this->assertSame([1, '--trigger takes on, off or trial.'], $refused('plexus:settings follow-up --trigger'));
        $this->assertSame([1, 'Give a file or --trigger, not both.'], $refused("plexus:settings follow-up {$file} --trigger"));

        $this->assertSame($flow->settings, $flow->fresh()->settings);
    }

    // Fails without: the command printing the settings where neither a file nor --trigger is given.
    public function test_the_command_without_the_option_prints_the_settings_with_the_trigger(): void
    {
        $flow = $this->listening();

        [$code, $printed] = $this->command([]);

        $this->assertSame(0, $code);
        $this->assertSame($flow->settings, json_decode($printed, true));
    }
}
