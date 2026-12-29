<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Agents\ProviderKeys;
use NeuroMomentum\Plexus\Dashboard\ModelUses;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\OptionChange;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\Support\WithoutOptionsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The Settings page's reading: every value with where it comes from, the models, the providers' keys, the wiring. */
class SettingsEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WithoutOptionsMigration;

    /** An obviously fake key of forty characters, ending in "abcd". */
    private const FAKE_KEY = 'fake-key-xxxxxxxxxxxxxxxxxxxxxxxxxxxabcd';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'testing';
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        // A small catalog to bring, so the answer is read whole.
        $this->app->scoped(ModelCatalog::class, fn () => new ModelCatalog([
            ['model' => 'claude-a', 'provider' => 'anthropic', 'input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25],
        ]));
        config([
            'plexus.max_steps' => 50,
            'plexus.max_prompt_bytes' => 1048576,
            'plexus.evaluations.monthly_limit_usd' => null,
            'plexus.retention_days' => 90,
            'plexus.abandoned_minutes' => 15,
            'plexus.digest.to' => 'ops@example.com',
            'plexus.waits.to' => 'editor@example.com',
            'plexus.failures.to' => 'oncall@example.com',
            'plexus.prices' => [],
            'ai.default' => 'anthropic',
            'ai.providers' => ['anthropic' => ['driver' => 'anthropic', 'key' => self::FAKE_KEY], 'openai' => ['driver' => 'openai', 'key' => null]],
        ]);
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return $this->getJson('/plexus/api/settings')->assertOk()->json();
    }

    // Fails without: 'values' => $this->values(), (SettingsResource::show)
    public function test_with_no_row_every_value_is_the_configs()
    {
        $answer = $this->settings();

        $this->assertSame(['stamp', 'migrated', 'can', 'values', 'models', 'providers', 'wiring'], array_keys($answer));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $answer['stamp']);
        $this->assertTrue($answer['migrated']);
        $this->assertSame(['configure' => false], $answer['can']);
        $this->assertSame([
            'max_prompt_bytes' => ['value' => 1048576, 'config' => 1048576, 'from' => 'config', 'at' => null, 'actor' => null],
            'max_steps' => ['value' => 50, 'config' => 50, 'from' => 'config', 'at' => null, 'actor' => null],
            'evaluations.monthly_limit_usd' => ['value' => null, 'config' => null, 'from' => 'config', 'at' => null, 'actor' => null, 'spent' => ['usd' => '0.00', 'partial' => false]],
            'retention_days' => ['value' => 90, 'config' => 90, 'from' => 'config', 'at' => null, 'actor' => null],
            'abandoned_minutes' => ['value' => 15, 'config' => 15, 'from' => 'config', 'at' => null, 'actor' => null],
            'digest.to' => ['value' => 'ops@example.com', 'config' => 'ops@example.com', 'from' => 'config', 'at' => null, 'actor' => null],
            'waits.to' => ['value' => 'editor@example.com', 'config' => 'editor@example.com', 'from' => 'config', 'at' => null, 'actor' => null],
            'waits.shown_characters' => ['value' => 20000, 'config' => 20000, 'from' => 'config', 'at' => null, 'actor' => null],
            'failures.to' => ['value' => 'oncall@example.com', 'config' => 'oncall@example.com', 'from' => 'config', 'at' => null, 'actor' => null],
        ], $answer['values']);
        $this->assertSame([[
            'model' => 'claude-a', 'provider' => 'anthropic', 'prices' => ['input' => 1, 'output' => 5, 'cache_read' => 0.1, 'cache_write' => 1.25],
            'from' => 'plexus', 'under' => 'plexus', 'added' => false, 'off' => false, 'default' => false, 'at' => null, 'actor' => null, 'temperature' => null, 'temperature_here' => null, 'temperature_by_sdk' => true, 'used_by' => 0,
        ]], $answer['models']);
    }

    // Fails without: the 20000 the resource gives where the config has no value.
    public function test_a_config_with_no_shown_characters_reads_20000_as_the_configs_value()
    {
        config(['plexus.waits' => ['to' => null]]);

        $values = $this->settings()['values'];

        $this->assertSame(['value' => 20000, 'config' => 20000, 'from' => 'config', 'at' => null, 'actor' => null], $values['waits.shown_characters']);
        $this->assertNull($values['waits.to']['config']);
    }

    // Fails without: UtcSeconds::of($source['at']) (SettingsResource::values)
    public function test_a_value_set_here_is_read_with_the_config_beside_it_and_when_and_by_whom()
    {
        Carbon::setTestNow('2026-12-07 10:00:00');
        Option::create(['key' => 'max_steps', 'value' => 7, 'actor' => 'ada@example.com', 'via' => 'dashboard']);

        $this->assertSame(
            ['value' => 7, 'config' => 50, 'from' => 'here', 'at' => '2026-12-07T10:00:00Z', 'actor' => 'ada@example.com'],
            $this->settings()['values']['max_steps'],
        );
    }

    // Fails without: 'last4' => $configure && $status['last4'] !== null ? mb_substr(...) : null, as null to all (SettingsResource::providers)
    public function test_one_who_may_configure_reads_a_keys_last_four_characters_and_nothing_else_of_it()
    {
        Gate::define('configurePlexus', fn (?Authenticatable $user) => true);
        CatalogModel::create(['model' => 'gpt-x', 'provider' => 'openai', 'prices' => ['input' => 1, 'output' => 2, 'cache_read' => 0, 'cache_write' => 0], 'added' => true, 'via' => 'code']);

        $response = $this->getJson('/plexus/api/settings')->assertOk();

        $this->assertSame(['configure' => true], $response->json('can'));
        $this->assertSame([
            ['name' => 'anthropic', 'set' => true, 'last4' => 'abcd', 'default' => true, 'models' => 1],
            ['name' => 'openai', 'set' => false, 'last4' => null, 'default' => false, 'models' => 1],
        ], $response->json('providers'));
        $this->assertStringNotContainsString(self::FAKE_KEY, $response->getContent());
        $this->assertStringNotContainsString('fake-key', $response->getContent());
    }

    // Fails without: 'last4' => $configure && $status['last4'] !== null ? mb_substr((string) $status['last4'], -4) : null, as $status['last4'] uncut (SettingsResource::providers)
    public function test_a_host_bound_provider_keys_that_answers_more_than_four_characters_is_cut_to_the_last_four()
    {
        Gate::define('configurePlexus', fn (?Authenticatable $user) => true);
        $this->app->instance(ProviderKeys::class, new class(self::FAKE_KEY) implements ProviderKeys
        {
            public function __construct(private readonly string $answer) {}

            public function status(string $provider): array
            {
                return ['set' => true, 'last4' => $this->answer];
            }

            public function providers(): array
            {
                return ['anthropic'];
            }

            public function defaultProvider(): ?string
            {
                return 'anthropic';
            }
        });

        $response = $this->getJson('/plexus/api/settings')->assertOk();

        $this->assertSame('abcd', $response->json('providers.0.last4'));
        $this->assertStringNotContainsString('fake-key', $response->getContent());
    }

    // Fails without: 'last4' => $configure && $status['last4'] !== null ? mb_substr(...) : null, as mb_substr(...) to all (SettingsResource::providers)
    public function test_one_who_may_only_view_reads_whether_a_key_is_set_and_no_character_of_it()
    {
        Gate::define('configurePlexus', fn (?Authenticatable $user) => false);

        $response = $this->getJson('/plexus/api/settings')->assertOk();

        $this->assertSame(['configure' => false], $response->json('can'));
        $this->assertSame(['name' => 'anthropic', 'set' => true, 'last4' => null, 'default' => true, 'models' => 1], $response->json('providers.0'));
        $this->assertStringNotContainsString('abcd', $response->getContent());
    }

    // Fails without: 'migrated' => $this->options->migrated(), (SettingsResource::show)
    public function test_a_host_that_has_not_run_the_migration_reads_the_configs_values_and_migrated_false()
    {
        $answer = $this->withoutOptionsMigration(fn () => $this->settings());

        $this->assertFalse($answer['migrated']);
        $this->assertSame(['value' => 50, 'config' => 50, 'from' => 'config', 'at' => null, 'actor' => null], $answer['values']['max_steps']);
        $this->assertSame(['claude-a'], array_column($answer['models'], 'model'));
    }

    // Fails without: 'path' => Address::prefix(), (SettingsResource::wiring)
    public function test_the_wiring_is_read_from_the_config()
    {
        config(['plexus.connection' => null, 'plexus.queue.connection' => 'redis', 'plexus.queue.name' => 'plexus', 'plexus.hooks.path' => 'hooks', 'plexus.hooks.max_bytes' => 65536]);

        $this->assertSame([
            'path' => 'plexus',
            'connection' => 'testing',
            'queue' => ['connection' => 'redis', 'name' => 'plexus'],
            'hooks' => ['path' => 'hooks', 'max_bytes' => 65536],
        ], $this->settings()['wiring']);
    }

    /** Two versions of `decide` (the older naming $older, the newer $newer) and `support`, whose case set's judge names $judge. */
    private function flowsNaming(string $older, string $newer, string $judge): void
    {
        $plexus = $this->app->make(Plexus::class);
        foreach ([['decide', $older], ['decide', $newer], ['support', $newer]] as [$slug, $model]) {
            $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
            $file['flow'] = ['slug' => $slug, 'name' => ucfirst($slug)];
            $file['version']['graph']['nodes'][1]['config']['model'] = $model;
            $plexus->import($file);
        }
        $cases = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
        $plexus->cases('support', $cases + ['judge' => ['model' => $judge, 'instructions' => 'Judge it.']]);
    }

    // Fails without: $uses[$model]['nodes'][] = ['flow' => ..., 'version' => (int) $version->number, 'node' => ...]; (ModelUses::everyModel)
    public function test_the_uses_of_a_model_are_every_node_of_every_version_and_every_case_sets_judge()
    {
        config(['plexus.prices' => ['m-old' => ['input' => 1, 'output' => 1], 'm-new' => ['input' => 1, 'output' => 1]]]);
        $this->flowsNaming('m-old', 'm-new', 'm-old');

        $this->assertSame(['nodes' => [['flow' => 'decide', 'version' => 1, 'node' => 'decide']], 'judges' => ['support']], ModelUses::of('m-old'));
        $this->assertSame(['nodes' => [['flow' => 'decide', 'version' => 2, 'node' => 'decide'], ['flow' => 'support', 'version' => 1, 'node' => 'decide']], 'judges' => []], ModelUses::of('m-new'));
        $this->assertSame(['nodes' => [], 'judges' => []], ModelUses::of('claude-a'));

        $models = collect($this->settings()['models'])->keyBy('model');
        $this->assertSame(2, $models['m-old']['used_by']);
        $this->assertSame(2, $models['m-new']['used_by']);
        $this->assertSame(0, $models['claude-a']['used_by']);
    }

    // Fails without: 'change' => $last === null ? null : (int) $last, (Options::stamp)
    public function test_the_stamp_moves_with_a_change_row_alone()
    {
        $before = $this->settings()['stamp'];
        OptionChange::create(['subject' => 'The most steps a run may take', 'before' => null, 'after' => 7, 'via' => 'code']);

        $this->assertNotSame($before, $this->settings()['stamp']);
    }

    // Fails without: $read(Option::query()->orderBy('id'))->get()->all(), as the rows the instance holds (Options::stamp)
    public function test_the_stamp_is_read_afresh_not_from_the_rows_an_instance_already_holds()
    {
        $options = $this->app->make(Options::class);
        $options->get('max_steps');
        $before = $options->stamp();

        DB::table('plexus_options')->insert(['key' => 'max_steps', 'value' => '7', 'via' => 'code', 'updated_at' => '2026-12-07 10:00:00']);

        $this->assertNotSame($before, $options->stamp());
        $this->assertSame(50, $options->get('max_steps'), 'The values the instance read are kept for its request.');
    }

    // Fails without: the null `at` of a value, a model and a change whose row holds no time (SettingsResource, ModelCatalog).
    public function test_a_row_with_no_stored_time_has_no_time()
    {
        DB::table('plexus_options')->insert(['key' => 'max_steps', 'value' => '7', 'via' => 'code', 'updated_at' => null]);
        DB::table('plexus_catalog_models')->insert(['model' => 'claude-b', 'via' => 'code', 'updated_at' => null]);
        DB::table('plexus_option_changes')->insert(['subject' => 'The most steps a run may take', 'via' => 'code', 'created_at' => null]);

        $answer = $this->settings();

        $this->assertSame(['value' => 7, 'config' => 50, 'from' => 'here', 'at' => null, 'actor' => null], $answer['values']['max_steps']);
        $model = array_column($answer['models'], null, 'model')['claude-b'];
        $this->assertArrayHasKey('at', $model);
        $this->assertNull($model['at']);
        $change = $this->getJson('/plexus/api/settings/changes')->assertOk()->json('data.0');
        $this->assertArrayHasKey('at', $change);
        $this->assertNull($change['at']);
    }

    // Fails without: ->orderByDesc('id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1) (SettingsResource::changes)
    public function test_the_changes_are_read_newest_first_fifty_a_page()
    {
        Carbon::setTestNow('2026-12-07 10:00:00');
        foreach (range(1, 51) as $n) {
            OptionChange::create(['subject' => "The most steps a run may take {$n}", 'before' => $n - 1, 'after' => $n, 'actor' => $n === 51 ? 'ada@example.com' : null, 'via' => $n === 51 ? 'dashboard' : 'console']);
        }

        $first = $this->getJson('/plexus/api/settings/changes')->assertOk();

        $this->assertSame(['data', 'next_page'], array_keys($first->json()));
        $this->assertCount(50, $first->json('data'));
        $this->assertSame(2, $first->json('next_page'));
        $this->assertSame(['at' => '2026-12-07T10:00:00Z', 'actor' => 'ada@example.com', 'via' => 'dashboard', 'subject' => 'The most steps a run may take 51', 'before' => 50, 'after' => 51], $first->json('data.0'));
        $this->assertSame(
            ['data' => [['at' => '2026-12-07T10:00:00Z', 'actor' => null, 'via' => 'console', 'subject' => 'The most steps a run may take 1', 'before' => 0, 'after' => 1]], 'next_page' => null],
            $this->getJson('/plexus/api/settings/changes?page=2')->assertOk()->json(),
        );
    }

    // Fails without: ListParameters::pageOf() reading no such page, and the 422 with ListParameters::sentence('page') (SettingsController::changes)
    public function test_a_page_that_is_no_whole_number_of_one_or_more_is_refused()
    {
        foreach (['0', 'abc', '-1', '1.5'] as $page) {
            $this->getJson('/plexus/api/settings/changes?page='.$page)->assertStatus(422)->assertExactJson(['message' => 'page must be a whole number of 1 or more.']);
        }
        $this->getJson('/plexus/api/settings/changes?page[]=1')->assertStatus(422)->assertExactJson(['message' => 'page must be a whole number of 1 or more.']);
        $this->getJson('/plexus/api/settings/changes?page=99999999999')->assertOk()->assertExactJson(['data' => [], 'next_page' => null]);
    }

    // Fails without: if (! $this->options->migrated()) { return ['data' => [], 'next_page' => null]; } (SettingsResource::changes)
    public function test_a_host_that_has_not_run_the_migration_reads_no_change()
    {
        $this->withoutOptionsMigration(fn () => $this->getJson('/plexus/api/settings/changes')->assertOk()->assertExactJson(['data' => [], 'next_page' => null]));
    }

    // Fails without: $stamp = $this->options->stamp(); as the first line of show(), before $this->models() (SettingsResource::show)
    public function test_the_stamp_is_read_before_the_rows_the_page_shows()
    {
        // A save between the two reads then makes the page's next save stale, never lost: the stamp is the older.
        $tables = [];
        DB::listen(function (QueryExecuted $query) use (&$tables) {
            if (preg_match('/^select .* from [`"](plexus_options|plexus_catalog_models|plexus_option_changes)[`"]/', $query->sql, $found) === 1) {
                $tables[] = $found[1];
            }
        });

        $this->settings();

        $this->assertSame(['plexus_options', 'plexus_catalog_models', 'plexus_option_changes'], array_slice($tables, 0, 3));
    }

    // Fails without: $values['evaluations.monthly_limit_usd']['spent'] = ['usd' => $month['usd'], 'partial' => $month['partial']]; (SettingsResource::values)
    public function test_the_evaluations_ceiling_is_read_with_what_was_spent_this_month()
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
        foreach ([['3.000000', '2026-12-02 09:00:00', false], ['0.400000', '2026-12-10 09:00:00', true], ['9.000000', '2026-11-30 09:00:00', false]] as [$cost, $started, $partial]) {
            Evaluation::create([
                'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'version_hash' => $version->hash, 'cases_hash' => str_repeat('a', 64),
                'status' => 'passed', 'runs' => 1, 'cost_usd' => $cost, 'started_at' => $started, 'cost_partial' => $partial,
            ]);
        }

        $values = $this->settings()['values'];

        $this->assertSame(['usd' => '3.40', 'partial' => true], $values['evaluations.monthly_limit_usd']['spent'] ?? null);
        $this->assertArrayNotHasKey('spent', $values['max_steps']);
    }
}
