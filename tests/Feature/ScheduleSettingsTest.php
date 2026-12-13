<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class ScheduleSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function entry(array $change = []): array
    {
        return $change + ['name' => 'monday-morning', 'cron' => '0 8 * * 1', 'timezone' => 'Europe/Vilnius', 'input' => ['text' => 'Summarise last week.'], 'on' => true];
    }

    private function problemsOf(array $change): array
    {
        return Flow::settingsProblems(['schedules' => [$this->entry($change)]]);
    }

    public function test_a_sound_list_of_schedules_has_no_problems()
    {
        $this->assertSame([], Flow::settingsProblems(['schedules' => []]));
        $this->assertSame([], Flow::settingsProblems(['schedules' => [
            $this->entry(),
            $this->entry(['name' => 'Month_end-2', 'cron' => '0 7 1 * *', 'timezone' => 'UTC', 'input' => [], 'on' => false]),
            $this->entry(['name' => str_repeat('n', 64), 'cron' => '*/5 * * * *', 'timezone' => 'America/Argentina/Buenos_Aires', 'input' => ['a' => ['b' => [1, 2]]]]),
            // A day by its name: the library reads it (asked), and so the dashboard's words will have to.
            $this->entry(['name' => 'by-name', 'cron' => '0 8 * * MON']),
            // Sound and never due: kept, and it never fires.
            $this->entry(['name' => 'never', 'cron' => '0 0 31 2 *']),
        ]]));
        $this->assertSame([], Flow::settingsProblems(['schedules' => array_map(fn (int $n) => $this->entry(['name' => "n{$n}"]), range(1, 50))]));
    }

    public function test_every_fault_of_a_schedule_is_named_in_its_place_and_in_this_order()
    {
        $five = 'must be five fields with one space between them, at most 100 characters';
        $zone = 'must be a timezone identifier, as Europe/Vilnius or UTC';

        $this->assertSame([
            'settings.schedules.0 must be an object',
            'settings.schedules.1.name must be 1 to 64 letters, digits, - or _',
            "settings.schedules.1.cron {$five}",
            "settings.schedules.1.timezone {$zone}",
            'settings.schedules.1.input must be an object',
            'settings.schedules.1.on must be true or false',
            'settings.schedules.2.note is not a known key',
            'settings.schedules.2.cron is not a cron expression the cron library accepts',
            'settings.schedules.2.input must be an object',
            'settings.schedules.3.name is already the name of settings.schedules.2, whatever the case of its letters',
            "settings.schedules.3.cron {$five}",
            "settings.schedules.3.timezone {$zone}",
            'settings.schedules.3.input must be an object',
            'settings.schedules.3.on must be true or false',
            'settings.schedules.4.name must be 1 to 64 letters, digits, - or _',
            "settings.schedules.4.cron {$five}",
            "settings.schedules.4.timezone {$zone}",
            'settings.schedules.4.input must be an object',
            'settings.schedules.4.on must be true or false',
        ], Flow::settingsProblems(['schedules' => [
            'monday',
            ['name' => 'Monday morning', 'cron' => '@daily', 'timezone' => 'Vilnius', 'input' => [1, 2], 'on' => 1],
            ['name' => 'monday', 'cron' => '61 * * * *', 'timezone' => 'Europe/Vilnius', 'input' => null, 'on' => true, 'note' => 'x'],
            ['name' => 'MONDAY', 'cron' => '0 8 * * 1 2026', 'timezone' => 'europe/vilnius', 'input' => 'text', 'on' => 'yes'],
            [],
        ]]));
    }

    public function test_a_name_is_one_to_64_ascii_letters_digits_hyphens_and_underscores()
    {
        $sentence = 'settings.schedules.0.name must be 1 to 64 letters, digits, - or _';

        foreach ([str_repeat('n', 65), '', 'a b', 'a.b', 'ą', "a\n", 5] as $name) {
            $this->assertSame([$sentence], $this->problemsOf(['name' => $name]), var_export($name, true));
        }
    }

    public function test_two_names_that_differ_only_by_case_are_one_name_and_the_first_is_named()
    {
        $sentence = fn (int $i, int $j) => "settings.schedules.{$i}.name is already the name of settings.schedules.{$j}, whatever the case of its letters";

        $this->assertSame([$sentence(1, 0)], Flow::settingsProblems(['schedules' => [
            $this->entry(['name' => 'Monday']), $this->entry(['name' => 'monday']),
        ]]));
        $this->assertSame([$sentence(1, 0), $sentence(2, 0)], Flow::settingsProblems(['schedules' => [
            $this->entry(['name' => 'Monday']), $this->entry(['name' => 'monday']), $this->entry(['name' => 'MONDAY']),
        ]]));
        $this->assertSame([], Flow::settingsProblems(['schedules' => [
            $this->entry(['name' => 'a-b']), $this->entry(['name' => 'a_b']),
        ]]));
    }

    public function test_a_cron_expression_is_five_fields_with_one_space_between_them_and_at_most_100_characters()
    {
        $five = 'settings.schedules.0.cron must be five fields with one space between them, at most 100 characters';

        // The hours field is padded with repeats: the library accepts them, and the whole is the length asked.
        $hundred = '0 '.str_repeat('0,', 45).'10 * * *';
        $this->assertSame(100, strlen($hundred));
        $this->assertSame([], $this->problemsOf(['cron' => $hundred]));

        foreach (['@daily', '0 8 * * 1 2026', '0  8 * * 1', ' 0 8 * * 1', '0 8 * * 1 ', "0 8 * *\t1", '0 8 * *', 8, '0 '.str_repeat('0,', 46).'10 * * *'] as $cron) {
            $this->assertSame([$five], $this->problemsOf(['cron' => $cron]), var_export($cron, true));
        }
    }

    public function test_a_cron_expression_the_library_refuses_is_named_alone()
    {
        foreach (['61 * * * *', '0 25 * * *', 'a b c d e', '? ? * * *', '*/0 * * * *'] as $cron) {
            $this->assertSame(
                ['settings.schedules.0.cron is not a cron expression the cron library accepts'],
                $this->problemsOf(['cron' => $cron]),
                $cron,
            );
        }
    }

    public function test_a_timezone_is_an_identifier_exactly_as_listed()
    {
        $sentence = 'settings.schedules.0.timezone must be a timezone identifier, as Europe/Vilnius or UTC';

        foreach (['europe/vilnius', 'EET', 'US/Eastern', '+02:00', '', null, 3] as $zone) {
            $this->assertSame([$sentence], $this->problemsOf(['timezone' => $zone]), var_export($zone, true));
        }
    }

    // Fails without: the branch of an entry whose `on` is false in Settings::schedules()
    public function test_a_time_that_is_off_need_not_be_one_this_host_reads()
    {
        foreach (['61 * * * *', '@daily', '', "0 8 * * 1\0", str_repeat('9', 100)] as $cron) {
            $this->assertSame([], $this->problemsOf(['cron' => $cron, 'on' => false]), var_export($cron, true));
        }
        foreach (['Mars/Olympus', 'europe/vilnius', '', "Europe/Vilnius\0x", str_repeat('z', 100)] as $zone) {
            $this->assertSame([], $this->problemsOf(['timezone' => $zone, 'on' => false]), var_export($zone, true));
        }
        $this->assertSame([], $this->problemsOf(['cron' => '61 * * * *', 'timezone' => 'Mars/Olympus', 'on' => false]));

        $this->assertSame([
            'settings.schedules.0.cron is not a cron expression the cron library accepts',
            'settings.schedules.0.timezone must be a timezone identifier, as Europe/Vilnius or UTC',
        ], $this->problemsOf(['cron' => '61 * * * *', 'timezone' => 'Mars/Olympus']));
    }

    // Fails without: the check of an off entry's text, its characters counted; 100 of ž are 200 bytes
    public function test_a_time_that_is_off_holds_texts_of_at_most_100_characters()
    {
        foreach (['cron', 'timezone'] as $field) {
            $sentence = "settings.schedules.0.{$field} must be a UTF-8 string of at most 100 characters";
            $this->assertSame([], $this->problemsOf([$field => str_repeat('ž', 100), 'on' => false]), $field);

            foreach ([null, 7, ['UTC'], str_repeat('z', 101), str_repeat('ž', 101), "Mars\xff/Olympus"] as $value) {
                $this->assertSame([$sentence], $this->problemsOf([$field => $value, 'on' => false]), $field.' '.var_export($value, true));
            }
            $this->assertSame([$sentence], Flow::settingsProblems(['schedules' => [array_diff_key($this->entry(['on' => false]), [$field => 1])]]));
        }
    }

    // Fails without: the characters of an on entry's expression counted in Settings::times(); 60 of ž are 120 bytes
    public function test_the_expression_of_a_time_that_is_on_is_counted_in_characters()
    {
        $this->assertSame(
            ['settings.schedules.0.cron is not a cron expression the cron library accepts'],
            $this->problemsOf(['cron' => '* * * * '.str_repeat('ž', 60)]),
        );
        $this->assertSame(
            ['settings.schedules.0.cron must be five fields with one space between them, at most 100 characters'],
            $this->problemsOf(['cron' => '* * * * '.str_repeat('ž', 93)]),
        );
    }

    // Fails without: only a false `on` taken as off; a time whose switch is no boolean would be let through unread
    public function test_every_other_rule_holds_for_a_time_that_is_off()
    {
        $this->assertSame([
            'settings.schedules.0.note is not a known key',
            'settings.schedules.0.name must be 1 to 64 letters, digits, - or _',
            'settings.schedules.0.input must be an object',
        ], $this->problemsOf(['name' => 'a b', 'timezone' => 'Mars/Olympus', 'input' => null, 'on' => false, 'note' => 'x']));

        foreach ([0, null, 'false'] as $on) {
            $this->assertSame([
                'settings.schedules.0.timezone must be a timezone identifier, as Europe/Vilnius or UTC',
                'settings.schedules.0.on must be true or false',
            ], $this->problemsOf(['timezone' => 'Mars/Olympus', 'on' => $on]), var_export($on, true));
        }
    }

    public function test_input_is_an_object_and_on_is_a_boolean()
    {
        foreach ([[1, 2], 'text', null, 5, true] as $input) {
            $this->assertSame(['settings.schedules.0.input must be an object'], $this->problemsOf(['input' => $input]), var_export($input, true));
        }
        $this->assertSame(['settings.schedules.0.input must be an object'], Flow::settingsProblems(['schedules' => [array_diff_key($this->entry(), ['input' => 1])]]));
        $this->assertSame([], $this->problemsOf(['input' => []]));
        $this->assertSame([], $this->problemsOf(['input' => ['text' => 'x']]));

        foreach ([1, 'true', null] as $on) {
            $this->assertSame(['settings.schedules.0.on must be true or false'], $this->problemsOf(['on' => $on]), var_export($on, true));
        }
        $this->assertSame(['settings.schedules.0.on must be true or false'], Flow::settingsProblems(['schedules' => [array_diff_key($this->entry(), ['on' => 1])]]));
    }

    public function test_a_list_that_is_too_long_or_not_a_list_is_named_alone()
    {
        $fifty = array_map(fn (int $n) => $this->entry(['name' => "n{$n}"]), range(1, 50));
        $this->assertSame(
            ['settings.schedules must hold at most 50 entries'],
            Flow::settingsProblems(['schedules' => [...$fifty, ['bad' => 1]]]),
        );

        foreach ([['a' => []], 'x', null] as $schedules) {
            $this->assertSame(['settings.schedules must be a list'], Flow::settingsProblems(['schedules' => $schedules]), var_export($schedules, true));
        }
    }

    public function test_the_other_keys_are_checked_beside_the_schedules()
    {
        $this->assertSame([
            'settings.time_limit must be an integer from 1 to 600',
            'settings.schedules.0.on must be true or false',
        ], Flow::settingsProblems(['time_limit' => 0, 'schedules' => [$this->entry(['on' => 1])]]));
    }

    private function decideFile(): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][0]['type'] = 'trigger.schedule';

        return $file;
    }

    private function tmp(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'plexus-schedules-');
        file_put_contents($path, $contents);

        return $path;
    }

    public function test_schedules_travel_in_a_flow_file_and_an_import_alone_starts_nothing()
    {
        Queue::fake();
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][0]['type'] = 'trigger.schedule';
        $plain = $this->app->make(Plexus::class)->import(['flow' => ['slug' => 'plain', 'name' => 'Plain']] + $file);
        $file['flow']['settings'] = ['schedules' => [$this->entry(['cron' => '* * * * *', 'input' => []])]];

        $version = $this->app->make(Plexus::class)->import($file);

        $flow = $version->flow->fresh();
        $this->assertSameStored([$this->entry(['cron' => '* * * * *', 'input' => []])], $flow->setting('schedules'));
        $this->assertNull($flow->active_version_id, 'A flow just imported has no active version.');
        // Settings are in no hash: the same graph with and without them is one hash.
        $this->assertSame($plain->hash, $version->hash);

        // It leaves as it came, an empty input as an object.
        $exported = $this->app->make(Plexus::class)->export($version);
        $this->assertStringContainsString('"input":{}', json_encode($exported['flow']['settings']));
        $this->assertSame($flow->settings, json_decode(json_encode($exported), true)['flow']['settings']);

        // A flow that exists keeps its own: the file's schedules are not taken.
        $file['flow']['settings'] = ['schedules' => []];
        $this->app->make(Plexus::class)->import($file);
        $this->assertCount(1, $flow->fresh()->setting('schedules'));

        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
    }

    public function test_a_file_whose_schedules_are_unsound_is_refused_and_no_flow_is_made()
    {
        $file = $this->decideFile();
        $file['flow']['settings'] = ['schedules' => [$this->entry(['cron' => '@daily'])]];

        try {
            $this->app->make(Plexus::class)->import($file);
            $this->fail('The import should have been refused.');
        } catch (InvalidGraph $error) {
            $this->assertContains('settings.schedules.0.cron must be five fields with one space between them, at most 100 characters', $error->problems());
        }
        $this->assertSame(0, Flow::count());
    }

    public function test_settings_that_are_saved_are_checked_on_update_and_on_create()
    {
        $flow = Flow::create(['slug' => 'decide', 'name' => 'Decide']);
        $unsound = ['schedules' => [$this->entry(['on' => 'yes'])]];

        try {
            $flow->update(['settings' => $unsound]);
            $this->fail('The update should have been refused.');
        } catch (InvalidSettings $error) {
            $this->assertSame(['settings.schedules.0.on must be true or false'], $error->problems());
        }
        $this->assertSame([], $flow->fresh()->settings);

        try {
            Flow::create(['slug' => 'other', 'name' => 'Other', 'settings' => $unsound]);
            $this->fail('The create should have been refused.');
        } catch (InvalidSettings $error) {
            $this->assertSame(['settings.schedules.0.on must be true or false'], $error->problems());
        }
        $this->assertSame(1, Flow::count());
    }

    public function test_plexus_settings_stores_a_sound_list_prints_it_back_and_takes_the_printed_text_unchanged()
    {
        $this->app->make(Plexus::class)->import($this->decideFile());
        $schedules = ['schedules' => [$this->entry(['input' => []]), $this->entry(['name' => 'with-input'])]];

        $this->assertSame(0, Artisan::call('plexus:settings', ['flow' => 'decide', 'file' => $this->tmp(json_encode($schedules))]));
        $this->assertStringContainsString('decide settings replaced.', Artisan::output());
        $this->assertSameStored($schedules, Flow::first()->settings);

        Artisan::call('plexus:settings', ['flow' => 'decide']);
        $printed = Artisan::output();
        $this->assertStringContainsString('"input": {}', $printed);
        $this->assertStringNotContainsString('"input": []', $printed);

        $this->assertSame(0, Artisan::call('plexus:settings', ['flow' => 'decide', 'file' => $this->tmp($printed)]));
        $this->assertSameStored($schedules, Flow::first()->settings);
    }

    public function test_plexus_settings_names_every_fault_of_a_file_and_stores_nothing()
    {
        $this->app->make(Plexus::class)->import($this->decideFile());
        $file = $this->tmp(json_encode(['schedules' => [$this->entry(['cron' => '@daily', 'on' => 'yes'])]]));

        $this->assertSame(1, Artisan::call('plexus:settings', ['flow' => 'decide', 'file' => $file]));

        $output = Artisan::output();
        $this->assertStringContainsString('settings.schedules.0.cron must be five fields', $output);
        $this->assertStringContainsString('settings.schedules.0.on must be true or false', $output);
        $this->assertSame([], Flow::first()->settings);
    }

    // Fails without: an off entry that this host cannot read let through where the model, the console and an import ask
    public function test_a_time_this_host_cannot_read_is_saved_off_and_refused_on_by_the_model_the_console_and_an_import()
    {
        $problems = ['settings.schedules.0.timezone must be a timezone identifier, as Europe/Vilnius or UTC'];
        $off = ['schedules' => [$this->entry(['timezone' => 'Mars/Olympus', 'on' => false])]];
        $on = ['schedules' => [$this->entry(['timezone' => 'Mars/Olympus'])]];
        $flow = $this->app->make(Plexus::class)->import($this->decideFile())->flow;

        $flow->update(['settings' => $off]);
        $this->assertSameStored($off, $flow->fresh()->settings);
        try {
            $flow->update(['settings' => $on]);
            $this->fail('The update should have been refused.');
        } catch (InvalidSettings $error) {
            $this->assertSame($problems, $error->problems());
        }
        $this->assertSameStored($off, $flow->fresh()->settings);

        $flow->fresh()->update(['settings' => []]);
        $this->assertSame(1, Artisan::call('plexus:settings', ['flow' => 'decide', 'file' => $this->tmp(json_encode($on))]));
        $this->assertStringContainsString($problems[0], Artisan::output());
        $this->assertSame([], $flow->fresh()->settings);
        $this->assertSame(0, Artisan::call('plexus:settings', ['flow' => 'decide', 'file' => $this->tmp(json_encode($off))]));
        $this->assertSameStored($off, $flow->fresh()->settings);

        $file = ['flow' => ['slug' => 'other', 'name' => 'Other', 'settings' => $on]] + $this->decideFile();
        try {
            $this->app->make(Plexus::class)->import($file);
            $this->fail('The import should have been refused.');
        } catch (InvalidGraph $error) {
            $this->assertSame($problems, $error->problems());
        }
        $file['flow']['settings'] = $off;
        $this->assertSameStored($off, $this->app->make(Plexus::class)->import($file)->flow->fresh()->settings);
    }

    public function test_settings_are_written_as_a_file_writes_them()
    {
        $this->assertInstanceOf(\stdClass::class, Settings::written(null));
        $this->assertInstanceOf(\stdClass::class, Settings::written([]));

        $plain = ['time_limit' => 30, 'refused' => ['rate' => 'Later.']];
        $this->assertSame($plain, Settings::written($plain));

        $written = Settings::written(['schedules' => [$this->entry(['input' => []]), $this->entry(['name' => 'b'])]]);
        $this->assertInstanceOf(\stdClass::class, $written['schedules'][0]['input']);
        $this->assertSame(['text' => 'Summarise last week.'], $written['schedules'][1]['input']);
        $this->assertStringContainsString('"input":{},', json_encode($written));
        $this->assertStringContainsString('"input":{"text":"Summarise last week."}', json_encode($written));
    }

    public function test_the_package_requires_the_cron_library()
    {
        $composer = json_decode(file_get_contents(__DIR__.'/../../composer.json'), true);

        $this->assertSame('^3.4', $composer['require']['dragonmantank/cron-expression'] ?? null);
    }
}
