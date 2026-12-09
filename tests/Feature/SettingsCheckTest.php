<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Dashboard\ScheduleWriting;
use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A host may refuse a flow's settings with sentences of its own, wherever they are saved, and nothing is stored then. */
class SettingsCheckTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

    private const SETTINGS = ['time_limit' => 30];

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

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    private function flow(array $settings = self::SETTINGS, string $slug = 'support'): Flow
    {
        return Flow::create(['slug' => $slug, 'name' => ucfirst($slug), 'settings' => $settings]);
    }

    /** The fixture `decide` as a flow file, under this slug, with these settings. */
    private function file(array $settings, string $slug = 'decide'): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow'] = ['slug' => $slug, 'name' => ucfirst($slug), 'settings' => $settings];

        return $file;
    }

    private function tmp(array $content): string
    {
        $this->path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($this->path, json_encode($content));

        return $this->path;
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table, in primary key order */
    private function rows(): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_'))->sort()->values();

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    public function test_a_check_s_sentences_refuse_an_update_and_nothing_is_stored_or_recorded(): void
    {
        $flow = $this->flow();
        $this->plexus()->settingsCheck(fn (array $settings, Flow $flow) => ['The time limit may not exceed 20 seconds here.']);

        try {
            $flow->update(['settings' => ['time_limit' => 60]]);
            $this->fail('The refused settings were saved.');
        } catch (HostRefusedSettings $refused) {
            $this->assertInstanceOf(InvalidSettings::class, $refused);
            $this->assertSame(['The time limit may not exceed 20 seconds here.'], $refused->problems());
        }

        $this->assertSame(self::SETTINGS, $flow->fresh()->settings);
        $this->assertSame(1, $flow->settingsChanges()->count(), 'Only the change that made the flow is recorded.');
    }

    public function test_checks_are_asked_in_the_order_registered_and_all_sentences_are_kept(): void
    {
        $flow = $this->flow();
        $asked = [];
        $this->plexus()->settingsCheck(function (array $settings, Flow $flow) use (&$asked) {
            $asked[] = 'first';

            return ['First.', 'Second.'];
        });
        $this->plexus()->settingsCheck(function (array $settings, Flow $flow) use (&$asked) {
            $asked[] = 'second';

            return [];
        });
        $this->plexus()->settingsCheck(function (array $settings, Flow $flow) use (&$asked) {
            $asked[] = 'third';

            return ['Third.'];
        });

        try {
            $flow->update(['settings' => ['time_limit' => 60]]);
            $this->fail('The refused settings were saved.');
        } catch (HostRefusedSettings $refused) {
            $this->assertSame(['First.', 'Second.', 'Third.'], $refused->problems());
        }
        $this->assertSame(['first', 'second', 'third'], $asked);
    }

    public function test_a_check_is_given_the_whole_settings_and_the_flow_with_its_settings_before(): void
    {
        $flow = $this->flow(['time_limit' => 30, 'schedules' => []]);
        $given = null;
        $this->plexus()->settingsCheck(function (array $settings, Flow $flow) use (&$given) {
            $given = [$settings, $flow->getOriginal('settings'), $flow->slug];

            return [];
        });

        $flow->update(['settings' => ['time_limit' => 45, 'schedules' => []]]);
        $this->assertSame([['time_limit' => 45, 'schedules' => []], ['time_limit' => 30, 'schedules' => []], 'support'], $given);

        $flow->update(['settings' => null]);
        $this->assertSame([], $given[0], 'Null settings are given as an empty object.');
    }

    public function test_a_check_is_not_asked_when_the_settings_do_not_change_nor_for_a_new_flow_with_empty_settings(): void
    {
        $flow = $this->flow(['time_limit' => 30, 'budget' => ['day' => 1.0, 'month' => 20.0, 'currency' => 'EUR', 'usd_rate' => 0.9]]);
        $asked = 0;
        $this->plexus()->settingsCheck(function () use (&$asked) {
            $asked++;

            return ['Never.'];
        });

        $flow->update(['settings' => ['budget' => ['usd_rate' => 0.9, 'currency' => 'EUR', 'month' => 20.0, 'day' => 1.0], 'time_limit' => 30]]);
        $flow->update(['name' => 'Renamed']);
        Flow::create(['slug' => 'empty', 'name' => 'Empty']);
        Flow::create(['slug' => 'none', 'name' => 'None', 'settings' => []]);
        Flow::create(['slug' => 'null', 'name' => 'Null', 'settings' => null]);

        $this->assertSame(0, $asked);
        $this->assertSame('Renamed', $flow->fresh()->name);
    }

    public function test_a_check_is_asked_only_after_the_package_s_rules_pass(): void
    {
        $flow = $this->flow();
        $asked = 0;
        $this->plexus()->settingsCheck(function () use (&$asked) {
            $asked++;

            return ['The application says no.'];
        });

        try {
            $flow->update(['settings' => ['time_limit' => 'soon']]);
            $this->fail('The unsound settings were saved.');
        } catch (InvalidSettings $invalid) {
            $this->assertNotInstanceOf(HostRefusedSettings::class, $invalid);
        }
        $this->assertSame(0, $asked);
    }

    public function test_a_check_that_throws_lets_its_exception_out_and_stores_nothing(): void
    {
        $flow = $this->flow();
        $this->plexus()->settingsCheck(fn () => throw new \LogicException('The check broke.'));

        try {
            $flow->update(['settings' => ['time_limit' => 60]]);
            $this->fail('The save did not fail with its check.');
        } catch (\LogicException $e) {
            $this->assertSame('The check broke.', $e->getMessage());
        }

        $this->assertSame(self::SETTINGS, $flow->fresh()->settings);
        $this->assertSame(1, $flow->settingsChanges()->count());
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function answersThatAreNoSentences(): array
    {
        return [
            'a string' => ['No.', 'string'],
            'null' => [null, 'null'],
            'a list holding a number' => [['No.', 5], 'a list holding int'],
            'a list holding a list' => [[['No.']], 'a list holding array'],
        ];
    }

    #[DataProvider('answersThatAreNoSentences')]
    public function test_a_check_that_answers_no_list_of_sentences_is_told_by_what_it_answered_and_stores_nothing(mixed $answer, string $said): void
    {
        $flow = $this->flow();
        $this->plexus()->settingsCheck(fn () => $answer);

        try {
            $flow->update(['settings' => ['time_limit' => 60]]);
            $this->fail('The save did not fail with its check.');
        } catch (\UnexpectedValueException $e) {
            $this->assertSame("A settings check must answer a list of sentences, and one answered {$said}.", $e->getMessage());
        }

        $this->assertSame(self::SETTINGS, $flow->fresh()->settings);
        $this->assertSame(1, $flow->settingsChanges()->count());
    }

    public function test_plexus_settings_prints_the_application_s_sentences_and_fails(): void
    {
        $flow = $this->flow(slug: 'decide');
        $this->plexus()->settingsCheck(fn () => ['The time limit may not exceed 20 seconds here.', 'Ask the operator first.']);

        $this->artisan('plexus:settings', ['flow' => 'decide', 'file' => $this->tmp(['time_limit' => 60])])
            ->expectsOutputToContain('The time limit may not exceed 20 seconds here.')
            ->expectsOutputToContain('Ask the operator first.')
            ->doesntExpectOutputToContain('settings replaced')
            ->assertExitCode(1);

        $this->assertSame(self::SETTINGS, $flow->fresh()->settings);
        $this->assertSame(1, $flow->settingsChanges()->count());
    }

    public function test_an_import_that_would_make_a_flow_is_refused_with_flow_settings_sentences_and_writes_nothing(): void
    {
        $this->plexus()->settingsCheck(fn () => ['No time limit above 20 here.']);
        $before = $this->rows();

        try {
            $this->plexus()->importReport($this->file(['time_limit' => 60]));
            $this->fail('The import was not refused.');
        } catch (InvalidGraph $refused) {
            $this->assertSame(['flow.settings: No time limit above 20 here.'], $refused->problems());
        }
        $this->assertSame($before, $this->rows(), 'Nothing is written.');

        $this->postJson('/plexus/api/flows/import', $this->file(['time_limit' => 60]))
            ->assertStatus(422)
            ->assertExactJson(['message' => 'The file was not imported.', 'problems' => ['flow.settings: No time limit above 20 here.']]);
        $this->assertSame($before, $this->rows(), 'Nothing is written.');

        $this->artisan('plexus:import', ['file' => $this->tmp($this->file(['time_limit' => 60]))])
            ->expectsOutputToContain('flow.settings: No time limit above 20 here.')
            ->assertExitCode(1);
        $this->assertSame($before, $this->rows(), 'Nothing is written.');
    }

    public function test_an_import_that_would_make_a_flow_joins_the_check_s_sentences_to_its_own_problems(): void
    {
        $this->plexus()->settingsCheck(fn () => ['No time limit above 20 here.']);
        $file = $this->file(['time_limit' => 60]);
        $file['plexus'] = 2;

        try {
            $this->plexus()->import($file);
            $this->fail('The import was not refused.');
        } catch (InvalidGraph $refused) {
            $this->assertSame(['plexus must be 1', 'flow.settings: No time limit above 20 here.'], $refused->problems());
        }
    }

    public function test_a_check_that_lets_the_validation_through_and_refuses_the_save_refuses_the_import_and_writes_nothing(): void
    {
        $asked = 0;
        $this->plexus()->settingsCheck(function () use (&$asked) {
            return ++$asked === 1 ? [] : ['Not this time.'];
        });
        $before = $this->rows();

        $this->postJson('/plexus/api/flows/import', $this->file(['time_limit' => 60]))
            ->assertStatus(422)
            ->assertExactJson(['message' => 'The file was not imported.', 'problems' => ['flow.settings: Not this time.']]);

        $this->assertSame(2, $asked, 'Asked in the validation and at the save.');
        $this->assertSame($before, $this->rows(), 'Nothing is written.');
    }

    public function test_an_import_into_an_existing_flow_does_not_ask_the_check(): void
    {
        $this->plexus()->import($this->file(['time_limit' => 30]));
        $asked = 0;
        $this->plexus()->settingsCheck(function () use (&$asked) {
            $asked++;

            return ['Never.'];
        });

        [$version] = $this->plexus()->importReport($this->file(['time_limit' => 60]));
        $this->postJson('/plexus/api/flows/import', $this->file(['time_limit' => 90]))->assertSuccessful();

        $this->assertSame(0, $asked);
        $this->assertSame(['time_limit' => 30], $version->flow->fresh()->settings);
    }

    /** @return array<string, array{string}> every path a flow's settings are saved by */
    public static function paths(): array
    {
        return [
            'update() on a stored flow' => ['update'],
            'Plexus::import() making a flow' => ['import'],
            'POST api/flows/import making a flow' => ['dashboard import'],
            'plexus:import making a flow' => ['console import'],
            'plexus:settings' => ['console settings'],
            "the dashboard's times" => ['dashboard times'],
        ];
    }

    #[DataProvider('paths')]
    public function test_the_check_always_knows_the_flow_s_slug(string $path): void
    {
        $stored = in_array($path, ['update', 'console settings', 'dashboard times'], true);
        if ($stored) {
            $this->scheduled([], slug: 'assistant');
            $this->scheduled([], slug: 'news');
        }
        $seen = [];
        $this->plexus()->settingsCheck(function (array $settings, Flow $flow) use (&$seen) {
            $seen[] = $flow->slug;

            return $flow->slug === 'assistant' ? ['The assistant keeps its settings.'] : [];
        });

        foreach (['assistant' => false, 'news' => true] as $slug => $saves) {
            $seen = [];
            $this->assertSame($saves, $this->saveBy($path, $slug), "{$path} of {$slug}");
            $this->assertNotSame([], $seen, "The check was asked by {$path} of {$slug}.");
            $this->assertSame([$slug], array_values(array_unique($seen)), "The check was handed the flow {$slug} by {$path}.");
        }

        if ($stored) {
            $this->assertSame(['schedules' => []], Flow::bySlug('assistant')->settings);
        } else {
            $this->assertNull(Flow::bySlug('assistant'));
            $this->assertSame(['time_limit' => 60], Flow::bySlug('news')->settings);
        }
    }

    /** Saves new settings of the flow of this slug by the path: whether they were saved, and if not, that the check's sentence said why. */
    private function saveBy(string $path, string $slug): bool
    {
        $refusal = 'The assistant keeps its settings.';
        switch ($path) {
            case 'update':
                try {
                    Flow::bySlug($slug)->update(['settings' => ['time_limit' => 60]]);

                    return true;
                } catch (HostRefusedSettings $refused) {
                    $this->assertSame([$refusal], $refused->problems());

                    return false;
                }
            case 'import':
                try {
                    $this->plexus()->import($this->file(['time_limit' => 60], $slug));

                    return true;
                } catch (InvalidGraph $refused) {
                    $this->assertSame(["flow.settings: {$refusal}"], $refused->problems());

                    return false;
                }
            case 'dashboard import':
                $answer = $this->postJson('/plexus/api/flows/import', $this->file(['time_limit' => 60], $slug));
                if ($answer->status() === 201) {
                    return true;
                }
                $answer->assertStatus(422)->assertJsonPath('problems', ["flow.settings: {$refusal}"]);

                return false;
            case 'console import':
                return Artisan::call('plexus:import', ['file' => $this->tmp($this->file(['time_limit' => 60], $slug))]) === 0;
            case 'console settings':
                return Artisan::call('plexus:settings', ['flow' => $slug, 'file' => $this->tmp(['time_limit' => 60])]) === 0;
            case 'dashboard times':
                $stamp = $this->getJson("/plexus/api/flows/{$slug}")->assertOk()->json('trigger.stamp');
                $answer = $this->putJson("/plexus/api/flows/{$slug}/schedules", ['schedules' => [$this->entry()], 'stamp' => $stamp]);
                if ($answer->status() === 200) {
                    return true;
                }
                $answer->assertStatus(422)->assertJsonPath('problems.application', [$refusal]);

                return false;
        }

        throw new \LogicException("No path {$path}.");
    }

    public function test_a_time_the_application_refuses_is_answered_with_its_own_sentence(): void
    {
        $this->scheduled([$this->entry()]);
        $this->plexus()->settingsCheck(fn (array $settings) => array_map(
            fn (array $time) => "The time {$time['name']} falls outside office hours.",
            array_filter($settings['schedules'] ?? [], fn (array $time) => $time['cron'] === '0 3 * * *'),
        ));
        $stamp = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger.stamp');

        $answer = $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [$this->entry('night', '0 3 * * *')], 'stamp' => $stamp]);

        $answer->assertStatus(422)->assertExactJson([
            'message' => 'The application refused these times.',
            'problems' => ['application' => ['The time night falls outside office hours.']],
        ]);
        $this->assertSame(ScheduleWriting::APPLICATION, $answer->json('message'));
        $this->assertSameStored([$this->entry()], $this->flow->fresh()->settings['schedules']);
    }

    public function test_a_check_refusal_inside_the_times_transaction_commits_nothing_and_answers_422(): void
    {
        $this->scheduled([$this->entry()]);
        $this->plexus()->settingsCheck(fn () => ['No time may change now.']);
        $stamp = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger.stamp');
        $before = $this->rows();
        $level = DB::connection(config('plexus.connection'))->transactionLevel();

        $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [$this->entry(on: false)], 'stamp' => $stamp])
            ->assertStatus(422)
            ->assertJsonPath('problems.application', ['No time may change now.']);

        $this->assertSame($level, DB::connection(config('plexus.connection'))->transactionLevel(), 'Every transaction the write opened is closed.');
        $this->assertSame($before, $this->rows(), 'Nothing is written.');
        $this->assertSame($stamp, $this->getJson('/plexus/api/flows/decide')->json('trigger.stamp'));
    }
}
