<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Engine\Prices;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\OptionChange;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Options, their history and the catalog's prices keep a whole float's fraction, as the page or the file wrote it. */
class OptionsKeepJsonTest extends TestCase
{
    use RefreshDatabase;

    /** A model of the catalog the package brings (resources/models/anthropic.php), whose prices there are floats. */
    private const FILE_MODEL = 'claude-opus-5-5';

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
        Gate::define('configurePlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        config(['plexus.max_steps' => 50, 'plexus.digest.to' => null, 'plexus.prices' => []]);
    }

    private function raw(string $table, int|string $id, string $column): mixed
    {
        return json_decode((string) DB::table($table)->where('id', $id)->value($column), false);
    }

    private function stamp(): string
    {
        return $this->getJson('/plexus/api/settings')->assertOk()->json('stamp');
    }

    /** A body as the page's JSON may send it, a whole number written 5.0. */
    private function send(string $method, string $uri, string $body): TestResponse
    {
        return $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function forgetRead(): void
    {
        $this->app->forgetScopedInstances();
        $this->app->forgetInstance(Options::class);
        $this->app->forgetInstance(ModelCatalog::class);
    }

    public function test_an_option_given_as_a_float_is_stored_and_read_as_that_float_and_the_other_types_are_as_they_were()
    {
        $float = Option::create(['key' => 'a', 'value' => 90.0, 'via' => 'code']);
        $int = Option::create(['key' => 'b', 'value' => 90, 'via' => 'code']);
        $string = Option::create(['key' => 'c', 'value' => 'x@example.com', 'via' => 'code']);

        $this->assertSame(90.0, $this->raw('plexus_options', $float->id, 'value'));
        $this->assertSame(90, $this->raw('plexus_options', $int->id, 'value'));
        $this->assertSame('x@example.com', $this->raw('plexus_options', $string->id, 'value'));
        $this->assertSame([90.0, 90, 'x@example.com'], [$float->fresh()->value, $int->fresh()->value, $string->fresh()->value]);
    }

    public function test_a_change_row_keeps_a_float_in_before_and_after()
    {
        $change = OptionChange::create(['subject' => 'Runs are kept, days', 'before' => 90.0, 'after' => 30, 'via' => 'code']);
        $other = OptionChange::create(['subject' => 'Price of m', 'before' => ['input' => 4.0, 'output' => 20], 'after' => null, 'via' => 'code']);

        $this->assertSame(90.0, $this->raw('plexus_option_changes', $change->id, 'before'));
        $this->assertSame(30, $this->raw('plexus_option_changes', $change->id, 'after'));
        $before = $this->raw('plexus_option_changes', $other->id, 'before');
        $this->assertSame([4.0, 20], [$before->input, $before->output]);
        $this->assertSame(90.0, $change->fresh()->before);
        $this->assertNull($this->raw('plexus_option_changes', $other->id, 'after'));
    }

    public function test_a_stored_retention_of_a_whole_float_prunes_at_that_many_days()
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $old = Run::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'api', 'caller' => 'a', 'status' => 'done', 'input' => [], 'started_at' => now()->subDays(40)]);
        $this->assertSame(90, config('plexus.retention_days'));

        $row = Option::create(['key' => 'retention_days', 'value' => 30.0, 'via' => 'code']);
        $this->assertSame(30.0, $this->raw('plexus_options', $row->id, 'value'));
        $this->forgetRead();
        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertNull(Run::find($old->getKey()));
    }

    public function test_a_stored_max_prompt_bytes_of_a_whole_float_caps_a_call()
    {
        $fake = new FakeCaller(new AgentResult('ok', null, [], 'stop', new Usage('anthropic', 'm1', 10, 5)));
        $this->app->instance(Caller::class, $fake);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'Answer.']],
                ['id' => 'done', 'type' => 'output', 'config' => ['text' => '{{ nodes.ask.text }}']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask'], ['from' => 'ask', 'port' => 'out', 'to' => 'done']],
        ], $this->app->make(Registry::class));
        $version = Version::draft(Flow::create(['slug' => 'f', 'name' => 'F']), $graph);
        $row = Option::create(['key' => 'max_prompt_bytes', 'value' => 5.0, 'via' => 'code']);
        $this->assertSame(5.0, $this->raw('plexus_options', $row->id, 'value'));
        $this->forgetRead();

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'How long does it take?']);

        $this->assertSame(['failed', 'size'], [$run->status, $run->failure]);
        $this->assertSame([], $fake->specs);
        $this->assertStringContainsString('more than plexus.max_prompt_bytes (5) allows.', $run->error);
    }

    public function test_a_monthly_limit_sent_as_5_0_is_stored_5_0_with_its_change_row_and_sent_again_writes_nothing()
    {
        $this->send('PUT', '/plexus/api/settings', '{"stamp":"'.$this->stamp().'","values":{"evaluations.monthly_limit_usd":5.0}}')->assertOk();

        $row = Option::query()->where('key', 'evaluations.monthly_limit_usd')->sole();
        $this->assertSame(5.0, $this->raw('plexus_options', $row->id, 'value'));
        $this->assertSame(5.0, $row->value);
        $change = OptionChange::query()->sole();
        $this->assertNull($this->raw('plexus_option_changes', $change->id, 'before'));
        $this->assertSame(5.0, $this->raw('plexus_option_changes', $change->id, 'after'));

        $updatedAt = $row->updated_at;
        $this->travel(5)->minutes();
        $this->send('PUT', '/plexus/api/settings', '{"stamp":"'.$this->stamp().'","values":{"evaluations.monthly_limit_usd":5.0}}')->assertOk();

        $this->assertSame(1, OptionChange::query()->count());
        $this->assertEquals($updatedAt, $row->fresh()->updated_at);
    }

    public function test_a_whole_float_for_retention_days_is_refused_as_today_and_nothing_is_stored()
    {
        $this->send('PUT', '/plexus/api/settings', '{"stamp":"'.$this->stamp().'","values":{"retention_days":15.0}}')->assertStatus(422)
            ->assertJsonPath('problems', ['retention_days' => ['Runs are kept, days must be a whole number above zero.']]);

        $this->assertSame([0, 0], [Option::query()->count(), OptionChange::query()->count()]);
    }

    /** The prices of the file's model, floats, with the one given changed. */
    private function repriced(string $body): TestResponse
    {
        return $this->send('PATCH', '/plexus/api/settings/models/'.self::FILE_MODEL, '{"stamp":"'.$this->stamp().'",'.$body.'}');
    }

    public function test_repricing_a_model_the_files_bring_stores_the_untouched_prices_as_the_files_floats_and_the_changed_one_as_sent()
    {
        // Not the endpoint tests' own small catalog: the package's file catalog, whose prices are 4.0, 20.0, 0.2 and 5.0.
        $this->assertSame(['input' => 4.0, 'output' => 20.0, 'cache_read' => 0.2, 'cache_write' => 5.0], $this->app->make(ModelCatalog::class)->priceOf(self::FILE_MODEL));

        $this->repriced('"prices":{"input":4.5}')->assertOk();

        $row = CatalogModel::query()->where('model', self::FILE_MODEL)->sole();
        $stored = $this->raw('plexus_catalog_models', $row->id, 'prices');
        $this->assertSame([4.5, 20.0, 0.2, 5.0], [$stored->input, $stored->output, $stored->cache_read, $stored->cache_write]);
        $change = OptionChange::query()->sole();
        $this->assertSame('Price of '.self::FILE_MODEL, $change->subject);
        $before = $this->raw('plexus_option_changes', $change->id, 'before');
        $this->assertSame([4.0, 20.0, 0.2, 5.0], [$before->input, $before->output, $before->cache_read, $before->cache_write]);
        $after = $this->raw('plexus_option_changes', $change->id, 'after');
        $this->assertSame([4.5, 20.0, 0.2, 5.0], [$after->input, $after->output, $after->cache_read, $after->cache_write]);
    }

    public function test_a_price_sent_equal_by_value_to_the_stored_one_writes_nothing_and_records_nothing()
    {
        $this->repriced('"prices":{"input":4.5}')->assertOk();
        $rows = [CatalogModel::query()->get()->toArray(), OptionChange::query()->count()];

        // The page's integer 20 over the stored 20.0, and 4.5 again.
        $this->repriced('"prices":{"input":4.5,"output":20}')->assertOk();

        $this->assertSame($rows, [CatalogModel::query()->get()->toArray(), OptionChange::query()->count()]);
        $stored = $this->raw('plexus_catalog_models', CatalogModel::query()->sole()->id, 'prices');
        $this->assertSame(20.0, $stored->output);
    }

    public function test_the_cost_of_a_call_is_the_same_for_prices_stored_as_ints_and_as_whole_floats()
    {
        $usage = new Usage('openai', 'gpt-z', 1200, 800, 300, 100);
        $costs = [];
        foreach ([['input' => 4, 'output' => 20, 'cache_read' => 1, 'cache_write' => 5], ['input' => 4.0, 'output' => 20.0, 'cache_read' => 1.0, 'cache_write' => 5.0]] as $prices) {
            CatalogModel::query()->delete();
            $row = CatalogModel::create(['model' => 'gpt-z', 'provider' => 'openai', 'prices' => $prices, 'added' => true, 'via' => 'code']);
            $this->forgetRead();
            $costs[] = Prices::cost($usage);
            $this->assertSame(is_float($prices['input']), is_float($this->raw('plexus_catalog_models', $row->id, 'prices')->input));
        }

        $this->assertSame($costs[0], $costs[1]);
        $this->assertSame((1200 * 4 + 800 * 20 + 300 * 1 + 100 * 5) / 1_000_000, $costs[1]);
    }

    public function test_the_stamp_is_the_same_string_for_a_price_stored_20_and_20_0()
    {
        Carbon::setTestNow('2026-12-08 10:00:00');
        $row = CatalogModel::create(['model' => 'gpt-z', 'provider' => 'openai', 'prices' => ['input' => 20.0, 'output' => 2], 'added' => true, 'via' => 'code']);
        $float = (new Options)->stamp();

        DB::table('plexus_catalog_models')->where('id', $row->id)->update(['prices' => '{"input":20,"output":2}']);

        $this->assertSame($float, (new Options)->stamp());
    }

    /**
     * Measured on MySQL 8.4 (make test-mysql): a save of 15 over a stored 15.0, and of 15.0 over a stored 15, does write
     * the new type when the row was written by code: the page's save changes its `via` and `actor` with the value, and
     * MySQL writes a row when a value in it changes (a change of a number's type alone is none, see KeepsJson's
     * docblock). The second identical save finds what the first stored, so it is no change: one change row each way, not
     * two. The page's own save over the page's, in the same second, changes nothing else: the type stays and each save
     * records a change, until one in a later second writes `updated_at`. The clock stands still here.
     */
    public function test_on_real_mysql_an_option_saved_as_15_over_15_0_and_the_reverse()
    {
        if (! $this->databaseComparesNumbersByValue()) {
            $this->markTestSkipped('Only real MySQL keeps the stored type after a flip.');
        }
        $this->freezeTime();
        $key = 'evaluations.monthly_limit_usd';
        $row = Option::create(['key' => $key, 'value' => 15.0, 'via' => 'code']);
        $save = fn (string $number) => $this->send('PUT', '/plexus/api/settings', '{"stamp":"'.$this->stamp().'","values":{"'.$key.'":'.$number.'}}')->assertOk();

        $save('15');
        $save('15');
        $this->assertSame(15, $this->raw('plexus_options', $row->id, 'value'));
        $this->assertSame(1, OptionChange::query()->count());

        Option::query()->delete();
        OptionChange::query()->delete();
        $row = Option::create(['key' => $key, 'value' => 15, 'via' => 'code']);

        $save('15.0');
        $save('15.0');
        $this->assertSame(15.0, $this->raw('plexus_options', $row->id, 'value'));
        $this->assertSame(1, OptionChange::query()->count());

        // The page again, in the same second: nothing else in the row changes, so the type stays and each save is a change.
        $save('15');
        $save('15');
        $this->assertSame(15.0, $this->raw('plexus_options', $row->id, 'value'));
        $this->assertSame(3, OptionChange::query()->count());

        // In a later second `updated_at` changes with it: stored, and the same save again is no change.
        $this->travel(2)->seconds();
        $save('15');
        $save('15');
        $this->assertSame(15, $this->raw('plexus_options', $row->id, 'value'));
        $this->assertSame(4, OptionChange::query()->count());
    }
}
