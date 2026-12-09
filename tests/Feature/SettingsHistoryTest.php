<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\SettingsChange;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tests\TestCase;

class SettingsHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = ['time_limit' => 30, 'budget' => ['day' => 0.5, 'month' => 10, 'usd_rate' => 1.08, 'currency' => 'EUR']];

    private function flow(?array $settings = null): Flow
    {
        return Flow::create(['slug' => 'support', 'name' => 'Support'] + ($settings === null ? [] : ['settings' => $settings]));
    }

    public function test_a_flow_made_with_settings_records_one_change_from_none()
    {
        $flow = $this->flow(self::SETTINGS);

        $changes = $flow->settingsChanges()->get();
        $this->assertCount(1, $changes);
        $this->assertNull($changes[0]->before);
        $this->assertSameStored(self::SETTINGS, $changes[0]->after);
        $this->assertSame('code', $changes[0]->via);
        $this->assertNull($changes[0]->actor);
        $this->assertNotNull($changes[0]->created_at);
    }

    public function test_a_flow_made_with_empty_or_null_settings_records_nothing()
    {
        $this->flow();
        Flow::create(['slug' => 'empty', 'name' => 'Empty', 'settings' => []]);
        Flow::create(['slug' => 'none', 'name' => 'None', 'settings' => null]);

        $this->assertSame(0, SettingsChange::query()->count());
    }

    public function test_a_change_of_settings_records_before_and_after()
    {
        $flow = $this->flow(self::SETTINGS);
        $flow->update(['settings' => ['time_limit' => 60]]);
        Flow::bySlug('support')->update(['settings' => ['time_limit' => 90]]);

        $changes = $flow->settingsChanges()->get();
        $this->assertCount(3, $changes);
        // Newest first.
        $this->assertSame([['time_limit' => 60], ['time_limit' => 90]], [$changes[0]->before, $changes[0]->after]);
        $this->assertSameStored([self::SETTINGS, ['time_limit' => 60]], [$changes[1]->before, $changes[1]->after]);
        $this->assertSameStored([null, self::SETTINGS], [$changes[2]->before, $changes[2]->after]);
        $this->assertSame(['time_limit' => 90], $flow->fresh()->settings);
    }

    public function test_saving_the_same_settings_in_another_key_order_records_nothing()
    {
        $monday = ['name' => 'monday', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => [], 'on' => true];
        $friday = ['name' => 'friday', 'cron' => '0 8 * * 5', 'timezone' => 'UTC', 'input' => [], 'on' => true];
        $flow = $this->flow(['time_limit' => 30, 'budget' => ['day' => 0.5, 'month' => 10, 'usd_rate' => 1.08, 'currency' => 'EUR'], 'refused' => ['rate' => 'Later.', 'budget' => 'Not today.'], 'schedules' => [$monday, $friday]]);
        $flow->update(['settings' => ['schedules' => [array_reverse($monday), $friday], 'refused' => ['budget' => 'Not today.', 'rate' => 'Later.'], 'budget' => ['currency' => 'EUR', 'usd_rate' => 1.08, 'month' => 10, 'day' => 0.5], 'time_limit' => 30]]);
        Flow::bySlug('support')->update(['settings' => ['time_limit' => 30, 'refused' => ['budget' => 'Not today.', 'rate' => 'Later.'], 'budget' => ['currency' => 'EUR', 'usd_rate' => 1.08, 'month' => 10, 'day' => 0.5], 'schedules' => [$monday, array_reverse($friday)]]]);

        $this->assertSame(1, $flow->settingsChanges()->count());

        // A list is read in order: the same times in another order are a change.
        $flow->update(['settings' => ['time_limit' => 30, 'refused' => ['budget' => 'Not today.', 'rate' => 'Later.'], 'budget' => ['currency' => 'EUR', 'usd_rate' => 1.08, 'month' => 10, 'day' => 0.5], 'schedules' => [$friday, $monday]]]);
        $this->assertSame(2, $flow->settingsChanges()->count());
    }

    public function test_the_change_rule_reads_json_and_arrays_alike_with_key_order_aside_at_every_level()
    {
        $this->assertFalse(Flow::settingsDiffer('{"a":{"b":1,"c":[1,{"d":2,"e":3}]},"f":null}', ['f' => null, 'a' => ['c' => [1, ['e' => 3, 'd' => 2]], 'b' => 1]]));
        $this->assertTrue(Flow::settingsDiffer(['a' => [1, 2]], ['a' => [2, 1]]));
        $this->assertTrue(Flow::settingsDiffer(['a' => 1], ['a' => '1']));
        $this->assertTrue(Flow::settingsDiffer(['a' => 1], ['a' => 1, 'b' => 2]));
        $this->assertTrue(Flow::settingsDiffer(null, ['a' => 1]));
        $this->assertFalse(Flow::settingsDiffer(null, null));
    }

    public function test_a_save_that_changes_only_the_name_records_nothing()
    {
        $flow = $this->flow(self::SETTINGS);
        $flow->update(['name' => 'Help desk']);
        Flow::bySlug('support')->update(['name' => 'Front desk']);

        $this->assertSame(1, $flow->settingsChanges()->count());
    }

    public function test_the_scoped_author_is_recorded_and_restored_after()
    {
        $flow = $this->flow();

        $returned = SettingsAuthor::as('dashboard', 'ada@example.com', function () use ($flow) {
            $this->assertSame(['via' => 'dashboard', 'actor' => 'ada@example.com'], SettingsAuthor::current());

            return $flow->update(['settings' => ['time_limit' => 30]]);
        });
        $this->assertTrue($returned);
        $this->assertSame(['via' => 'code', 'actor' => null], SettingsAuthor::current());

        $flow->update(['settings' => ['time_limit' => 60]]);

        $changes = $flow->settingsChanges()->get();
        $this->assertSame(['code', null], [$changes[0]->via, $changes[0]->actor]);
        $this->assertSame(['dashboard', 'ada@example.com'], [$changes[1]->via, $changes[1]->actor]);

        // Nested marks restore each other, and a throw restores too.
        SettingsAuthor::as('console', null, function () {
            SettingsAuthor::as('dashboard', 'grace@example.com', function () {
                $this->assertSame(['via' => 'dashboard', 'actor' => 'grace@example.com'], SettingsAuthor::current());
            });
            $this->assertSame(['via' => 'console', 'actor' => null], SettingsAuthor::current());

            try {
                SettingsAuthor::as('dashboard', 'grace@example.com', fn () => throw new \RuntimeException('x'));
            } catch (\RuntimeException) {
            }
            $this->assertSame(['via' => 'console', 'actor' => null], SettingsAuthor::current());
        });
        $this->assertSame(['via' => 'code', 'actor' => null], SettingsAuthor::current());

        // A mark that is none of the three is refused, and the scope is left as it was.
        try {
            SettingsAuthor::as('queue', null, fn () => null);
            $this->fail('An unknown mark was taken.');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame(['via' => 'code', 'actor' => null], SettingsAuthor::current());
    }

    public function test_an_actor_longer_than_191_is_cut()
    {
        $flow = $this->flow();
        SettingsAuthor::as('dashboard', str_repeat('ą', 200), fn () => $flow->update(['settings' => ['time_limit' => 30]]));

        $this->assertSame(str_repeat('ą', 191), $flow->settingsChanges()->first()->actor);
    }

    public function test_a_failed_history_insert_leaves_the_settings_unchanged()
    {
        $flow = $this->flow(self::SETTINGS);
        SettingsChange::creating(fn () => throw new \RuntimeException('x'));

        try {
            $flow->update(['settings' => ['time_limit' => 60]]);
            $this->fail('The save did not fail with its history row.');
        } catch (\RuntimeException $e) {
            $this->assertSame('x', $e->getMessage());
        }

        $this->assertSameStored(self::SETTINGS, Flow::bySlug('support')->settings);
        $this->assertSame(1, SettingsChange::query()->count());
    }

    public function test_a_save_inside_an_outer_transaction_nests_and_a_refusal_rolls_back_only_itself()
    {
        $flow = $this->flow(self::SETTINGS);
        $other = Flow::create(['slug' => 'other', 'name' => 'Other']);

        DB::connection(config('plexus.connection'))->transaction(function () use ($flow, $other) {
            $other->update(['name' => 'Other, renamed']);
            try {
                $flow->update(['settings' => ['time_limit' => 'soon']]);
                $this->fail('The refused settings were saved.');
            } catch (InvalidSettings) {
            }
        });

        $this->assertSame('Other, renamed', $other->fresh()->name);
        $this->assertSameStored(self::SETTINGS, $flow->fresh()->settings);
        $this->assertSame(1, $flow->settingsChanges()->count());
        $this->assertSame(0, $other->settingsChanges()->count());
    }

    public function test_deleting_a_flow_deletes_its_changes()
    {
        $flow = $this->flow(self::SETTINGS);
        $other = Flow::create(['slug' => 'other', 'name' => 'Other', 'settings' => ['time_limit' => 5]]);

        $flow->delete();

        $this->assertSame(0, SettingsChange::query()->where('flow_id', $flow->getKey())->count());
        $this->assertSame(1, $other->settingsChanges()->count());
    }
}
