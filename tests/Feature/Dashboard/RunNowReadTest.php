<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\OrderPaid;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;

/** What the flow's page reads of "Run now" for one who may press it: what a press would meet, and the day's spend. */
class RunNowReadTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('plexus.queue.connection', 'database');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo('2026-12-07 10:00:00');
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('runPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
    }

    private function read(): array
    {
        return $this->getJson('/plexus/api/flows/decide')->assertOk()->json('run_now');
    }

    /** A run of the flow, started at this instant, with one step that cost this much. */
    private function spent(string $cost, string $at = 'now', string $by = 'manual', string $status = 'done', string $caller = 'someone'): Run
    {
        $started = $at === 'now' ? now('UTC') : now('UTC')->modify($at);
        $run = $this->queued(['status' => $status, 'triggered_by' => $by, 'caller' => $caller, 'started_at' => $started]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => $cost, 'started_at' => $started]);

        return $run;
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table, in primary key order */
    private function rows(): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_'))->sort()->values();

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    // Fails without: a draft's cost counted in the day's spend, which the budget's fence reads.
    public function test_a_drafts_cost_counts_in_the_days_spend(): void
    {
        $this->scheduled([]);
        $this->spent('0.50', by: 'draft', caller: 'editor:ada@example.com');

        $this->assertSame('0.50', $this->read()['spent']['amount']);
    }

    // Fails without: the read of a version's run answering for that version, not for the active one.
    public function test_the_read_of_a_version_says_what_that_version_takes_and_whether_it_calls_a_model(): void
    {
        $active = $this->scheduled([], [], 'trigger.manual');
        $draft = Version::draft($active, Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => [['name' => 'order', 'type' => 'integer', 'required' => true]]]],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'Done.']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]], $this->app->make(Registry::class)));

        $read = $this->getJson("/plexus/api/versions/{$draft->getKey()}/run")->assertOk()->json();
        $flows = $this->read();

        $this->assertSame([$draft->number, false, ['order']], [$read['version'], $read['calls_model'], array_column($read['takes']['fields'], 'name')]);
        $this->assertSame([$this->version->number, true], [$flows['version'], $flows['calls_model']]);
        $this->getJson('/plexus/api/versions/999999/run')->assertNotFound();
    }

    public function test_the_page_reads_what_a_press_would_meet_and_the_days_spend(): void
    {
        $this->scheduled([]);
        $this->flow->update(['settings' => ['budget' => ['day' => 5, 'month' => 50, 'usd_rate' => 0.92, 'currency' => 'EUR']]]);
        $this->spent('0.30');
        $this->spent('0.15');
        $this->spent('9.00', '-1 day');
        $this->spent('4.00', 'now', 'evaluation');

        $this->assertSame(
            [
                'version' => 1, 'calls_model' => true, 'refusal' => null, 'reason' => null, 'spent' => ['amount' => '0.41', 'currency' => 'EUR', 'day' => '5.00', 'partial' => false],
                'takes' => ['version' => 1, 'trigger' => 'trigger.schedule', 'source' => null, 'on' => [], 'named' => [], 'fields' => null],
            ],
            $this->read(),
        );
    }

    // Fails without: `takes` in RunNow::read(), InputFields::taken() of the active version
    public function test_the_page_reads_the_fields_the_active_version_takes(): void
    {
        $this->scheduled([], [], 'trigger.manual');
        $fields = [['name' => 'order', 'type' => 'integer', 'required' => true], ['name' => 'tone', 'type' => 'string', 'one_of' => ['warm', 'plain']]];
        $version = $this->withInput($this->flow, $fields);

        $this->assertSame(
            ['version' => $version->number, 'trigger' => 'trigger.manual', 'source' => null, 'on' => [], 'named' => [], 'fields' => $fields],
            $this->read()['takes'],
        );
    }

    // Fails without: the record's name, its events and its typed fields in InputFields::taken()
    public function test_a_record_flow_takes_the_records_fields_as_the_application_typed_them(): void
    {
        $this->listening(['created', 'updated'], ['id' => 'integer', 'status', 'tags' => 'string[]']);

        $this->assertSame([
            'version' => 1, 'trigger' => 'trigger.record', 'source' => 'orders', 'on' => ['created', 'updated'],
            'named' => [['name' => 'id', 'type' => 'integer', 'list' => false], ['name' => 'status', 'type' => 'any', 'list' => false], ['name' => 'tags', 'type' => 'string', 'list' => true]],
            'fields' => null,
        ], $this->getJson('/plexus/api/flows/follow-up')->assertOk()->json('run_now.takes'));

        $this->listeningToEvent();
        $this->app->make(Plexus::class)->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['order' => $event->order->getKey()], holds: ['order' => 'integer', 'total']);

        $this->assertSame([
            'version' => 1, 'trigger' => 'trigger.event', 'source' => 'order-paid', 'on' => [],
            'named' => [['name' => 'order', 'type' => 'integer', 'list' => false], ['name' => 'total', 'type' => 'any', 'list' => false]],
            'fields' => null,
        ], $this->getJson('/plexus/api/flows/paid')->assertOk()->json('run_now.takes'));
    }

    // Fails without: a mail's arm in InputFields::taken() that needs no registered mailbox, and the source read under the row's `key`.
    public function test_a_mail_flow_takes_the_four_fields_as_texts(): void
    {
        $this->listeningToMail();
        $takes = fn () => $this->getJson('/plexus/api/flows/mailed')->assertOk()->json('run_now.takes');
        $named = array_map(fn (string $name) => ['name' => $name, 'type' => 'string', 'list' => false], ['from', 'to', 'subject', 'text']);
        $expected = ['version' => 1, 'trigger' => 'trigger.mail', 'source' => 'support', 'on' => [], 'named' => $named, 'fields' => null];

        $this->assertSame($expected, $takes());

        $this->app->forgetInstance(Registry::class);
        $this->assertSame($expected, $takes());

        $graph = $this->version->fresh()->graph;
        foreach ($graph['nodes'] as $at => $node) {
            unset($graph['nodes'][$at]['config']['mailbox']);
        }
        DB::table('plexus_versions')->where('id', $this->version->getKey())->update(['graph' => json_encode($graph)]);
        $this->assertSame([...$expected, 'source' => null, 'named' => []], $takes());
    }

    // Fails without: a flow trigger's flow, its endings in their order and its ticked paths as the newest version returns them
    public function test_a_flow_that_starts_at_a_flows_end_takes_what_that_flow_returns(): void
    {
        $first = $this->flowAt(['type' => 'trigger.manual'], null, 'first');
        $graph = $this->version->graph;
        $graph['nodes'] = [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'keep', 'type' => 'output', 'config' => ['data' => ['summary' => 'x']]]];
        Version::draft($first, Graph::fromArray($graph, $this->app->make(Registry::class)));
        $this->listeningToFlow('first', ['failed', 'done'], ['summary', 'fixed', 'gone']);
        $this->listeningToFlow('nobody', ['done'], ['summary'], slug: 'orphan');

        Model::shouldBeStrict();
        try {
            $read = $this->getJson('/plexus/api/flows/after')->assertOk();
            $orphan = $this->getJson('/plexus/api/flows/orphan')->assertOk()->json('run_now.takes');
        } finally {
            Model::shouldBeStrict(false);
        }

        $takes = [
            'version' => 1, 'trigger' => 'trigger.flow', 'source' => 'first', 'on' => ['done', 'failed'],
            'named' => [['name' => 'summary', 'type' => 'string', 'list' => false], ['name' => 'fixed', 'type' => 'boolean', 'list' => false], ['name' => 'gone', 'type' => 'any', 'list' => false]],
            'fields' => null,
        ];
        $this->assertSame([$takes, $takes], [$read->json('run_now.takes'), $read->json('trigger.takes')]);
        $this->assertSame(['nobody', [['name' => 'summary', 'type' => 'any', 'list' => false]]], [$orphan['source'], $orphan['named']]);
    }

    // Fails without: the named flow read once and never whole, and its version once, for the two that take them and the listener
    public function test_the_page_of_a_flow_trigger_reads_what_its_flow_returns_in_one_statement_more(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'first');
        $this->listeningToFlow('first', ['done'], []);
        $this->listeningToFlow('first', ['done'], ['text', 'order.id'], slug: 'ticked');
        // How many statements the read makes, and of each that names the other flow whether it reads the whole row.
        $read = function (string $slug): array {
            $this->app->forgetScopedInstances();
            $made = 0;
            $named = [];
            DB::listen(function (QueryExecuted $query) use (&$made, &$named) {
                $made++;
                if (in_array('first', $query->bindings, true)) {
                    $named[] = str_contains($query->sql, '*');
                }
            });
            $this->getJson("/plexus/api/flows/{$slug}")->assertOk();

            return [$made, $named];
        };
        $read('after');

        $this->assertSame([$read('after')[0] + 1, [false]], $read('ticked'));
    }

    // Fails without: the null `takes` of a flow with no active version
    public function test_a_flow_with_no_active_version_takes_nothing(): void
    {
        $this->scheduled([], [], 'trigger.manual');
        $this->flow->update(['active_version_id' => null]);

        $read = $this->read();
        $this->assertArrayHasKey('takes', $read);
        $this->assertNull($read['takes']);
    }

    // Fails without: `$partial = Spend::partial($flow, $day);` in RunNow::spent
    public function test_the_days_spend_says_whether_it_holds_a_call_with_no_price(): void
    {
        $this->scheduled([]);
        $this->flow->update(['settings' => ['budget' => ['day' => 5, 'month' => 50, 'usd_rate' => 1, 'currency' => 'USD']]]);
        $this->spent('0.30');
        $this->spent('0.20', 'now', 'manual', 'failed')->steps()->first()->update(['model' => 'priced-model']);

        $this->assertSame(['amount' => '0.50', 'currency' => 'USD', 'day' => '5.00', 'partial' => false], $this->read()['spent']);

        $this->spent('0.00', 'now', 'manual', 'failed')->steps()->first()->update(['model' => 'unpriced-model', 'cost_usd' => null]);

        $this->assertSame(['amount' => '0.50', 'currency' => 'USD', 'day' => '5.00', 'partial' => true], $this->read()['spent']);
    }

    // Fails without: the steps' started_at in Spend, which Run now's spent reads, as the day a step's cost counts to
    public function test_the_days_spend_counts_each_step_to_the_day_it_started(): void
    {
        $this->freezeSecond();
        $this->scheduled([]);
        $this->flow->update(['settings' => ['budget' => ['day' => 5, 'month' => 50, 'usd_rate' => 1, 'currency' => 'USD']]]);
        $run = $this->spent('0.40', '2026-12-06 23:59:00');
        $run->steps()->create(['sequence' => 2, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => '0.60', 'started_at' => now('UTC')->setTime(0, 0, 30)]);

        $this->assertSame(['amount' => '0.60', 'currency' => 'USD', 'day' => '5.00', 'partial' => false], $this->read()['spent']);
    }

    // Fails without: the guard of RunNow::spent, a rate and a day that are numbers above 0, and a currency
    public function test_the_days_spend_is_in_dollars_under_an_odd_stored_budget(): void
    {
        $this->scheduled([]);
        $this->spent('1.00');
        $budget = ['day' => 5, 'month' => 50, 'usd_rate' => 0.9, 'currency' => 'EUR'];
        $under = function (array $budget) {
            // Past the model, which refuses such settings on save.
            DB::table('plexus_flows')->where('id', $this->flow->getKey())->update(['settings' => json_encode(['budget' => $budget])]);

            return $this->read()['spent'];
        };

        $dollars = ['amount' => '1.00', 'currency' => 'USD', 'day' => null, 'partial' => false];
        $this->assertSame($dollars, $under(['usd_rate' => '0.9'] + $budget));
        $this->assertSame($dollars, $under(['usd_rate' => 0] + $budget));
        $this->assertSame($dollars, $under(['usd_rate' => -1] + $budget));
        $this->assertSame($dollars, $under(['day' => '5'] + $budget));
        $this->assertSame($dollars, $under(['day' => 0] + $budget));
        $this->assertSame($dollars, $under(['day' => 5, 'month' => 50, 'usd_rate' => 0.9]));
        $this->assertSame($dollars, $under(['usd_rate' => 0.9, 'month' => 50, 'currency' => 'EUR']));
        $this->assertSame(['amount' => '0.90', 'currency' => 'EUR', 'day' => '5.00', 'partial' => false], $under(['day' => 5, 'usd_rate' => 0.9, 'currency' => 'EUR']));
    }

    public function test_with_no_budget_the_spend_is_in_dollars_and_a_graph_with_no_model_calls_none(): void
    {
        $this->scheduled([], [], 'trigger.chat');
        $this->spent('0.30');
        $this->spent('0.15');

        $read = $this->read();
        $this->assertSame(['amount' => '0.45', 'currency' => 'USD', 'day' => null, 'partial' => false], $read['spent']);
        $this->assertTrue($read['calls_model']);

        // A graph of a chat trigger and an output calls no model.
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['version']['graph'] = [
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.chat'], ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'Hi']]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'done']],
        ];
        $file['version']['knowledge'] = [];
        $plain = $this->app->make(Plexus::class)->import($file);
        $this->flow->update(['active_version_id' => $plain->getKey()]);

        $read = $this->read();
        $this->assertSame([$plain->number, false], [$read['version'], $read['calls_model']]);
    }

    public function test_each_refusal_is_read_as_the_route_would_answer_it(): void
    {
        $this->scheduled([]);
        $budget = ['day' => 1, 'month' => 10, 'usd_rate' => 1, 'currency' => 'USD'];
        $host = null;
        $this->app->make(Plexus::class)->unableToQueue(function () use (&$host) {
            return $host;
        });
        $states = [
            'host' => [function () use (&$host) {
                $host = 'A deploy is under way.';
            }, function () use (&$host) {
                $host = null;
            }],
            'inactive' => [fn () => $this->flow->update(['active_version_id' => null]), fn () => $this->flow->update(['active_version_id' => $this->version->getKey()])],
            'queue' => [fn () => config(['plexus.queue.connection' => null, 'queue.default' => 'sync']), fn () => config(['plexus.queue.connection' => 'database'])],
            'budget' => [
                fn () => [$this->flow->update(['settings' => ['budget' => $budget]]), $this->spent('5')],
                fn () => [$this->flow->update(['settings' => []]), DB::table('plexus_steps')->delete(), Run::query()->delete()],
            ],
            'unpriced' => [
                fn () => [$this->flow->update(['settings' => ['budget' => $budget]]), config(['plexus.prices' => []])],
                fn () => [$this->flow->update(['settings' => []]), config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]])],
            ],
            'resting' => [
                fn () => [$this->flow->update(['settings' => ['breaker' => ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10]]]), Cache::put('plexus:breaker:'.$this->flow->getKey(), ['failures' => [], 'until' => now()->addMinutes(10)->getTimestamp()])],
                fn () => [$this->flow->update(['settings' => []]), Cache::forget('plexus:breaker:'.$this->flow->getKey())],
            ],
            'rate' => [
                fn () => [$this->flow->update(['settings' => ['limits' => [['name' => 'each', 'max' => 1, 'per_hours' => 1, 'by' => 'caller']]]]), $this->spent('0', 'now', 'manual', 'done', 'dashboard:ada@example.com')],
                fn () => [$this->flow->update(['settings' => []]), DB::table('plexus_steps')->delete(), Run::query()->delete()],
            ],
        ];

        $this->assertNull($this->read()['refusal'], 'Nothing stands in the way to begin with.');
        foreach ($states as $reason => [$begin, $end]) {
            $begin();
            $read = $this->read();
            $sent = $this->postJson('/plexus/api/flows/decide/runs', ['input' => ['text' => 'Hello']]);

            $this->assertSame($reason, $read['reason'], $reason);
            $this->assertNotNull($read['refusal'], $reason);
            $this->assertSame([$sent->json('message'), $sent->json('reason')], [$read['refusal'], $read['reason']], $reason.': the route says what the page read.');
            $end();
            $this->assertNull($this->read()['refusal'], $reason.' is lifted.');
        }
    }

    public function test_a_closure_that_throws_is_reported_and_read_as_the_hosts_reason(): void
    {
        Exceptions::fake();
        $this->scheduled([]);
        $this->app->make(Plexus::class)->unableToQueue(fn () => throw new \RuntimeException('The deploy lock is unreadable.'));

        $read = $this->read();

        $this->assertSame(['This host could not say whether a run can be queued now.', 'host', 1], [$read['refusal'], $read['reason'], $read['version']]);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The deploy lock is unreadable.');
    }

    public function test_a_fault_that_is_not_the_hosts_is_reported_and_read_as_a_fault_of_its_own(): void
    {
        Exceptions::fake();
        $this->scheduled([]);
        $this->app->bind(Fences::class, fn () => throw new \RuntimeException('The database is down.'));

        $read = $this->read();

        $this->assertSame(['Whether a run can be queued now could not be read here.', 'fault', 1], [$read['refusal'], $read['reason'], $read['version']]);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The database is down.');
    }

    public function test_one_who_may_not_run_is_read_nothing_and_the_host_is_not_asked(): void
    {
        $this->scheduled([]);
        $asked = 0;
        $this->app->make(Plexus::class)->unableToQueue(function () use (&$asked) {
            $asked++;

            return null;
        });
        Gate::define('runPlexus', fn (?Authenticatable $user) => false);
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $answer = $this->getJson('/plexus/api/flows/decide')->assertOk();

        $this->assertNull($answer->json('run_now'));
        $this->assertArrayHasKey('run_now', $answer->json());
        $this->assertSame(0, $asked);
        $this->assertSame([], array_values(array_filter($statements, fn (string $sql) => str_contains($sql, 'plexus_steps'))));
    }

    public function test_the_read_writes_nothing_and_its_statements_do_not_grow_with_the_runs(): void
    {
        $this->scheduled([]);
        $this->flow->update(['settings' => [
            'budget' => ['day' => 50, 'month' => 500, 'usd_rate' => 1, 'currency' => 'USD'],
            'limits' => [['name' => 'each', 'max' => 100, 'per_hours' => 1, 'by' => 'caller']],
        ]]);
        $statements = function (): array {
            $seen = [];
            $listening = true;
            DB::listen(function (QueryExecuted $query) use (&$seen, &$listening) {
                if ($listening) {
                    $seen[] = $query->sql;
                }
            });
            $this->getJson('/plexus/api/flows/decide')->assertOk();
            $listening = false;

            return $seen;
        };

        $this->spent('0.10');
        $statements();
        $before = $this->rows();
        $few = $statements();
        $this->assertSame($before, $this->rows());
        foreach (range(1, 29) as $_) {
            $this->spent('0.10');
        }
        $many = $statements();

        $this->assertSame(count($few), count($many), 'The statements do not grow with the runs.');
        $this->assertSame([], array_values(array_filter($many, fn (string $sql) => ! preg_match('/^\s*select\b/i', $sql))));
        $this->assertSame('3.00', $this->read()['spent']['amount']);
    }
}
