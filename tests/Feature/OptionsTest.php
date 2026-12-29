<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The values set here are read over the config's, and a settings table is never the reason a run fails. */
class OptionsTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIGURED = [
        'max_prompt_bytes' => 2048,
        'max_steps' => 12,
        'evaluations.monthly_limit_usd' => 25.5,
        'retention_days' => 30,
        'abandoned_minutes' => 20,
        'digest.to' => 'ops@example.com',
        'waits.to' => 'editor@example.com',
        'waits.shown_characters' => 500,
        'failures.to' => 'oncall@example.com',
    ];

    // Fails without: return $row === null ? config("plexus.{$key}") : $row->value; (Options::get, the config's side)
    public function test_with_no_row_each_key_is_the_configs()
    {
        foreach (self::CONFIGURED as $key => $value) {
            config(["plexus.{$key}" => $value]);
        }

        $options = $this->app->make(Options::class);
        $this->assertSame(array_keys(self::CONFIGURED), Options::OVERRIDABLE);
        foreach (Options::OVERRIDABLE as $key) {
            $this->assertSame(config('plexus.'.$key), $options->get($key), $key);
            $this->assertSame(['from' => 'config', 'at' => null, 'actor' => null], $options->source($key), $key);
        }
    }

    // Fails without: return $row === null ? config("plexus.{$key}") : $row->value; (Options::get, the row's side)
    public function test_a_stored_value_is_used_instead_of_the_configs()
    {
        $this->travelTo('2026-12-07 09:30:00');
        Option::create(['key' => 'max_steps', 'value' => 7, 'via' => 'code']);
        Option::create(['key' => 'digest.to', 'value' => ['ada@example.com', 'bo@example.com'], 'actor' => 'ada@example.com', 'via' => 'dashboard']);

        $options = $this->app->make(Options::class);

        $this->assertSame(7, $options->get('max_steps'));
        $this->assertSame(['ada@example.com', 'bo@example.com'], $options->get('digest.to'));
        $this->assertSame(config('plexus.retention_days'), $options->get('retention_days'));

        $source = $options->source('max_steps');
        $this->assertSame('here', $source['from']);
        $this->assertInstanceOf(CarbonInterface::class, $source['at']);
        $this->assertSame('2026-12-07 09:30:00', $source['at']->format('Y-m-d H:i:s'));
        $this->assertNull($source['actor']);
        $this->assertSame('ada@example.com', $options->source('digest.to')['actor']);
    }

    // Fails without: Options::addresses() reading a text or a list, trimmed, with the empty dropped.
    public function test_addresses_reads_a_text_or_a_list_and_drops_the_empty()
    {
        $options = $this->app->make(Options::class);
        $read = function (mixed $value) use ($options) {
            config(['plexus.waits.to' => $value]);

            return $options->addresses('waits.to');
        };

        $this->assertSame(['a@x.io', 'b@x.io'], $read('a@x.io, ,b@x.io'));
        $this->assertSame(['a@x.io', 'b@x.io'], $read(['a@x.io', ' b@x.io ']));
        $this->assertSame([], $read(null));
        $this->assertSame([], $read(5));
    }

    // Fails without: PositiveInt::of($this->get('waits.shown_characters')) ?? self::SHOWN_CHARACTERS
    public function test_the_most_a_waits_mail_shows_is_20000_unless_a_whole_number_above_zero_is_set()
    {
        $read = fn () => $this->app->make(Options::class)->shownCharacters();
        config(['plexus.waits' => ['to' => 'a@example.com']]);
        $this->assertSame(20000, $read(), 'A config published with no key.');

        foreach ([null, 0, -5, 'many', 1.5] as $value) {
            config(['plexus.waits.shown_characters' => $value]);
            $this->assertSame(20000, $read(), var_export($value, true));
        }
        config(['plexus.waits.shown_characters' => 500]);
        $this->assertSame(500, $read());

        Option::create(['key' => 'waits.shown_characters', 'value' => 7, 'via' => 'code']);
        // The row is read by the next request.
        $this->app->forgetScopedInstances();
        $this->assertSame(7, $read());
    }

    // Fails without: if (! in_array($key, self::OVERRIDABLE, true)) { throw new \InvalidArgumentException(...); } (Options::row)
    public function test_a_key_not_overridable_is_refused()
    {
        Option::create(['key' => 'path', 'value' => 'elsewhere', 'via' => 'code']);
        $options = $this->app->make(Options::class);

        foreach (['get', 'source'] as $method) {
            try {
                $options->{$method}('path');
                $this->fail("{$method}('path') was answered.");
            } catch (\InvalidArgumentException $refused) {
                $this->assertSame('path is not a value that can be set here.', $refused->getMessage());
            }
        }
    }

    // Fails without: report($e); (Options::rows)
    public function test_a_read_that_throws_is_reported_and_the_configs_value_is_used()
    {
        Option::create(['key' => 'max_steps', 'value' => 7, 'via' => 'code']);
        Exceptions::fake();
        DB::listen(function (QueryExecuted $query) {
            if (preg_match('/^select .* from [`"]plexus_options[`"]/', $query->sql)) {
                throw new \RuntimeException('The options cannot be read.');
            }
        });

        $options = $this->app->make(Options::class);

        $this->assertSame(config('plexus.max_steps'), $options->get('max_steps'));
        $this->assertSame('config', $options->source('max_steps')['from']);
        $this->assertTrue($options->migrated());
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The options cannot be read.');
        Exceptions::assertReportedCount(1);
    }

    // Fails without: report($e); (Options::tablesThere)
    public function test_a_check_of_the_tables_that_throws_is_reported_and_the_configs_value_is_used()
    {
        Option::create(['key' => 'max_steps', 'value' => 7, 'via' => 'code']);
        Exceptions::fake();
        DB::listen(function (QueryExecuted $query) {
            if (str_contains($query->sql, "'plexus_options'") || in_array('plexus_options', $query->bindings, true)) {
                throw new \RuntimeException('The schema cannot be read.');
            }
        });

        $options = $this->app->make(Options::class);

        $this->assertFalse($options->migrated());
        $this->assertSame(config('plexus.max_steps'), $options->get('max_steps'));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The schema cannot be read.');
        Exceptions::assertReportedCount(1);
    }

    // Fails without: $this->app->scoped(Options::class); (PlexusServiceProvider::register)
    public function test_the_rows_are_read_once_a_request()
    {
        $option = Option::create(['key' => 'max_steps', 'value' => 7, 'via' => 'code']);
        $reads = 0;
        $models = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads, &$models) {
            $reads += preg_match('/^select .* from [`"]plexus_options[`"]/', $query->sql);
            $models += preg_match('/plexus_catalog_models/', $query->sql);
        });

        $this->assertSame(7, $this->app->make(Options::class)->get('max_steps'));
        $option->update(['value' => 9]);
        $this->assertSame(7, $this->app->make(Options::class)->get('max_steps'));
        $this->assertSame(1, $reads);

        // The next request, or the next job of a queue worker, reads them again.
        $this->app->forgetScopedInstances();
        $this->assertSame(9, $this->app->make(Options::class)->get('max_steps'));
        $this->assertSame(2, $reads);
        $this->assertSame(0, $models, 'A value is asked without reading the models.');
    }

    // Fails without: Options::rows reading only plexus_options (a get that also reads the models, or asks the tables twice)
    public function test_a_request_reads_the_settings_in_two_queries()
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $run = Run::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual', 'status' => 'running', 'input' => [], 'started_at' => now()]);
        $this->app->forgetScopedInstances();
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen) {
            if (str_contains($query->sql, 'plexus_options') || str_contains($query->sql, 'plexus_catalog_models') || str_contains($query->sql, 'plexus_option_changes')) {
                $seen[] = $query->sql;
            }
        });

        $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk();
        $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk();

        $this->assertCount(2, $seen, implode("\n", $seen));
        $this->assertMatchesRegularExpression('/plexus_options/', $seen[0]);
        $this->assertMatchesRegularExpression('/^select .* from [`"]plexus_options[`"]/', $seen[1]);
    }

    // Fails without: 'models' => array_map(fn (CatalogModel $row) => [...], $models), (Options::stamp)
    public function test_the_stamp_moves_with_a_value_and_a_model_and_not_with_a_read()
    {
        $stamp = fn () => tap($this->app->make(Options::class)->stamp(), fn () => $this->app->forgetScopedInstances());

        $empty = $stamp();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $empty);
        $this->assertSame($empty, $stamp());

        $option = Option::create(['key' => 'max_steps', 'value' => 7, 'via' => 'code']);
        $withValue = $stamp();
        $this->assertNotSame($empty, $withValue);

        $option->update(['value' => 8]);
        $changed = $stamp();
        $this->assertNotSame($withValue, $changed);

        $model = CatalogModel::create(['model' => 'claude-haiku-4-5', 'provider' => 'anthropic', 'prices' => ['input' => 1, 'output' => 5], 'added' => true, 'via' => 'code']);
        $withModel = $stamp();
        $this->assertNotSame($changed, $withModel);

        $model->update(['off' => true]);
        $this->assertNotSame($withModel, $stamp());
        $this->assertSame($stamp(), $stamp());
    }

    // Fails without: the row's temperature in 'models' => array_map(fn (CatalogModel $row) => [...], $models), (Options::stamp)
    public function test_the_stamp_moves_with_a_models_temperature_alone_and_a_row_with_none_keeps_its_stamp()
    {
        $this->travelTo('2026-12-20 10:00:00');
        $stamp = fn () => tap($this->app->make(Options::class)->stamp(), fn () => $this->app->forgetScopedInstances());
        $model = CatalogModel::create(['model' => 'gpt-x', 'provider' => 'openai', 'added' => true, 'via' => 'code']);
        $none = $stamp();

        $model->update(['temperature' => 1.5]);
        $this->assertNotSame($none, $stamp());

        $model->update(['temperature' => null]);
        $this->assertSame($none, $stamp());
    }

    // Fails without: if (Cache::get($key) === true) { return true; } (RememberedTables::there)
    public function test_plexus_options_seen_once_is_not_asked_for_again_until_the_cache_forgets_it()
    {
        Option::create(['key' => 'max_steps', 'value' => 7, 'via' => 'code']);
        $checks = 0;
        DB::listen(function (QueryExecuted $query) use (&$checks) {
            $checks += (int) (str_contains($query->sql, "'plexus_options'") || in_array('plexus_options', $query->bindings, true));
        });
        $read = function () {
            $this->app->forgetScopedInstances();

            return $this->app->make(Options::class)->get('max_steps');
        };

        $this->assertSame(7, $read());
        $this->assertSame(1, $checks);
        $this->assertTrue(Cache::get('plexus:options-table'));

        // The next request: the table was seen, so the schema is not asked.
        $this->assertSame(7, $read());
        $this->assertSame(1, $checks);

        // A store that forgot it (cache:clear) means asking again.
        Cache::forget('plexus:options-table');
        $this->assertSame(7, $read());
        $this->assertSame(2, $checks);
    }

    // Fails without: catch (Throwable $e) { report($e); return $check(); } (RememberedTables::there)
    public function test_a_cache_store_that_throws_is_reported_and_the_schema_is_asked()
    {
        Option::create(['key' => 'max_steps', 'value' => 7, 'via' => 'code']);
        Exceptions::fake();
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('The cache cannot be read.'));
        $checks = 0;
        DB::listen(function (QueryExecuted $query) use (&$checks) {
            $checks += (int) (str_contains($query->sql, "'plexus_options'") || in_array('plexus_options', $query->bindings, true));
        });

        $this->assertSame(7, $this->app->make(Options::class)->get('max_steps'));

        $this->assertSame(1, $checks);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The cache cannot be read.');
        Exceptions::assertReportedCount(1);
    }
}
