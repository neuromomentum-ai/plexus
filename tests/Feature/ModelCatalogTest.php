<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Gateway\Anthropic\Concerns\BuildsTextRequests;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Engine\Prices;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\RememberedTables;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutOptionsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * The models Plexus brings with their prices, under the host's config('plexus.prices') and the models set in the
 * dashboard: a price is looked for by source first (set here, the config, the catalog), and within a source by the id
 * that answered before the id asked for.
 */
class ModelCatalogTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;
    use WithoutOptionsMigration;

    private const LISTED = [
        ['model' => 'claude-x-20261001', 'provider' => 'anthropic', 'input' => 3.0, 'output' => 15.0, 'cache_read' => 0.3, 'cache_write' => 3.75],
        ['model' => 'claude-y', 'provider' => 'anthropic', 'input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25],
    ];

    private const EFFORTS = [
        ['model' => 'claude-x-20261001', 'provider' => 'anthropic', 'input' => 3.0, 'output' => 15.0, 'cache_read' => 0.3, 'cache_write' => 3.75, 'efforts' => ['low', 'high']],
        ['model' => 'claude-y', 'provider' => 'anthropic', 'input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25],
    ];

    /** @return array{model: string, provider: string, path: list<string>, values: list<string>} */
    private static function anthropic(string $model, array $values): array
    {
        return ['model' => $model, 'provider' => 'anthropic', 'path' => ['output_config', 'effort'], 'values' => $values];
    }

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function catalog(): ModelCatalog
    {
        return new ModelCatalog(self::LISTED);
    }

    /** @return array{input: float, output: float, cache_read: float, cache_write: float} */
    private static function pricesOf(array $entry): array
    {
        return ['input' => $entry['input'], 'output' => $entry['output'], 'cache_read' => $entry['cache_read'], 'cache_write' => $entry['cache_write']];
    }

    // Fails without: if (isset($this->listed[$id])) { return $this->listed[$id]['prices']; } (ModelCatalog::priceOf, the catalog's side)
    public function test_a_model_the_config_does_not_price_takes_the_catalogs_price()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1]]]);
        $file = require __DIR__.'/../../resources/models/anthropic.php';
        $haiku = collect($file)->firstWhere('model', 'claude-haiku-4-5');

        $this->assertSame(self::pricesOf(self::LISTED[1]), $this->catalog()->priceOf('claude-y'));
        $this->assertSame(self::pricesOf($haiku), Prices::find('claude-haiku-4-5'));
        $this->assertSame(['input' => 1], Prices::find('m1'));
        $this->assertNull(Prices::find('not-a-model', null));
    }

    // Fails without: Prices::columns, the seven columns a step and a judge's record hold of one call
    public function test_the_columns_of_a_call_hold_its_model_tokens_and_cost()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 2]]]);
        $columns = fn (string $model, ?float $cost) => [
            'provider' => 'anthropic', 'model' => $model, 'input_tokens' => 10, 'output_tokens' => 5,
            'cache_read_tokens' => 3, 'cache_write_tokens' => 4, 'cost_usd' => $cost,
        ];

        $this->assertSame($columns('m1', (10 * 1 + 5 * 2) / 1_000_000), Prices::columns(new Usage('anthropic', 'm1', 10, 5, 3, 4)));
        $this->assertSame($columns('not-a-model', null), Prices::columns(new Usage('anthropic', 'not-a-model', 10, 5, 3, 4)));
        $this->assertSame([
            'provider' => null, 'model' => null, 'input_tokens' => 0, 'output_tokens' => 0,
            'cache_read_tokens' => 0, 'cache_write_tokens' => 0, 'cost_usd' => null,
        ], Prices::columns(null));
    }

    // Fails without: if (isset($prices[$id])) { return $prices[$id]; } (ModelCatalog::priceOf, the config's side)
    public function test_the_configs_price_wins_over_the_catalogs_for_the_same_id()
    {
        config(['plexus.prices' => ['claude-y' => ['input' => 9, 'output' => 9]]]);

        $this->assertSame(['input' => 9, 'output' => 9], $this->catalog()->priceOf('claude-y'));
        $this->assertSame(['input' => 9, 'output' => 9], $this->catalog()->priceOf(null, 'claude-y'));
    }

    // Fails without: the three loops of ModelCatalog::priceOf, one source after another over every id (taken out as one
    // loop over the ids that asks each source in turn)
    public function test_the_configs_alias_wins_over_the_catalogs_dated_id_the_provider_answered()
    {
        config(['plexus.prices' => ['claude-x' => ['input' => 2, 'output' => 8]]]);

        $this->assertSame(['input' => 2, 'output' => 8], $this->catalog()->priceOf('claude-x-20261001', 'claude-x'));
        $this->assertSame(self::pricesOf(self::LISTED[0]), $this->catalog()->priceOf('claude-x-20261001', 'claude-z'));
    }

    // Fails without: && ! array_key_exists($id, $prices) (ModelCatalog::priceOf: the catalog is not asked for a model the config leaves unpriced)
    public function test_a_config_entry_of_null_keeps_the_model_unpriced_though_the_catalog_lists_it()
    {
        config(['plexus.prices' => ['claude-y' => null, 'claude-haiku-4-5' => null]]);

        $this->assertNull($this->catalog()->priceOf('claude-y'));
        $this->assertNull(Prices::find('claude-haiku-4-5'));
        $entry = collect($this->catalog()->all())->firstWhere('model', 'claude-y');
        $this->assertSame(['anthropic', null, 'config'], [$entry['provider'], $entry['prices'], $entry['from']]);

        // A price set here still wins over the config's word.
        CatalogModel::create(['model' => 'claude-y', 'prices' => ['input' => 4], 'via' => 'code']);
        $this->assertSame(['input' => 4], $this->catalog()->priceOf('claude-y'));
    }

    // Fails without: if (isset($rows[$id]) && $rows[$id]->prices !== null) { return $rows[$id]->prices; } (ModelCatalog::priceOf, the side set here)
    public function test_a_price_set_here_wins_over_both()
    {
        config(['plexus.prices' => ['claude-y' => ['input' => 9], 'claude-x' => ['input' => 2]]]);
        CatalogModel::create(['model' => 'claude-y', 'prices' => ['input' => 4, 'output' => 4, 'cache_read' => 0, 'cache_write' => 0], 'via' => 'code']);
        CatalogModel::create(['model' => 'claude-x-20261001', 'prices' => ['input' => 7, 'output' => 7, 'cache_read' => 0, 'cache_write' => 0], 'via' => 'code']);

        $this->assertSame(['input' => 4, 'output' => 4, 'cache_read' => 0, 'cache_write' => 0], $this->catalog()->priceOf('claude-y'));
        $this->assertSame(['input' => 7, 'output' => 7, 'cache_read' => 0, 'cache_write' => 0], $this->catalog()->priceOf('claude-x', 'claude-x-20261001'));
    }

    // Fails without: && $rows[$id]->prices !== null (ModelCatalog::priceOf: a row that sets no prices is no price)
    public function test_a_row_that_sets_only_the_provider_keeps_the_configs_price()
    {
        config(['plexus.prices' => ['house-model' => ['input' => 2, 'output' => 6]]]);
        CatalogModel::create(['model' => 'house-model', 'provider' => 'openai', 'via' => 'code']);

        $catalog = $this->catalog();

        $this->assertSame(['input' => 2, 'output' => 6], $catalog->priceOf('house-model'));
        $entry = collect($catalog->all())->firstWhere('model', 'house-model');
        $this->assertSame(['openai', ['input' => 2, 'output' => 6], 'config'], [$entry['provider'], $entry['prices'], $entry['from']]);
    }

    // Fails without: array_filter($this->all(), fn (array $model) => ! $model['off']) (ModelCatalog::choosable)
    public function test_a_model_turned_off_keeps_its_price_and_leaves_the_list()
    {
        CatalogModel::create(['model' => 'claude-y', 'off' => true, 'via' => 'code']);

        $catalog = $this->catalog();

        $this->assertSame(self::pricesOf(self::LISTED[1]), $catalog->priceOf('claude-y'));
        $this->assertSame(['claude-x-20261001'], $catalog->choosable());
        $this->assertTrue(collect($catalog->all())->firstWhere('model', 'claude-y')['off']);
    }

    // Fails without: 'models' => $catalog->choosable(), 'default_model' => $catalog->default(), (RegistryController)
    public function test_the_registrys_models_are_the_choosable_catalog()
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        config(['plexus.prices' => ['b-model' => [], 'a-model' => [], '4' => []]]);
        CatalogModel::create(['model' => 'claude-haiku-4-5', 'off' => true, 'via' => 'code']);
        CatalogModel::create(['model' => 'claude-opus-5-5', 'is_default' => true, 'via' => 'code']);

        $response = $this->getJson('/plexus/api/registry')->assertOk();

        $models = $response->json('models');
        $this->assertSame((new ModelCatalog)->choosable(), $models);
        $this->assertContains('claude-opus-5-5', $models);
        $this->assertNotContains('claude-haiku-4-5', $models);
        $this->assertSame(['4', 'a-model', 'b-model'], array_slice($models, 0, 3));
        $this->assertSame('claude-opus-5-5', $response->json('default_model'));
    }

    // Fails without: if ($row->is_default && ! $row->off) (ModelCatalog::default)
    public function test_the_default_is_the_model_set_as_default_here_and_none_without_one()
    {
        $this->assertNull($this->catalog()->default());

        CatalogModel::create(['model' => 'claude-x-20261001', 'provider' => 'openai', 'via' => 'code']);
        $default = CatalogModel::create(['model' => 'claude-y', 'is_default' => true, 'via' => 'code']);

        $this->assertSame('claude-y', $this->catalog()->default());

        $default->update(['off' => true]);
        $this->assertNull($this->catalog()->default());
    }

    // Fails without: UtcSeconds::of($row->updated_at) (ModelCatalog::all)
    public function test_all_says_each_models_provider_prices_and_where_they_come_from()
    {
        $this->travelTo('2026-12-07 09:30:00');
        config(['plexus.prices' => ['claude-y' => ['input' => 9], 'house-model' => ['input' => 2], 'unpriced-model' => null]]);
        CatalogModel::create(['model' => 'my-model', 'provider' => 'mistral', 'prices' => ['input' => 1, 'output' => 2, 'cache_read' => 0, 'cache_write' => 0], 'added' => true, 'is_default' => true, 'actor' => 'ada@example.com', 'via' => 'dashboard']);

        $this->assertSame([
            ['model' => 'claude-x-20261001', 'provider' => 'anthropic', 'prices' => self::pricesOf(self::LISTED[0]), 'from' => 'plexus', 'under' => 'plexus', 'added' => false, 'off' => false, 'default' => false, 'at' => null, 'actor' => null, 'temperature' => null, 'temperature_here' => null, 'temperature_by_sdk' => true],
            ['model' => 'claude-y', 'provider' => 'anthropic', 'prices' => ['input' => 9], 'from' => 'config', 'under' => 'config', 'added' => false, 'off' => false, 'default' => false, 'at' => null, 'actor' => null, 'temperature' => null, 'temperature_here' => null, 'temperature_by_sdk' => true],
            ['model' => 'house-model', 'provider' => null, 'prices' => ['input' => 2], 'from' => 'config', 'under' => 'config', 'added' => false, 'off' => false, 'default' => false, 'at' => null, 'actor' => null, 'temperature' => null, 'temperature_here' => null, 'temperature_by_sdk' => false],
            ['model' => 'my-model', 'provider' => 'mistral', 'prices' => ['input' => 1, 'output' => 2, 'cache_read' => 0, 'cache_write' => 0], 'from' => 'here', 'under' => null, 'added' => true, 'off' => false, 'default' => true, 'at' => '2026-12-07T09:30:00Z', 'actor' => 'ada@example.com', 'temperature' => null, 'temperature_here' => null, 'temperature_by_sdk' => false],
            ['model' => 'unpriced-model', 'provider' => null, 'prices' => null, 'from' => 'config', 'under' => 'config', 'added' => false, 'off' => false, 'default' => false, 'at' => null, 'actor' => null, 'temperature' => null, 'temperature_here' => null, 'temperature_by_sdk' => false],
        ], $this->catalog()->all());
        $this->assertNull($this->catalog()->priceOf('unpriced-model'));
    }

    // Fails without: $all[$id] = [...($all[$id] ?? self::blank($id, 'config')), 'prices' => $prices, 'from' => 'config', 'under' => 'config']; as without 'under' => 'config' (ModelCatalog::all)
    public function test_all_says_what_lies_beneath_what_is_set_here_the_config_before_plexus_and_nothing_under_a_model_added_here()
    {
        config(['plexus.prices' => ['claude-y' => ['input' => 9], 'house-model' => ['input' => 2]]]);
        foreach (['claude-x-20261001', 'claude-y', 'house-model'] as $model) {
            CatalogModel::create(['model' => $model, 'prices' => ['input' => 4, 'output' => 8, 'cache_read' => 0, 'cache_write' => 0], 'via' => 'code']);
        }
        CatalogModel::create(['model' => 'my-model', 'provider' => 'mistral', 'prices' => ['input' => 1, 'output' => 2, 'cache_read' => 0, 'cache_write' => 0], 'added' => true, 'via' => 'code']);

        $all = $this->catalog()->all();

        $this->assertSame(['claude-x-20261001' => 'plexus', 'claude-y' => 'config', 'house-model' => 'config', 'my-model' => null], array_column($all, 'under', 'model'));
        $this->assertSame(['here'], array_values(array_unique(array_column($all, 'from'))));
    }

    // Fails without: 'prices' => null, (ModelCatalog::blank)
    public function test_a_model_with_no_price_has_prices_null_and_one_priced_at_zero_keeps_its_empty_entry()
    {
        config(['plexus.prices' => ['unpriced-model' => null, 'zero-model' => []]]);
        CatalogModel::create(['model' => 'named-here', 'provider' => 'openai', 'via' => 'code']);

        $prices = array_column($this->catalog()->all(), 'prices', 'model');

        $this->assertNull($prices['unpriced-model']);
        $this->assertNull($prices['named-here']);
        $this->assertSame([], $prices['zero-model']);
        $this->assertSame([], $this->catalog()->priceOf('zero-model'));
    }

    // Fails without: if (! $this->tableThere()) { return $this->rows = []; } (ModelCatalog::rows: the read then throws, is reported and counted)
    public function test_without_the_migration_the_config_and_the_catalog_price_and_no_row_is_read()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1]]]);
        Exceptions::fake();
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            $reads += preg_match('/^select .* from [`"]plexus_catalog_models[`"]/', $query->sql);
        });

        $seen = $this->withoutOptionsMigration(fn () => [$this->catalog()->priceOf('m1'), $this->catalog()->priceOf('claude-y'), $this->catalog()->choosable(), $this->catalog()->default()]);

        $this->assertSame([['input' => 1], self::pricesOf(self::LISTED[1]), ['claude-x-20261001', 'claude-y', 'm1'], null], $seen);
        $this->assertSame(0, $reads);
        Exceptions::assertNothingReported();
    }

    // Fails without: catch (Throwable $e) { report($e); return $this->rows = []; } (ModelCatalog::rows)
    public function test_a_read_that_throws_is_reported_and_the_config_and_the_catalog_price()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1]]]);
        CatalogModel::create(['model' => 'claude-y', 'prices' => ['input' => 4], 'via' => 'code']);
        Exceptions::fake();
        DB::listen(function (QueryExecuted $query) {
            if (preg_match('/^select .* from [`"]plexus_catalog_models[`"]/', $query->sql)) {
                throw new \RuntimeException('The models could not be read.');
            }
        });

        $catalog = $this->catalog();

        $this->assertSame(self::pricesOf(self::LISTED[1]), $catalog->priceOf('claude-y'));
        $this->assertSame(['input' => 1], $catalog->priceOf('m1'));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The models could not be read.');
    }

    // Fails without: if ($this->rows !== null) { return $this->rows; } (ModelCatalog::rows)
    public function test_the_rows_are_read_once_by_a_catalog()
    {
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            $reads += preg_match('/^select .* from [`"]plexus_catalog_models[`"]/', $query->sql);
        });

        $catalog = $this->catalog();
        $catalog->priceOf('claude-y');
        $catalog->all();
        $catalog->default();

        $this->assertSame(1, $reads);
    }

    // Fails without: $this->app->scoped(ModelCatalog::class); (PlexusServiceProvider::register)
    public function test_a_chat_run_reads_the_models_set_here_once()
    {
        $this->decide([
            'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 1]],
            'budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0],
        ]);
        $this->fake($this->answer('Hello.'));
        $plexus = $this->app->make(Plexus::class);
        $this->app->forgetScopedInstances();
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            $reads += preg_match('/^select .* from [`"]plexus_catalog_models[`"]/', $query->sql);
        });

        $run = $plexus->run('decide', ['text' => 'Hi'], $plexus->thread('decide', 'reader-1'), caller: 'ada');

        $this->assertSame('done', $run->fresh()->status);
        $this->assertNotNull($run->steps()->whereNotNull('cost_usd')->first(), 'The step was priced.');
        $this->assertSame(1, $reads);
    }

    // Fails without: catch (Throwable $e) { report($e); return false; } (RememberedTables::inSchemaOf)
    public function test_a_check_of_the_table_that_throws_is_reported_and_the_config_and_the_catalog_price()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1]]]);
        Exceptions::fake();
        DB::listen(function (QueryExecuted $query) {
            if (str_contains($query->sql, "'plexus_catalog_models'") || in_array('plexus_catalog_models', $query->bindings, true)) {
                throw new \RuntimeException('The schema cannot be read.');
            }
        });

        $catalog = $this->catalog();

        $this->assertSame(['input' => 1], $catalog->priceOf('m1'));
        $this->assertSame(self::pricesOf(self::LISTED[1]), $catalog->priceOf('claude-y'));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The schema cannot be read.');
        Exceptions::assertReportedCount(1);
    }

    // Fails without: RememberedTables::tableThere('plexus:catalog-table', ...) (ModelCatalog::tableThere)
    public function test_plexus_catalog_models_seen_once_is_not_asked_for_again_until_the_cache_forgets_it()
    {
        CatalogModel::create(['model' => 'claude-y', 'prices' => ['input' => 4], 'via' => 'code']);
        $checks = 0;
        DB::listen(function (QueryExecuted $query) use (&$checks) {
            $checks += (int) (str_contains($query->sql, "'plexus_catalog_models'") || in_array('plexus_catalog_models', $query->bindings, true));
        });
        $price = function () {
            $this->app->forgetScopedInstances();

            return Prices::find('claude-y');
        };

        $this->assertSame(['input' => 4], $price());
        $this->assertSame(1, $checks);
        $this->assertTrue(Cache::get('plexus:catalog-table'));

        $this->assertSame(['input' => 4], $price());
        $this->assertSame(1, $checks);

        Cache::forget('plexus:catalog-table');
        $this->assertSame(['input' => 4], $price());
        $this->assertSame(2, $checks);
    }

    // Fails without: RememberedTables::tableThere(), which reports a check that throws and answers no, and asks no more once it has seen the table
    public function test_a_check_of_a_table_that_throws_is_reported_and_answers_no()
    {
        Exceptions::fake();
        $checks = 0;
        $broken = true;
        DB::listen(function (QueryExecuted $query) use (&$checks, &$broken) {
            if (str_contains($query->sql, "'plexus_catalog_models'") || in_array('plexus_catalog_models', $query->bindings, true)) {
                $checks++;
                if ($broken) {
                    throw new \RuntimeException('The schema cannot be read.');
                }
            }
        });

        $this->assertFalse(RememberedTables::tableThere('plexus:a-table', CatalogModel::class));
        $this->assertFalse(Cache::has('plexus:a-table'));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The schema cannot be read.');
        Exceptions::assertReportedCount(1);

        $broken = false;
        $this->assertTrue(RememberedTables::tableThere('plexus:a-table', CatalogModel::class));
        $this->assertTrue(RememberedTables::tableThere('plexus:a-table', CatalogModel::class));
        $this->assertSame(2, $checks);
    }

    // Fails without: array_push($listed, ...(require $file)); (ModelCatalog::files)
    public function test_the_file_lists_each_model_once_with_its_provider_and_four_prices()
    {
        $file = require __DIR__.'/../../resources/models/anthropic.php';

        $this->assertNotEmpty($file);
        $this->assertSame(array_keys($file), range(0, count($file) - 1));
        $this->assertSame(count($file), count(array_unique(array_column($file, 'model'))));
        foreach ($file as $entry) {
            $this->assertSame(array_merge(['model', 'provider', 'input', 'output', 'cache_read', 'cache_write'], isset($entry['efforts']) ? ['efforts'] : []), array_keys($entry), $entry['model']);
            if (isset($entry['efforts'])) {
                $this->assertIsList($entry['efforts'], $entry['model']);
                $this->assertNotEmpty($entry['efforts'], $entry['model']);
                foreach ($entry['efforts'] as $effort) {
                    $this->assertIsString($effort, $entry['model']);
                    $this->assertNotSame('', $effort, $entry['model']);
                }
                $this->assertSame($entry['efforts'], array_values(array_unique($entry['efforts'])), $entry['model']);
            }
            $this->assertMatchesRegularExpression('/^claude-[a-z0-9-]+$/', $entry['model']);
            $this->assertSame('anthropic', $entry['provider']);
            foreach (['input', 'output', 'cache_read', 'cache_write'] as $price) {
                $this->assertIsFloat($entry[$price], $entry['model'].' '.$price);
                $this->assertGreaterThan(0, $entry[$price], $entry['model'].' '.$price);
            }
        }
        $this->assertNotEmpty(array_filter($file, fn (array $entry) => isset($entry['efforts'])), 'No brought model names its efforts.');
        config(['plexus.prices' => []]);
        $this->assertEqualsCanonicalizing(array_column($file, 'model'), (new ModelCatalog)->choosable());
    }

    // Fails without: 'efforts' => $entry['efforts'] ?? [] (ModelCatalog::keyed)
    public function test_a_models_efforts_are_the_brought_files_where_the_config_names_none()
    {
        $this->assertSame([self::anthropic('claude-x-20261001', ['low', 'high'])], (new ModelCatalog(self::EFFORTS))->efforts());
        $this->assertSame([], $this->catalog()->efforts());
    }

    // Fails without: the config's entry read before the file's efforts (ModelCatalog::efforts)
    public function test_a_config_entry_replaces_the_files_values_names_a_models_and_null_takes_them_away()
    {
        config(['plexus.efforts' => ['claude-x-20261001' => null, 'claude-y' => ['values' => ['minimal', 3, '', 'max', 'minimal']]]]);
        $this->assertSame([self::anthropic('claude-y', ['minimal', 'max'])], (new ModelCatalog(self::EFFORTS))->efforts());

        config(['plexus.efforts' => ['claude-x-20261001' => ['values' => ['medium']], 'claude-y' => ['values' => []]]]);
        $this->assertSame([self::anthropic('claude-x-20261001', ['medium'])], (new ModelCatalog(self::EFFORTS))->efforts());
    }

    // Fails without: the catalog's provider, as ModelCatalog::all() gives it, taken before the config entry's (ModelCatalog::efforts)
    public function test_the_catalogs_provider_picks_the_path_and_the_configs_only_where_the_catalog_has_none()
    {
        config([
            'plexus.prices' => ['house-model' => [], 'bare-model' => []],
            'plexus.efforts' => [
                'claude-y' => ['values' => ['low'], 'provider' => 'openai'],
                'house-model' => ['values' => ['low', 'high'], 'provider' => 'openai'],
                'bare-model' => ['values' => ['low']],
            ],
        ]);
        CatalogModel::create(['model' => 'claude-x-20261001', 'provider' => 'openai', 'via' => 'code']);

        $this->assertSame([
            ['model' => 'claude-x-20261001', 'provider' => 'openai', 'path' => ['reasoning', 'effort'], 'values' => ['low', 'high']],
            self::anthropic('claude-y', ['low']),
            ['model' => 'house-model', 'provider' => 'openai', 'path' => ['reasoning', 'effort'], 'values' => ['low', 'high']],
        ], (new ModelCatalog(self::EFFORTS))->efforts());
    }

    // Fails without: the `PATHS` lookup that leaves out a provider with no known path (ModelCatalog::efforts)
    public function test_a_provider_with_no_known_path_a_model_turned_off_and_one_the_catalog_does_not_list_have_no_efforts()
    {
        config(['plexus.efforts' => [
            'my-model' => ['values' => ['low']],
            'claude-y' => ['values' => ['low']],
            'nowhere-model' => ['values' => ['low'], 'provider' => 'anthropic'],
        ]]);
        CatalogModel::create(['model' => 'my-model', 'provider' => 'mistral', 'added' => true, 'via' => 'code']);
        CatalogModel::create(['model' => 'claude-x-20261001', 'off' => true, 'via' => 'code']);

        $this->assertSame([self::anthropic('claude-y', ['low'])], (new ModelCatalog(self::EFFORTS))->efforts());
    }

    // Fails without: the three sources read in their order.
    public function test_the_highest_temperature_is_settings_then_the_config_then_none(): void
    {
        config(['plexus.temperatures' => ['gpt-5.2' => 2, 'o-none' => null, 'mistral-large' => 1.5]]);
        CatalogModel::create(['model' => 'gpt-5.2', 'provider' => 'openai', 'temperature' => 1.2, 'added' => true, 'via' => 'dashboard']);
        // A row that sets no temperature leaves the config's.
        CatalogModel::create(['model' => 'mistral-large', 'provider' => 'mistral', 'prices' => ['input' => 2], 'added' => true, 'via' => 'dashboard']);
        $catalog = new ModelCatalog;
        $this->assertSame(1.2, $catalog->highest('gpt-5.2'));
        $this->assertSame(1.5, $catalog->highest('mistral-large'));
        $this->assertNull($catalog->highest('o-none'));
        $this->assertNull($catalog->highest('unknown'));
        $this->assertNull($catalog->highest(null));
    }

    // Fails without: 'temperature_here' in ModelCatalog::all(), the row's own number beside the highest resolved.
    public function test_each_model_says_the_temperature_set_here_beside_the_highest(): void
    {
        config([
            'plexus.prices' => ['mistral-large' => ['input' => 2], 'house-model' => ['input' => 1]],
            'plexus.temperatures' => ['mistral-large' => 1.5],
        ]);
        CatalogModel::create(['model' => 'gpt-5.2', 'provider' => 'openai', 'temperature' => 1.2, 'added' => true, 'via' => 'dashboard']);
        // A row the SDK decides for that still holds a number of its own.
        CatalogModel::create(['model' => 'claude-z', 'provider' => 'anthropic', 'temperature' => 0.7, 'added' => true, 'via' => 'dashboard']);

        $all = collect((new ModelCatalog([]))->all())->keyBy('model')->map(fn (array $model) => [$model['temperature'], $model['temperature_here']])->all();
        $this->assertSame(['claude-z' => [null, 0.7], 'gpt-5.2' => [1.2, 1.2], 'house-model' => [null, null], 'mistral-large' => [1.5, null]], $all);
    }

    // Fails without: the SDK's rule as the last word for Anthropic, whatever Settings and the config say.
    public function test_for_anthropic_the_sdks_rule_decides(): void
    {
        config(['plexus.temperatures' => ['claude-opus-5-5' => 1, 'claude-haiku-4-5' => null]]);
        CatalogModel::create(['model' => 'claude-opus-5-5', 'provider' => 'anthropic', 'temperature' => 1.5, 'via' => 'dashboard']);
        $catalog = new ModelCatalog;
        $this->assertNull($catalog->highest('claude-opus-5-5'));
        $this->assertSame(1.0, $catalog->highest('claude-haiku-4-5'));
        $this->assertSame(1.0, $catalog->highest('claude-3-haiku-20240307'));
        $this->assertTrue($catalog->byTheSdk('claude-not-in-the-catalog'));
        $this->assertFalse($catalog->byTheSdk('gpt-5.2'));
    }

    // Fails without: the catalog's rule and the SDK's being one rule.
    public function test_the_rule_is_the_sdks_own(): void
    {
        $trait = new \ReflectionClass(BuildsTextRequests::class);
        $this->assertStringContainsString(ModelCatalog::SDK_SENDS, file_get_contents($trait->getFileName()));
    }

    // Fails without: ModelCatalog::sent(), a number from 0 to the model's highest, none to a model of the SDK set to think
    public function test_what_is_sent_is_the_table_of_cases(): void
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/forms/temperature-cases.json'), true);

        foreach ($cases as $case) {
            // A model the SDK decides for takes its highest by the SDK's rule; any other, by the config.
            $model = ($case['sdk'] ?? false) ? 'claude-haiku-4-5' : 'm';
            config(['plexus.temperatures' => ['m' => $case['highest']]]);
            $options = ($case['thinking'] ?? false) ? ['thinking' => ['type' => 'enabled', 'budget_tokens' => 2048]] : null;
            $sent = (new ModelCatalog)->sent($case['stored'], $model, $options);
            if ($case['sent'] === null) {
                $this->assertNull($sent, json_encode($case));
            } else {
                $this->assertSame((float) $case['sent'], $sent, json_encode($case));
            }
        }
    }

    // Fails without: a thinking that is on read as an array whose type is not disabled (ModelCatalog::sent)
    public function test_a_thinking_is_on_unless_its_type_is_disabled(): void
    {
        $catalog = new ModelCatalog;
        $this->assertSame(0.7, $catalog->sent(0.7, 'claude-haiku-4-5', ['thinking' => ['type' => 'disabled']]));
        $this->assertNull($catalog->sent(0.7, 'claude-haiku-4-5', ['thinking' => ['type' => 'adaptive']]));
        $this->assertSame(0.7, $catalog->sent(0.7, 'claude-haiku-4-5', 'thinking'));
    }

    // Fails without: the row's attributes asked for its temperature before it is read (ModelCatalog::highest)
    public function test_before_the_temperature_migration_a_row_says_no_temperature_and_the_config_counts(): void
    {
        config(['plexus.temperatures' => ['mistral-large' => 1.5]]);
        $migration = require __DIR__.'/../../database/migrations/2026_12_20_000001_add_temperature_to_plexus_catalog_models.php';

        try {
            $migration->down();
            $this->openATransactionAgain();
            CatalogModel::create(['model' => 'mistral-large', 'provider' => 'mistral', 'via' => 'code']);
            CatalogModel::create(['model' => 'gpt-5.2', 'provider' => 'openai', 'via' => 'code']);
            Model::preventAccessingMissingAttributes();

            $catalog = new ModelCatalog(self::LISTED);
            $this->assertSame(1.5, $catalog->highest('mistral-large'));
            $this->assertNull($catalog->highest('gpt-5.2'));
            $this->assertSame(['claude-x-20261001' => null, 'claude-y' => null, 'gpt-5.2' => null, 'mistral-large' => 1.5], array_column($catalog->all(), 'temperature', 'model'));
        } finally {
            Model::preventAccessingMissingAttributes(false);
            $this->putOptionsMigrationBack();
        }
    }
}
