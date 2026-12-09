<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\SettingsChange;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A flow's settings and their history keep a whole float's fraction and an empty map as an object, as the page wrote them. */
class SettingsKeepJsonTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

    /** The settings of the site's `news` flow, the shape that lost: floats, an empty `refused` and an empty `input`. */
    private const RAW = '{"time_limit":30,"budget":{"day":1.0,"month":2.50,"usd_rate":1e2,"currency":"EUR"},"limits":[{"name":"a","max":5,"per_hours":1,"by":"caller"}],"refused":{},"schedules":[{"name":"morning","cron":"0 8 * * 1","timezone":"UTC","input":{},"on":true}]}';

    private function rawRow(string $settings, string $slug = 'support'): Flow
    {
        DB::table('plexus_flows')->insert(['slug' => $slug, 'name' => ucfirst($slug), 'settings' => $settings, 'created_at' => now(), 'updated_at' => now()]);

        return Flow::bySlug($slug);
    }

    private function column(Flow $flow): mixed
    {
        return json_decode((string) DB::table('plexus_flows')->where('id', $flow->id)->value('settings'), false);
    }

    private function checkCounter(): \Closure
    {
        $asked = 0;
        $this->app->make(Plexus::class)->settingsCheck(function () use (&$asked) {
            $asked++;

            return [];
        });

        return function () use (&$asked) {
            return $asked;
        };
    }

    public function test_a_save_that_changes_one_setting_keeps_every_float_and_every_known_empty_map_as_written()
    {
        $flow = $this->rawRow(self::RAW);

        $flow->update(['settings' => array_replace($flow->settings, ['time_limit' => 60])]);

        $stored = $this->column($flow);
        $this->assertSame(60, $stored->time_limit);
        $this->assertSame(1.0, $stored->budget->day);
        $this->assertSame(2.5, $stored->budget->month);
        $this->assertSame(100.0, $stored->budget->usd_rate);
        $this->assertSame(5, $stored->limits[0]->max);
        $this->assertInstanceOf(\stdClass::class, $stored->refused);
        $this->assertInstanceOf(\stdClass::class, $stored->schedules[0]->input);
    }

    public function test_the_site_row_is_healed_by_a_real_change_and_the_stamp_of_what_was_not_changed_does_not_move()
    {
        $site = '{"time_limit":30,"schedules":[{"name":"morning","cron":"0 8 * * 1","timezone":"UTC","input":[],"on":true}]}';

        // A fence changes: the times' stamp stays, and the input is stored {}.
        $flow = $this->rawRow($site);
        $this->assertSame([], $this->column($flow)->schedules[0]->input);
        $times = TriggerResource::stamp($flow);
        $flow->update(['settings' => array_replace($flow->settings, ['time_limit' => 60])]);
        $this->assertInstanceOf(\stdClass::class, $this->column($flow)->schedules[0]->input);
        $this->assertSame($times, TriggerResource::stamp(Flow::bySlug('support')));
        $this->assertSame([], Flow::bySlug('support')->settings['schedules'][0]['input']);

        // A time changes: the fences' stamp stays.
        $other = $this->rawRow($site, 'other');
        $fences = FenceWriting::stamp($other);
        $settings = $other->settings;
        $settings['schedules'][0]['cron'] = '0 9 * * 1';
        $other->update(['settings' => $settings]);
        $this->assertInstanceOf(\stdClass::class, $this->column($other)->schedules[0]->input);
        $this->assertSame($fences, FenceWriting::stamp(Flow::bySlug('other')));
    }

    public function test_assigning_the_same_settings_to_a_row_holding_a_float_writes_nothing()
    {
        $flow = $this->rawRow(self::RAW);
        $asked = $this->checkCounter();
        $updatedAt = Flow::bySlug('support')->updated_at;
        $this->travel(5)->minutes();

        $flow->settings = $flow->settings;
        $this->assertFalse($flow->isDirty('settings'));
        $flow->update(['settings' => $flow->settings]);

        $this->assertSame(0, SettingsChange::query()->count());
        $this->assertSame(0, $asked());
        $this->assertEquals($updatedAt, Flow::bySlug('support')->updated_at);
    }

    public function test_a_rewrite_that_only_flips_a_number_to_a_float_is_a_change_that_is_recorded_and_asked_once()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support', 'settings' => ['budget' => ['day' => 10, 'month' => 20, 'usd_rate' => 1, 'currency' => 'EUR']]]);
        $asked = $this->checkCounter();
        SettingsChange::query()->delete();

        $flow->settings = ['budget' => ['day' => 10.0, 'month' => 20, 'usd_rate' => 1, 'currency' => 'EUR']];
        $this->assertTrue($flow->isDirty('settings'));
        $flow->save();

        $this->assertSame(1, SettingsChange::query()->count());
        $this->assertSame(1, $asked());
        if (! $this->databaseComparesNumbersByValue()) {
            $this->assertSame(10.0, $this->column($flow)->budget->day);
            $this->assertSame(20, $this->column($flow)->budget->month);
        }
    }

    private const FLIPPED = ['budget' => ['day' => 10.0, 'month' => 20, 'usd_rate' => 1, 'currency' => 'EUR']];

    private function flippedTwice(): array
    {
        Flow::create(['slug' => 'support', 'name' => 'Support', 'settings' => ['budget' => ['day' => 10, 'month' => 20, 'usd_rate' => 1, 'currency' => 'EUR']]]);
        $asked = $this->checkCounter();
        SettingsChange::query()->delete();

        Flow::bySlug('support')->update(['settings' => self::FLIPPED]);
        Flow::bySlug('support')->update(['settings' => self::FLIPPED]);

        return [SettingsChange::query()->count(), $asked(), $this->column(Flow::bySlug('support'))->budget->day];
    }

    public function test_the_same_flip_saved_again_from_a_fresh_model_writes_nothing()
    {
        if ($this->databaseComparesNumbersByValue()) {
            $this->markTestSkipped('MySQL compares 2 and 2.0 as equal and keeps the stored int in the second of the row\'s last write: see the next test.');
        }

        $this->assertSame([1, 1, 10.0], $this->flippedTwice());
    }

    /**
     * Measured on MySQL 8.4: its JSON type compares 10 and 10.0 as equal, and it writes a row only when a value in it
     * changes. In the second of the row's last write `updated_at` does not move either, so the flip changes no row; in a
     * later second it moves, and the row is written with the float. The clock stands still here: on a running clock the
     * second could turn between the writes.
     */
    public function test_on_real_mysql_the_flip_is_not_stored_in_the_second_of_the_rows_last_write_and_is_stored_in_a_later_one()
    {
        if (! $this->databaseComparesNumbersByValue()) {
            $this->markTestSkipped('Only real MySQL keeps the stored int after a flip in the second of the row\'s last write.');
        }
        $this->freezeTime();

        // Each save records a row and asks the check again, and the int stays.
        $this->assertSame([2, 2, 10], $this->flippedTwice());

        $this->travel(2)->seconds();
        Flow::bySlug('support')->update(['settings' => self::FLIPPED]);
        $this->assertSame([3, 10.0], [SettingsChange::query()->count(), $this->column(Flow::bySlug('support'))->budget->day]);

        // Stored, so the same settings saved again are no change.
        Flow::bySlug('support')->update(['settings' => self::FLIPPED]);
        $this->assertSame(3, SettingsChange::query()->count());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function integerOnlySettings(): array
    {
        $valid = ['time_limit' => 30, 'breaker' => ['failures' => 3, 'window_minutes' => 5, 'rest_minutes' => 10], 'limits' => [['name' => 'a', 'max' => 5, 'per_hours' => 1, 'by' => 'caller']]];

        return [
            'time_limit' => [['time_limit' => 30.0] + $valid, 'settings.time_limit must be an integer from 1 to 600'],
            'breaker.failures' => [['breaker' => ['failures' => 3.0] + $valid['breaker']] + $valid, 'settings.breaker.failures must be an integer of at least 1'],
            'breaker.window_minutes' => [['breaker' => ['window_minutes' => 5.0] + $valid['breaker']] + $valid, 'settings.breaker.window_minutes must be an integer of at least 1'],
            'breaker.rest_minutes' => [['breaker' => ['rest_minutes' => 10.0] + $valid['breaker']] + $valid, 'settings.breaker.rest_minutes must be an integer of at least 1'],
            'limits.0.max' => [['limits' => [['max' => 5.0] + $valid['limits'][0]]] + $valid, 'settings.limits.0.max must be an integer of at least 1'],
            'limits.0.per_hours' => [['limits' => [['per_hours' => 1.0] + $valid['limits'][0]]] + $valid, 'settings.limits.0.per_hours must be an integer of at least 1'],
        ];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('integerOnlySettings')]
    public function test_a_whole_float_for_a_setting_that_must_be_an_integer_is_refused_through_the_model_and_nothing_is_stored(array $settings, string $sentence)
    {
        $valid = ['time_limit' => 30, 'breaker' => ['failures' => 3, 'window_minutes' => 5, 'rest_minutes' => 10], 'limits' => [['name' => 'a', 'max' => 5, 'per_hours' => 1, 'by' => 'caller']]];
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support', 'settings' => $valid]);
        $before = DB::table('plexus_flows')->where('id', $flow->id)->value('settings');
        SettingsChange::query()->delete();

        foreach ([fn () => $flow->update(['settings' => $settings]), fn () => Flow::create(['slug' => 'other', 'name' => 'Other', 'settings' => $settings])] as $attempt) {
            try {
                $attempt();
                $this->fail('A whole float for an integer-only setting was stored.');
            } catch (InvalidSettings $refused) {
                $this->assertContains($sentence, $refused->problems());
            }
            $flow->refresh();
        }

        $this->assertSame($before, DB::table('plexus_flows')->where('id', $flow->id)->value('settings'));
        $this->assertSame(0, SettingsChange::query()->count());
        $this->assertNull(Flow::query()->where('slug', 'other')->first());
        $this->assertSameStored($valid, Flow::bySlug('support')->settings);
    }

    public function test_a_whole_float_for_a_budget_number_is_stored_and_read_as_the_float_given()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support', 'settings' => ['budget' => ['day' => 1.0, 'month' => 20, 'usd_rate' => 1, 'currency' => 'EUR']]]);

        $this->assertSame(1.0, $this->column($flow)->budget->day);
        $this->assertSame(1.0, $flow->fresh()->settings['budget']['day']);
        $this->assertSame(1.0, $flow->fresh()->setting('budget')['day']);
        $this->assertSame(20, $flow->fresh()->settings['budget']['month']);
    }

    public function test_the_history_row_keeps_a_float_and_an_empty_map_in_before_and_after()
    {
        $flow = $this->rawRow(self::RAW);

        $flow->update(['settings' => array_replace($flow->settings, ['time_limit' => 60])]);

        $row = SettingsChange::query()->sole();
        $raw = json_decode((string) DB::table('plexus_settings_changes')->where('id', $row->id)->value('before'), false);
        $this->assertSame(1.0, $raw->budget->day);
        $this->assertInstanceOf(\stdClass::class, $raw->refused);
        $this->assertInstanceOf(\stdClass::class, $raw->schedules[0]->input);
        $after = json_decode((string) DB::table('plexus_settings_changes')->where('id', $row->id)->value('after'), false);
        $this->assertSame(1.0, $after->budget->day);
        $this->assertSame(60, $after->time_limit);
        $this->assertInstanceOf(\stdClass::class, $after->schedules[0]->input);
        $this->assertSame([], $row->after['refused']);
    }

    public function test_empty_settings_are_stored_as_an_object_and_an_empty_list_of_limits_or_schedules_stays_a_list()
    {
        Flow::create(['slug' => 'a', 'name' => 'A', 'settings' => []]);
        $this->assertSame('{}', trim((string) DB::table('plexus_flows')->where('slug', 'a')->value('settings')));

        $flow = Flow::create(['slug' => 'b', 'name' => 'B', 'settings' => ['limits' => [], 'schedules' => [], 'refused' => []]]);
        $stored = $this->column($flow);
        $this->assertSame([], $stored->limits);
        $this->assertSame([], $stored->schedules);
        $this->assertInstanceOf(\stdClass::class, $stored->refused);

        $file = tempnam(sys_get_temp_dir(), 'settings');
        file_put_contents($file, '{}');
        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->assertSame(0, Artisan::call('plexus:settings', ['flow' => 'decide', 'file' => $file]));
        @unlink($file);
        $this->assertSame('{}', trim((string) DB::table('plexus_flows')->where('slug', 'decide')->value('settings')));
    }

    public function test_the_export_and_the_settings_command_write_the_empty_maps_as_objects_on_a_row_stored_either_way_and_the_file_hash_is_the_same()
    {
        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $unhealed = '{"time_limit":30,"refused":[],"schedules":[{"name":"a","cron":"0 8 * * 1","timezone":"UTC","input":[],"on":true}]}';
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $unhealed]);

        [$hashBefore, $exportBefore, $printedBefore] = [$this->exportedHash(), $this->exportedText(), $this->printedSettings()];

        $flow = Flow::bySlug('decide');
        $flow->update(['settings' => ['time_limit' => 31] + $flow->settings]);
        $this->assertSame('{}', json_encode($this->column($flow)->refused));
        [$hashAfter, $exportAfter, $printedAfter] = [$this->exportedHash(), $this->exportedText(), $this->printedSettings()];

        $this->assertSame($hashBefore, $hashAfter, 'The file hash does not move when the row is healed.');
        foreach ([$exportBefore, $exportAfter, $printedBefore, $printedAfter] as $text) {
            $this->assertMatchesRegularExpression('/"refused":\s*\{\}/', $text);
            $this->assertMatchesRegularExpression('/"input":\s*\{\}/', $text);
        }
        $inFile = fn (string $text) => json_encode(json_decode($text, false)->flow->settings);
        $printed = fn (string $text) => json_encode(json_decode($text, false));
        $this->assertSame($inFile($exportBefore), $printed($printedBefore), 'What the export writes and what plexus:settings prints agree.');
        $this->assertSame($inFile($exportAfter), $printed($printedAfter));
    }

    private function exportedHash(): string
    {
        Artisan::call('plexus:export', ['flow' => 'decide']);

        return json_decode(Artisan::output(), true)['hash'];
    }

    /** The export as the command printed it, for the literal text of its empty maps. */
    private function exportedText(): string
    {
        Artisan::call('plexus:export', ['flow' => 'decide']);

        return Artisan::output();
    }

    private function printedSettings(): string
    {
        Artisan::call('plexus:settings', ['flow' => 'decide']);

        return Artisan::output();
    }

    public function test_the_readers_see_arrays_and_behave_alike_on_a_row_stored_with_an_object_and_with_a_list()
    {
        Queue::fake();
        $answers = [];
        foreach (['{}' => 'object', '[]' => 'list'] as $empty => $form) {
            $this->scheduled([$this->entry()], slug: 'decide');
            $row = '{"budget":{"day":1.0,"month":10.0,"currency":"USD","usd_rate":1.0},"refused":'.$empty.',"limits":[],"schedules":[{"name":"monday-morning","cron":"0 8 * * 1","timezone":"Europe/Vilnius","input":'.$empty.',"on":true}]}';
            DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $row]);
            $this->assertIsArray(Flow::bySlug('decide')->settings['refused']);

            $admission = $this->app->make(Plexus::class)->admission('decide');
            [$code, $lines] = $this->tick('2026-12-07 06:00:30');
            $answers[$form] = [$admission->admitted, $admission->reason ?? null, $code, count($lines), DB::table('plexus_runs')->count(), DB::table('plexus_runs')->value('input')];
            DB::table('plexus_runs')->delete();
            $this->travelBack();
            Flow::query()->delete();
        }

        $this->assertSame($answers['list'], $answers['object']);
        $this->assertTrue($answers['object'][0]);
        $this->assertSame(1, $answers['object'][4]);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> one position of Flow::JSON_MAPS empty, nothing else */
    public static function emptyMaps(): array
    {
        return [
            '$' => [[], '{}'],
            'budget' => [['budget' => []], '{"budget":{}}'],
            'breaker' => [['breaker' => []], '{"breaker":{}}'],
            'refused' => [['refused' => []], '{"refused":{}}'],
            'limits.*' => [['limits' => [[]]], '{"limits":[{}]}'],
            'schedules.*' => [['schedules' => [[]]], '{"schedules":[{}]}'],
            'schedules.*.input' => [['schedules' => [['input' => []]]], '{"schedules":[{"input":{}}]}'],
        ];
    }

    /**
     * Each position the model declares is pinned alone: removing any one of the seven from Flow::JSON_MAPS fails its own
     * case. The shapes are ones the rules refuse, so they are written with the model's events off; the cast and the
     * history's cast are what is under test.
     */
    #[DataProvider('emptyMaps')]
    public function test_every_declared_map_is_stored_as_an_object_in_the_row_and_in_the_history_and_written_as_one(array $settings, string $text)
    {
        $flow = Flow::withoutEvents(fn () => Flow::create(['slug' => 'support', 'name' => 'Support', 'settings' => $settings]));
        $change = SettingsChange::create(['flow_id' => $flow->id, 'via' => 'code', 'before' => $settings, 'after' => $settings]);

        $this->assertSame($text, json_encode($this->column($flow)));
        foreach (['before', 'after'] as $side) {
            $this->assertSame($text, json_encode(json_decode((string) DB::table('plexus_settings_changes')->where('id', $change->id)->value($side), false)), $side);
        }
        $this->assertSame($text, json_encode(Settings::written($settings)));
    }

    /**
     * A regression pin, green before the trait too: the breaker reads a row the same whether its empty breaker is stored
     * {} or [], and whether its numbers are stored 3 or 3.0.
     */
    public function test_the_breaker_behaves_the_same_on_a_row_stored_with_an_object_or_a_list_and_with_whole_numbers_or_floats()
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $breaker = $this->app->make(Breaker::class);
        $answers = [];
        foreach (['{}', '[]', '{"failures":3,"window_minutes":5,"rest_minutes":10}', '{"failures":3.0,"window_minutes":5.0,"rest_minutes":10.0}'] as $form) {
            Cache::flush();
            DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => '{"breaker":'.$form.'}']);
            $flow = Flow::bySlug('decide');
            $run = Run::create(['flow_id' => $flow->id, 'version_id' => $version->id, 'triggered_by' => 'api', 'status' => 'failed', 'failure' => 'provider', 'input' => [], 'started_at' => now()]);
            $seen = [$breaker->resting($flow)];
            if ($flow->setting('breaker') !== []) {
                foreach ([1, 2, 3] as $failure) {
                    $breaker->report($flow, $run);
                    $seen[] = $breaker->resting($flow);
                }
            }
            $answers[$form] = $seen;
        }

        $this->assertSame($answers['{}'], $answers['[]']);
        $this->assertSame([false], $answers['{}']);
        $this->assertSame([false, false, false, true], $answers['{"failures":3,"window_minutes":5,"rest_minutes":10}']);
        $this->assertSame($answers['{"failures":3,"window_minutes":5,"rest_minutes":10}'], $answers['{"failures":3.0,"window_minutes":5.0,"rest_minutes":10.0}']);
    }
}
