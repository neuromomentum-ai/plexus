<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\Resources\FlowResource;
use NeuroMomentum\Plexus\Dashboard\Resources\VersionResource;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\Support\WatchesTheLibrary;
use NeuroMomentum\Plexus\Tests\TestCase;

class FlowsEndpointTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;
    use WatchesTheLibrary;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        // Asked of the schema once and remembered: not a query of any answer a test here counts.
        Wait::migrated();
    }

    private function decide(): Version
    {
        return $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
    }

    private function cases(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
    }

    private function addRun(Flow $flow, Version $version, string $trigger, string $status): void
    {
        Run::create([
            'flow_id' => $flow->getKey(),
            'version_id' => $version->getKey(),
            'triggered_by' => $trigger,
            'status' => $status,
            'input' => [],
            'started_at' => '2026-11-28 08:00:00',
        ]);
    }

    private function ranAt(Version $version, string $trigger, string $status, string|\DateTimeInterface $at): void
    {
        Run::create([
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'triggered_by' => $trigger,
            'status' => $status,
            'input' => [],
            'started_at' => $at,
        ]);
    }

    public function test_each_flow_counts_its_runs_a_schedule_or_a_webhook_asked_for_that_did_not_end_well_in_seven_days(): void
    {
        // Fails without: `'unattended_unwell' => …` in FlowsController::index().
        $this->travelTo('2026-12-08 12:00:00');
        $decide = $this->decide();
        $other = $this->newerVersionOf('other');
        Flow::create(['slug' => 'quiet', 'name' => 'Quiet']);
        foreach ([['schedule', 'failed'], ['webhook', 'refused'], ['webhook', 'done'], ['schedule', 'running'], ['manual', 'failed'], ['chat', 'failed'], ['evaluation', 'failed']] as [$trigger, $status]) {
            $this->ranAt($decide, $trigger, $status, '2026-12-05 08:00:00');
        }
        $this->ranAt($decide, 'schedule', 'queued', '2026-12-08 11:30:00');  // past its 15 minutes: counted
        $this->ranAt($decide, 'schedule', 'queued', '2026-12-08 11:50:00');  // in time: not
        $this->ranAt($decide, 'schedule', 'failed', '2026-12-01 23:59:59');  // before the window: not
        $this->ranAt($other, 'webhook', 'failed', '2026-12-02 00:00:00');

        $answer = $this->getJson('/plexus/api/flows')->assertOk();

        $this->assertSame('2026-12-02', $answer->json('unattended_since'));
        $this->assertSame(['decide' => 3, 'other' => 1, 'quiet' => 0], collect($answer->json('flows'))->pluck('unattended_unwell', 'slug')->sortKeys()->all());
        $this->assertNull($this->getJson('/plexus/api/flows/decide')->assertOk()->json('flow.unattended_unwell'));
    }

    // Fails without: StartedBy::UNATTENDED holding `record` and `event`, which Run::scopeUnattended() reads.
    public function test_a_records_and_an_events_run_that_did_not_end_well_is_counted_among_the_unattended(): void
    {
        $this->travelTo('2026-12-08 12:00:00');
        $decide = $this->decide();
        foreach ([['record', 'failed'], ['event', 'refused'], ['record', 'done'], ['event', 'running']] as [$trigger, $status]) {
            $this->ranAt($decide, $trigger, $status, '2026-12-05 08:00:00');
        }

        $answer = $this->getJson('/plexus/api/flows')->assertOk();

        $this->assertSame(2, $answer->json('flows.0.unattended_unwell'));
    }

    public function test_the_window_begins_at_the_first_utc_second_six_days_before_the_utc_today_whatever_the_applications_timezone(): void
    {
        // Fails without: the UTC date of FlowResource::unattendedSince() (the application's date, 8 Dec in Vilnius, would begin the window a day later).
        $zone = 'Europe/Vilnius';
        $before = date_default_timezone_get();
        config(['app.timezone' => $zone]);
        date_default_timezone_set($zone);

        try {
            $version = $this->decide();
            $this->travelTo(CarbonImmutable::parse('2026-12-07 23:30:00', 'UTC'));
            foreach (['2026-11-30 23:59:59', '2026-12-01 00:00:00'] as $utc) {
                $this->ranAt($version, 'schedule', 'failed', CarbonImmutable::parse($utc, 'UTC')->setTimezone($zone));
            }

            $answer = $this->getJson('/plexus/api/flows')->assertOk();

            $this->assertSame('2026-12-01', $answer->json('unattended_since'));
            $this->assertSame(1, $answer->json('flows.0.unattended_unwell'));
        } finally {
            date_default_timezone_set($before);
        }
    }

    public function test_the_unattended_count_is_one_query_for_the_whole_list_and_none_for_no_flow(): void
    {
        // Fails without: the one grouped count of FlowResource::unattended() (a count a flow gives [0, 1, 3]), and its answer of [] with no query for no flow.
        $connection = (new Run)->getConnection();
        $counts = [];

        foreach ([0, 1, 3] as $total) {
            while (Flow::count() < $total) {
                Flow::create(['slug' => 'f'.Flow::count(), 'name' => 'F'.Flow::count()]);
            }
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->getJson('/plexus/api/flows')->assertOk();
            // Only the unattended count names triggered_by with a bound on started_at; FlowResource::runs() names triggered_by with no such bound.
            $counts[] = count(array_filter($connection->getQueryLog(), fn (array $query) => str_contains($query['query'], 'triggered_by') && str_contains($query['query'], 'started_at')));
        }

        $this->assertSame([0, 1, 1], $counts);
    }

    public function test_flows_are_listed_by_name_with_what_stands(): void
    {
        $version = $this->decide();
        $flow = Flow::where('slug', 'decide')->first();
        $flow->update(['name' => 'Decide', 'settings' => ['time_limit' => 35, 'budget' => ['day' => 5, 'month' => 100, 'usd_rate' => 2, 'currency' => 'EUR']], 'active_version_id' => $version->getKey()]);
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $this->addRun($flow, $version, 'evaluation', 'passed');
        Flow::create(['slug' => 'zed', 'name' => 'Beta']);
        Flow::create(['slug' => 'alpha', 'name' => 'Alpha']);

        $response = $this->getJson('/plexus/api/flows')->assertOk();

        $this->assertSame(['flows', 'can', 'unattended_since'], array_keys($response->json()));
        $this->assertSame(['Alpha', 'Beta', 'Decide'], array_column($response->json('flows'), 'name'));
        $decide = $response->json('flows.2');
        $this->assertSame([
            'slug', 'name', 'active_version', 'latest_version', 'versions', 'runs', 'time_limit', 'budget', 'cases', 'last_evaluated', 'unattended_unwell',
        ], array_keys($decide));
        $this->assertNull($decide['last_evaluated']);
        // No evaluation of it counts: nothing came of one.
        $this->assertSame(['id' => $version->getKey(), 'number' => 1, 'hash' => $version->hash, 'evaluation' => null, 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]], $decide['active_version']);
        $this->assertSame(
            (new VersionResource($this->app->make(Registry::class)))->summary($version->fresh()),
            $decide['latest_version'],
        );
        $this->assertSame(1, $decide['versions']);
        $this->assertSame(['total' => 1, 'failed' => 0, 'waiting' => 0, 'by_trigger' => ['evaluation' => 1]], $decide['runs']);
        $this->assertSame(35, $decide['time_limit']);
        $this->assertSameStored(['day' => 5, 'month' => 100, 'usd_rate' => 2, 'currency' => 'EUR'], $decide['budget']);
        $this->assertSame(['count' => count($this->cases()['cases']), 'runs' => 3, 'readable' => true], $decide['cases']);
    }

    public function test_a_flow_that_holds_schedules_is_answered_as_one_that_holds_none(): void
    {
        $version = $this->decide();
        $budget = ['day' => 5, 'month' => 100, 'usd_rate' => 2, 'currency' => 'EUR'];
        $entry = ['name' => 'monday-morning', 'cron' => '0 8 * * 1', 'timezone' => 'Europe/Vilnius', 'input' => [], 'on' => true];
        Flow::where('slug', 'decide')->first()->update(['settings' => ['time_limit' => 35, 'budget' => $budget], 'active_version_id' => $version->getKey()]);
        Flow::create(['slug' => 'scheduled', 'name' => 'Scheduled', 'settings' => ['time_limit' => 35, 'budget' => $budget, 'schedules' => [$entry, [...$entry, 'name' => 'other', 'on' => false]]]]);

        $listed = collect($this->getJson('/plexus/api/flows')->assertOk()->json('flows'))->keyBy('slug');
        $this->assertSame(array_keys($listed['decide']), array_keys($listed['scheduled']));
        $this->assertSame(35, $listed['scheduled']['time_limit']);
        $this->assertSameStored($budget, $listed['scheduled']['budget']);

        $shown = $this->getJson('/plexus/api/flows/scheduled')->assertOk()->json('flow');
        $this->assertSame(array_keys($this->getJson('/plexus/api/flows/decide')->assertOk()->json('flow')), array_keys($shown));
        $this->assertSame(35, $shown['time_limit']);
        $this->assertSameStored($budget, $shown['budget']);
        $this->assertStringNotContainsString('schedules', $this->getJson('/plexus/api/flows')->getContent());
        // The show's `trigger` holds the schedules; the flow in it holds none.
        $this->assertStringNotContainsString('schedules', json_encode($this->getJson('/plexus/api/flows/scheduled')->json('flow')));
    }

    public function test_a_flow_with_nothing_yet_is_listed_with_nulls(): void
    {
        Flow::create(['slug' => 'empty', 'name' => 'Empty']);

        $response = $this->getJson('/plexus/api/flows')->assertOk();

        $this->assertSame([
            'slug' => 'empty', 'name' => 'Empty', 'active_version' => null, 'latest_version' => null, 'versions' => 0,
            'runs' => ['total' => 0, 'failed' => 0, 'waiting' => 0, 'by_trigger' => []],
            'time_limit' => null, 'budget' => null, 'cases' => null, 'last_evaluated' => null, 'unattended_unwell' => 0,
        ], $response->json('flows.0'));
        $this->assertStringContainsString('"by_trigger":{}', $response->getContent());
    }

    public function test_runs_are_counted_by_how_they_were_triggered_and_failed_ones_apart(): void
    {
        $version = $this->decide();
        $flow = Flow::where('slug', 'decide')->first();
        foreach ([['evaluation', 'passed'], ['evaluation', 'failed'], ['chat', 'passed'], ['chat', 'failed'], ['chat', 'failed'], ['api', 'running']] as [$trigger, $status]) {
            $this->addRun($flow, $version, $trigger, $status);
        }

        $runs = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('flow.runs');

        $this->assertSame(['total' => 6, 'failed' => 3, 'waiting' => 0, 'by_trigger' => ['api' => 1, 'chat' => 3, 'evaluation' => 2]], $runs);
    }

    public function test_a_flow_counts_a_waiting_run_and_a_stored_refusal_as_runs_none_of_them_failed(): void
    {
        $version = $this->decide();
        $flow = Flow::where('slug', 'decide')->first();
        $flow->update(['active_version_id' => $version->getKey()]);
        $this->addRun($flow, $version, 'manual', 'queued');
        $this->addRun($flow, $version, 'schedule', 'refused');

        $expected = ['total' => 2, 'failed' => 0, 'waiting' => 0, 'by_trigger' => ['manual' => 1, 'schedule' => 1]];
        $listed = collect($this->getJson('/plexus/api/flows')->assertOk()->json('flows'))->firstWhere('slug', 'decide');
        $this->assertSame($expected, $listed['runs']);
        $this->assertSame($expected, $this->getJson('/plexus/api/flows/decide')->assertOk()->json('flow.runs'));
    }

    public function test_a_run_a_hook_asked_for_is_counted_as_a_webhook(): void
    {
        $version = $this->decide();
        $flow = Flow::where('slug', 'decide')->first();
        $this->addRun($flow, $version, 'webhook', 'queued');

        $runs = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('flow.runs');

        $this->assertSame(['total' => 1, 'failed' => 0, 'waiting' => 0, 'by_trigger' => ['webhook' => 1]], $runs);
    }

    // Fails without: FlowResource::runs()'s sum of the waiting status beside the failed one.
    public function test_a_flows_runs_count_those_that_wait(): void
    {
        $this->news();
        $this->fake($this->drafted('Draft one.'));
        $this->assertSame('waiting', $this->app->make(Plexus::class)->run('news', ['text' => 'Hi'])->status);
        $this->addRun($this->flow, $this->version, 'manual', 'done');

        $listed = collect($this->getJson('/plexus/api/flows')->assertOk()->json('flows'))->firstWhere('slug', 'news');
        $shown = $this->getJson('/plexus/api/flows/news')->assertOk()->json('flow.runs');

        foreach ([$listed['runs'], $shown] as $runs) {
            $this->assertSame([2, 0, 1], [$runs['total'], $runs['failed'], $runs['waiting']]);
        }
    }

    /** The queries that count a flow's runs: a count that names the failed status or triggered_by, and no bound on started_at (the unattended count has one). */
    private function countingQueries(Connection $connection, string $path): int
    {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $this->getJson($path)->assertOk();

        return count(array_filter($connection->getQueryLog(), fn (array $query) => str_contains($query['query'], 'count(*)')
            && (str_contains($query['query'], "'failed'") || str_contains($query['query'], 'triggered_by'))
            && ! str_contains($query['query'], 'started_at')));
    }

    public function test_the_runs_are_counted_in_one_query_for_the_whole_list_and_in_none_for_no_flow(): void
    {
        // Fails without: FlowResource::runs() read once for the list (two queries a flow give [0, 2, 6]), and its answer of [] with no query for no flow.
        $connection = (new Run)->getConnection();
        $counts = [];

        foreach ([0, 1, 3] as $total) {
            while (Flow::count() < $total) {
                Flow::create(['slug' => 'f'.Flow::count(), 'name' => 'F'.Flow::count()]);
            }
            $counts[] = $this->countingQueries($connection, '/plexus/api/flows');
        }

        $this->assertSame([0, 1, 1], $counts);
    }

    public function test_one_flows_runs_are_counted_in_one_query(): void
    {
        // Fails without: the totals and the count by trigger folded from one grouped read (they were two queries).
        $version = $this->decide();
        $this->addRun(Flow::where('slug', 'decide')->first(), $version, 'chat', 'failed');

        $this->assertSame(1, $this->countingQueries($version->getConnection(), '/plexus/api/flows/decide'));
    }

    public function test_on_sqlite_the_count_of_the_flows_runs_is_answered_from_the_index_alone(): void
    {
        // Fails without: the index of flow_id, triggered_by and status (the plan then searches another index that
        // begins with flow_id, groups in a temporary tree and reads each run's row). The three servers choose by the
        // table's size, so only SQLite's plan is asserted.
        $connection = (new Run)->getConnection();
        if ($connection->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The plan is asserted on SQLite alone.');
        }
        $version = $this->decide();
        $this->addRun(Flow::where('slug', 'decide')->first(), $version, 'chat', 'failed');

        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $this->app->make(FlowResource::class)->runs([$version->flow_id]);
        $query = $connection->getQueryLog()[0];

        $plan = implode("\n", array_column($connection->select('explain query plan '.$query['query'], $query['bindings']), 'detail'));

        $this->assertStringContainsString('USING COVERING INDEX plexus_runs_flow_trigger_status_index', $plan);
    }

    public function test_each_flow_of_the_list_counts_its_own_runs_and_its_page_says_the_same(): void
    {
        // Fails without: the rows of the one read given to the flow they are of, `failed` summed over a flow's
        // triggers, and a flow with no run answered as one that has none.
        $version = $this->decide();
        $decide = Flow::where('slug', 'decide')->first();
        $other = Flow::create(['slug' => 'other', 'name' => 'Other']);
        Flow::create(['slug' => 'quiet', 'name' => 'Quiet']);
        foreach ([['chat', 'passed'], ['chat', 'failed'], ['api', 'failed'], ['schedule', 'refused']] as [$trigger, $status]) {
            $this->addRun($decide, $version, $trigger, $status);
        }
        foreach ([['chat', 'failed'], ['webhook', 'queued']] as [$trigger, $status]) {
            $this->addRun($other, $version, $trigger, $status);
        }

        $expected = [
            'decide' => ['total' => 4, 'failed' => 2, 'waiting' => 0, 'by_trigger' => ['api' => 1, 'chat' => 2, 'schedule' => 1]],
            'other' => ['total' => 2, 'failed' => 1, 'waiting' => 0, 'by_trigger' => ['chat' => 1, 'webhook' => 1]],
            'quiet' => ['total' => 0, 'failed' => 0, 'waiting' => 0, 'by_trigger' => []],
        ];
        $response = $this->getJson('/plexus/api/flows')->assertOk();
        $listed = collect($response->json('flows'))->keyBy('slug');

        foreach ($expected as $slug => $runs) {
            $this->assertSame($runs, $listed[$slug]['runs'], $slug);
            $this->assertSame($runs, $this->getJson('/plexus/api/flows/'.$slug)->assertOk()->json('flow.runs'), $slug);
        }
        $this->assertSame(1, substr_count($response->getContent(), '"by_trigger":{}'));
        $this->assertStringContainsString('"by_trigger":{}', $this->getJson('/plexus/api/flows/quiet')->assertOk()->getContent());
    }

    public function test_one_flow_is_found_by_its_slug_exactly(): void
    {
        $this->decide();

        $response = $this->getJson('/plexus/api/flows/decide')->assertOk();
        // Beside `flow` the answer holds `trigger`, `can`, `fences`, `actor`, `run_now`, `cases_box` and `threads_box`.
        $this->assertSame(
            ['flow', 'trigger', 'can', 'fences', 'actor', 'run_now', 'cases_box', 'threads_box', 'tool'],
            array_keys($response->json()),
        );
        $this->assertSame('decide', $response->json('flow.slug'));

        $this->getJson('/plexus/api/flows/DECIDE')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->getJson('/plexus/api/flows/DECIDE/versions')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    public function test_versions_come_newest_first(): void
    {
        $first = $this->decide();
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][3]['config']['text'] = 'No.';
        $second = $this->app->make(Plexus::class)->import($file);
        $this->assertSame(2, $second->number);

        $response = $this->getJson('/plexus/api/flows/decide/versions')->assertOk();

        $this->assertSame(['flow', 'versions', 'callers', 'can'], array_keys($response->json()));
        $this->assertSame(['slug' => 'decide', 'name' => Flow::where('slug', 'decide')->value('name')], $response->json('flow'));
        $this->assertSame([2, 1], array_column($response->json('versions'), 'number'));
        $this->assertSame([$second->getKey(), $first->getKey()], array_column($response->json('versions'), 'id'));
        $this->assertSame(2, $this->getJson('/plexus/api/flows/decide')->json('flow.latest_version.number'));
    }

    public function test_a_flow_whose_cases_cannot_be_read_says_so(): void
    {
        $this->decide();
        $cases = $this->cases();
        $this->app->make(Plexus::class)->cases('decide', $cases);
        $stored = Flow::where('slug', 'decide')->first()->cases;
        $stored['cases'][0]['checks'][] = ['use' => 'host.rules'];
        // Written around the model, which refuses a set that does not read: as a set stored before its check was unregistered.
        Flow::where('slug', 'decide')->first()->forceFill(['cases' => $stored])->saveQuietly();

        $response = $this->getJson('/plexus/api/flows/decide')->assertOk();

        $this->assertSame(['count' => count($cases['cases']), 'runs' => 3, 'readable' => false], $response->json('flow.cases'));
        $this->getJson('/plexus/api/flows')->assertOk()->assertJsonPath('flows.0.cases.readable', false);
    }

    public function test_a_flow_whose_stored_cases_are_not_what_a_case_set_is_is_still_listed(): void
    {
        $this->decide();
        Flow::create(['slug' => 'odd', 'name' => 'Odd']);

        foreach (['{"cases":"x","runs":"y"}', '{"cases":5}', '"just a string"', '{"cases":[],"runs":"3"}'] as $stored) {
            Flow::where('slug', 'odd')->first()->getConnection()->table('plexus_flows')->where('slug', 'odd')->update(['cases' => $stored]);

            $flows = collect($this->getJson('/plexus/api/flows')->assertOk()->json('flows'))->keyBy('slug');

            $this->assertSame(['count' => 0, 'runs' => 0, 'readable' => false], $flows['odd']['cases'], $stored);
            $this->assertSame('decide', $flows['decide']['slug']);
            $this->assertNull($flows['decide']['cases']);
        }
    }

    public function test_a_flow_whose_latest_version_cannot_be_run_here_is_still_listed(): void
    {
        $version = $this->decide();
        $graph = $version->graph;
        $graph['nodes'][1]['type'] = 'host.gone';
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);

        $flow = $this->getJson('/plexus/api/flows')->assertOk()->json('flows.0');

        $this->assertFalse($flow['latest_version']['readable']);
    }

    public function test_the_lists_do_not_ask_the_database_once_an_evaluation(): void
    {
        $version = $this->decide();
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $flow = Flow::where('slug', 'decide')->first();
        $connection = $flow->getConnection();
        $counts = [];

        foreach ([1, 6] as $total) {
            while (Evaluation::count() < $total) {
                Evaluation::create([
                    'flow_id' => $flow->getKey(), 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
                    'cases_hash' => $flow->cases_hash, 'status' => 'failed', 'runs' => 3,
                    'started_at' => '2026-11-28 08:00:00', 'finished_at' => '2026-11-28 09:00:00',
                ]);
            }
            foreach (['/plexus/api/flows', '/plexus/api/flows/decide/versions'] as $path) {
                $connection->flushQueryLog();
                $connection->enableQueryLog();
                $this->getJson($path)->assertOk();
                $counts[$path][] = count($connection->getQueryLog());
            }
        }

        foreach ($counts as $path => [$one, $six]) {
            $this->assertSame($one, $six, $path);
        }
    }

    public function test_the_versions_say_whether_the_reader_may_export_once_a_request(): void
    {
        $this->decide();
        $url = '/plexus/api/flows/decide/versions';

        // viewPlexus is defined, exportPlexus is not: closed outside local.
        $this->getJson($url)->assertOk()->assertJsonPath('can', ['export' => false, 'edit' => false, 'activate' => false, 'evaluate' => false]);

        Gate::define('exportPlexus', fn (?Authenticatable $user) => false);
        $this->getJson($url)->assertOk()->assertJsonPath('can', ['export' => false, 'edit' => false, 'activate' => false, 'evaluate' => false]);

        $asked = 0;
        Gate::define('exportPlexus', function (?Authenticatable $user) use (&$asked) {
            $asked++;

            return true;
        });
        $this->getJson($url)->assertOk()->assertJsonPath('can', ['export' => true, 'edit' => false, 'activate' => false, 'evaluate' => false]);
        $this->assertSame(1, $asked);
    }

    public function test_the_versions_say_whether_the_reader_may_edit_and_activate(): void
    {
        $this->decide();
        $url = '/plexus/api/flows/decide/versions';

        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->getJson($url)->assertOk()->assertJsonPath('can', ['export' => false, 'edit' => true, 'activate' => false, 'evaluate' => false]);

        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
        $this->getJson($url)->assertOk()->assertJsonPath('can', ['export' => false, 'edit' => false, 'activate' => true, 'evaluate' => false]);
    }

    public function test_the_versions_say_whether_the_reader_may_evaluate(): void
    {
        $this->decide();
        $url = '/plexus/api/flows/decide/versions';

        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        $this->getJson($url)->assertOk()->assertJsonPath('can', ['export' => false, 'edit' => false, 'activate' => false, 'evaluate' => true]);

        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => false);
        $this->getJson($url)->assertOk()->assertJsonPath('can.evaluate', false);
    }

    public function test_the_list_says_whether_one_may_edit(): void
    {
        $url = '/plexus/api/flows';

        // viewPlexus is defined, editPlexus is not: closed outside local.
        $this->getJson($url)->assertOk()->assertJsonPath('can', ['edit' => false]);

        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        $this->getJson($url)->assertOk()->assertJsonPath('can', ['edit' => false]);

        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->getJson($url)->assertOk()->assertJsonPath('can', ['edit' => true]);
    }

    public function test_the_flows_are_refused_to_one_who_may_not_view(): void
    {
        $this->decide();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson('/plexus/api/flows')->assertForbidden();
        $this->getJson('/plexus/api/flows/decide')->assertForbidden();
        $this->getJson('/plexus/api/flows/decide/versions')->assertForbidden();
    }

    private function evaluate(Version $version, string $status = 'failed'): Evaluation
    {
        return Evaluation::create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => str_repeat('c', 64), 'status' => $status, 'runs' => 3,
            'started_at' => '2026-11-28 08:00:00', 'finished_at' => $status === 'running' ? null : '2026-11-28 09:00:00',
        ]);
    }

    private function newerVersion(Version $of): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config']['instructions'] = 'Version '.($of->number + 1);

        return $this->app->make(Plexus::class)->import($file);
    }

    public function test_a_flow_whose_newest_version_is_not_evaluated_says_which_one_was_last(): void
    {
        $one = $this->decide();
        $this->evaluate($one, 'passed');
        $last = $this->evaluate($one, 'failed');
        $two = $this->newerVersion($one);
        $this->newerVersion($two);

        $flow = $this->getJson('/plexus/api/flows')->assertOk()->json('flows.0');
        $this->assertSame(3, $flow['latest_version']['number']);
        $this->assertSame(['version', 'evaluation'], array_keys($flow['last_evaluated']));
        $this->assertSame(['id' => $one->getKey(), 'number' => 1], $flow['last_evaluated']['version']);
        $this->assertSame($last->getKey(), $flow['last_evaluated']['evaluation']['id']);
        $this->assertSame('failed', $flow['last_evaluated']['evaluation']['status']);
        $this->assertSame(['slug' => 'decide', 'name' => 'Decide, then act'], $flow['last_evaluated']['evaluation']['flow']);
        $this->assertSame(['id' => $one->getKey(), 'number' => 1, 'hash' => $one->hash], $flow['last_evaluated']['evaluation']['version']);
    }

    public function test_it_is_the_newest_version_that_was_evaluated_not_the_newest_evaluation(): void
    {
        $one = $this->decide();
        $two = $this->newerVersion($one);
        $this->newerVersion($two);
        $this->evaluate($two, 'passed');
        $this->evaluate($one, 'failed');

        $flow = $this->getJson('/plexus/api/flows')->assertOk()->json('flows.0');

        $this->assertSame(2, $flow['last_evaluated']['version']['number']);
    }

    public function test_a_flow_is_told_of_no_last_evaluation_when_its_newest_version_has_one_or_it_has_none(): void
    {
        $one = $this->decide();
        $this->assertNull($this->getJson('/plexus/api/flows')->json('flows.0.last_evaluated'));

        $this->evaluate($one, 'passed');
        $two = $this->newerVersion($one);
        $this->evaluate($two, 'running');

        $this->assertNull($this->getJson('/plexus/api/flows')->json('flows.0.last_evaluated'));
    }

    private function listQueries(Connection $connection): int
    {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $this->getJson('/plexus/api/flows')->assertOk();

        return count($connection->getQueryLog());
    }

    public function test_the_last_evaluation_costs_no_query_for_the_number_of_evaluations_or_versions(): void
    {
        $one = $this->decide();
        $connection = $one->getConnection();
        $counts = [];

        // The newest version is not evaluated, so the last evaluation is looked for.
        foreach ([1, 12] as $total) {
            while (Evaluation::count() < $total) {
                $this->evaluate($one);
            }
            $this->newerVersion($one);
            $counts[] = $this->listQueries($connection);
        }

        $this->assertSame($counts[0], $counts[1]);
    }

    public function test_the_last_evaluation_costs_a_fixed_number_of_queries_a_flow(): void
    {
        $connection = $this->decide()->getConnection();
        $counts = [];

        foreach ([1, 3] as $total) {
            while (Flow::count() < $total) {
                $slug = 'f'.Flow::count();
                $this->evaluate($this->newerVersionOf($slug));
                $this->newerVersionOf($slug, 'Newer');
            }
            $counts[] = $this->listQueries($connection);
        }

        // Eight queries a flow whose newest version was not evaluated (the rule of activation reads the active version
        // from the flow already read), two of them the last evaluation's (its version, then its latest evaluation); a
        // flow whose newest version was evaluated makes none of the two.
        $this->assertSame(8 * 2, $counts[1] - $counts[0]);
    }

    public function test_an_evaluation_gone_between_the_two_reads_leaves_the_last_evaluated_unsaid(): void
    {
        $one = $this->decide();
        $this->evaluate($one);
        $this->newerVersion($one);
        // The evaluation is deleted the moment its version has been found, as another process may.
        $gone = false;
        DB::listen(function (QueryExecuted $query) use (&$gone) {
            if (! $gone && str_contains($query->sql, 'plexus_versions') && str_contains($query->sql, 'plexus_evaluations')) {
                $gone = true;
                DB::table('plexus_evaluations')->delete();
            }
        });

        $flow = $this->getJson('/plexus/api/flows')->assertOk()->json('flows.0');

        $this->assertTrue($gone);
        $this->assertNull($flow['last_evaluated']);
    }

    /** @return array{0: int, 1: int} the queries of the versions list, and of them the ones that read evaluations by a window */
    private function versionsQueries(Connection $connection): array
    {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $this->getJson('/plexus/api/flows/decide/versions')->assertOk();
        $log = $connection->getQueryLog();

        return [count($log), count(array_filter($log, fn (array $query) => str_contains($query['query'], ' over (')))];
    }

    /**
     * The versions list's queries for 1, 3 and 30 versions of decide: each version with one failed evaluation and a
     * running latest (started long ago, so abandoned), the first with a passed one before them. With $read the flow's
     * cases read and the passed and failed evaluations count under them.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function versionsListCounts(bool $read): array
    {
        $version = $this->decide();
        $connection = $version->getConnection();
        if ($read) {
            $this->app->make(Plexus::class)->cases('decide', $this->cases());
        }
        $ended = fn (Version $version, string $status) => $read ? $this->counted($version, $status) : $this->evaluate($version, $status);
        $ended($version, 'passed');
        $ended($version, 'failed');
        $this->evaluate($version, 'running');
        // The settings are read once per request; their cost is pinned in OptionsTest.
        app(Options::class)->get('abandoned_minutes');
        $counts = [];

        foreach ([1, 3, 30] as $total) {
            while (Version::count() < $total) {
                $version = $this->newerVersion($version);
                $ended($version, 'failed');
                $this->evaluate($version, 'running');
            }
            $counts[] = $this->versionsQueries($connection);
        }

        return $counts;
    }

    public function test_the_versions_list_costs_the_same_for_1_3_and_30_versions_when_the_flows_cases_do_not_read(): void
    {
        // Fails without: the evaluations read at once in VersionResource::summaries() (eight more queries a version).
        $counts = $this->versionsListCounts(false);

        // The flow and its versions; for the whole list, the evaluations of every version (by a window), the overrules of
        // those the versions follow; the flows of the versions, the evaluation each version follows (one window a flow),
        // the latest of each (max(id)), and those evaluations loaded with their counts; whether the running latests are
        // abandoned (the flows of the running evaluations, then the rows); and who calls the flow. Nothing a version.
        $n = 2 + 1 + 1 + 4 + 2 + 1;
        $this->assertSame([[$n, 2], [$n, 2], [$n, 2]], $counts);
    }

    public function test_the_versions_list_costs_the_same_for_1_3_and_30_versions_when_the_flows_cases_read(): void
    {
        // Fails without: the evaluations read at once in VersionResource::summaries(), the followed window then holding
        // the rule's filters.
        $counts = $this->versionsListCounts(true);

        // As where the cases do not read: the followed window holds the filters of the rule of the latest that counts.
        $n = 2 + 1 + 1 + 4 + 2 + 1;
        $this->assertSame([[$n, 2], [$n, 2], [$n, 2]], $counts);
    }

    /** The list's entry and `GET api/versions/{id}`'s `version` agree on every key the list answers. */
    private function assertListedAsItsOwnPage(array $entry, string $slug): void
    {
        $own = $this->getJson('/plexus/api/versions/'.$entry['id'])->assertOk()->json('version');
        foreach ($entry as $key => $value) {
            $this->assertSame($own[$key], $value, "{$slug}, version {$entry['number']}: {$key}");
        }
    }

    public function test_the_versions_list_follows_the_evaluation_its_own_page_does_where_the_database_calls_a_hash_equal_that_php_does_not(): void
    {
        // On MariaDB and MySQL (the hash compared under utf8mb4_unicode_ci, which ignores case), the window joins the
        // later evaluation's upper-cased hash to the version's and picks it; countsUnder() refuses it in PHP:
        // Fails without: the read again by latestCounting() when the window's pick fails countsUnder()
        // On SQLite and PostgreSQL the hash is compared as stored, the window never picks the changed row, and this is a
        // pin there: the list and the page follow the earlier evaluation without the read again.
        $version = $this->decide();
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $earlier = $this->counted($version->fresh(), 'passed', '2026-11-28 09:00:00');
        $later = $this->counted($version->fresh(), 'failed', '2026-11-28 10:00:00');
        DB::table('plexus_evaluations')->where('id', $later->getKey())->update(['version_hash' => strtoupper($version->hash)]);

        $listed = $this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions');

        $this->assertCount(1, $listed);
        $this->assertListedAsItsOwnPage($listed[0], 'decide');
        $this->assertSame($earlier->getKey(), $listed[0]['evaluation']['id']);
        $this->assertSame($later->getKey(), $listed[0]['latest_evaluation']['id']);
    }

    public function test_the_versions_list_answers_each_version_as_its_own_page_does(): void
    {
        // A pin: the list and a version's own answer agree today; the batched reads must keep them so. Tried by dropping
        // orderBy('imported') from the followed window: the version whose two evaluations finished in one second differs.
        $marks = [];
        foreach (['decide' => true, 'other' => false] as $slug => $read) {
            $version = fn (string $name) => $this->newerVersionOf($slug, $name);
            $none = $version('None');
            if ($read) {
                $this->app->make(Plexus::class)->cases('decide', $this->cases());
            }
            $flow = Flow::where('slug', $slug)->firstOrFail();
            $ended = fn (Version $of, string $status, ?string $finished, bool $imported = false, ?string $started = null) => Evaluation::create([
                'flow_id' => $flow->getKey(), 'version_id' => $of->getKey(), 'version_hash' => $of->hash,
                'cases_hash' => $flow->cases_hash ?? str_repeat('c', 64), 'status' => $status, 'runs' => 3, 'imported' => $imported,
                'started_at' => $started ?? '2026-11-28 08:00:00', 'finished_at' => $finished,
            ]);

            $passedThenFailed = $version('Passed then failed');
            $ended($passedThenFailed, 'passed', '2026-11-28 09:00:00');
            $ended($passedThenFailed, 'failed', '2026-11-28 10:00:00');

            // Played here first, then imported, both in one second: the rule of the latest that counts takes the one
            // played here, the higher id notwithstanding.
            $oneSecond = $version('One second');
            $playedHere = $ended($oneSecond, 'passed', '2026-11-28 11:00:00');
            $imported = $ended($oneSecond, 'failed', '2026-11-28 11:00:00', true);

            $abandoned = $version('Abandoned');
            $ended($abandoned, 'failed', '2026-11-28 09:00:00');
            $ended($abandoned, 'running', null, false, now()->subHour()->toDateTimeString());

            $alive = $version('Alive');
            $ended($alive, 'running', null, false, now()->toDateTimeString());

            $overruled = $version('Overruled');
            if ($read) {
                $this->countedWithOverrules($overruled, 1);
            } else {
                $pass = $ended($overruled, 'passed', '2026-11-28 09:00:00');
                EvaluationResult::create([
                    'evaluation_id' => $pass->getKey(), 'case_id' => 'answering-1', 'group' => 'answering', 'run_index' => 1, 'result' => 'warn',
                    'checks_passed' => true, 'overruled_at' => '2026-12-01 10:00:00', 'overruled_by' => 'someone', 'overrule_note' => 'Fine.',
                ]);
                $overruled->fresh()->markPassed(['hash' => $overruled->hash, 'passed' => true, 'evaluation' => $pass->getKey()]);
            }

            $active = $version('Active');
            $ended($active, 'passed', '2026-11-28 09:00:00');
            Flow::whereKey($flow->getKey())->update(['active_version_id' => $active->getKey()]);

            $listed = $this->getJson("/plexus/api/flows/{$slug}/versions")->assertOk()->json('versions');
            $this->assertCount(7, $listed);
            foreach ($listed as $entry) {
                $this->assertListedAsItsOwnPage($entry, $slug);
                $marks[$slug][$entry['id']] = [$entry['evaluation']['id'] ?? null, $entry['latest_evaluation']['abandoned'] ?? null, $entry['passed_by'] !== null];
            }

            // Every branch is met: the tie of one second (where the cases read, the one played here; elsewhere the higher
            // id), an abandoned latest and an alive one, a pass marked.
            $this->assertSame(($read ? $playedHere : $imported)->getKey(), $marks[$slug][$oneSecond->getKey()][0]);
            $this->assertNull($marks[$slug][$none->getKey()][0]);
            $this->assertTrue($marks[$slug][$abandoned->getKey()][1]);
            $this->assertFalse($marks[$slug][$alive->getKey()][1]);
            $this->assertTrue($marks[$slug][$overruled->getKey()][2]);
        }
    }

    public function test_the_versions_list_answers_each_versions_own_evaluations(): void
    {
        $one = $this->decide();
        $two = $this->newerVersion($one);
        $first = $this->evaluate($one, 'passed');
        $made = [];
        foreach (range(1, 23) as $i) {
            $made[] = $this->evaluate($two)->getKey();
        }

        $versions = $this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions');

        $this->assertSame(2, $versions[0]['number']);
        $this->assertSame(array_map(fn (int $id) => ['id' => $id, 'status' => 'failed'], array_slice($made, 3)), $versions[0]['evaluations']);
        $this->assertSame(23, $versions[0]['evaluations_count']);
        $this->assertSame([['id' => $first->getKey(), 'status' => 'passed']], $versions[1]['evaluations']);
        $this->assertSame(1, $versions[1]['evaluations_count']);
        $this->newerVersion($two);
        $versions = $this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions');
        $this->assertSame([], $versions[0]['evaluations']);
        $this->assertSame(0, $versions[0]['evaluations_count']);
    }

    private function newerVersionOf(string $slug, string $instructions = 'First'): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow']['slug'] = $slug;
        $file['version']['graph']['nodes'][1]['config']['instructions'] = $instructions;

        return $this->app->make(Plexus::class)->import($file);
    }

    /** An evaluation of the version that counts under the flow's set now, passed, with $overruled plays overruled. */
    private function countedWithOverrules(Version $version, int $overruled): Evaluation
    {
        $flow = Flow::findOrFail($version->flow_id);
        $evaluation = Evaluation::create([
            'flow_id' => $flow->getKey(), 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => $flow->cases_hash, 'status' => 'passed', 'runs' => 3,
            'started_at' => '2026-11-28 08:00:00', 'finished_at' => '2026-11-28 09:00:00',
        ]);
        foreach (range(1, $overruled) as $run) {
            EvaluationResult::create([
                'evaluation_id' => $evaluation->getKey(), 'case_id' => 'answering-1', 'group' => 'answering', 'run_index' => $run, 'result' => 'warn',
                'checks_passed' => true, 'overruled_at' => '2026-12-01 10:00:00', 'overruled_by' => "v{$version->number}", 'overrule_note' => 'Fine.',
            ]);
        }
        // The version is marked by it, as the end of an evaluation would mark it.
        $version->fresh()->reconcile();

        return $evaluation;
    }

    public function test_the_versions_list_reads_the_overrules_of_every_versions_pass_in_one_query(): void
    {
        $version = $this->decide();
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $connection = $version->getConnection();
        $this->countedWithOverrules($version->fresh(), 1);
        $notes = [];
        $totals = [];

        foreach ([1, 3] as $total) {
            while (Version::count() < $total) {
                $version = $this->newerVersion($version);
                $this->countedWithOverrules($version, $version->number);
            }
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $versions = $this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions');
            $notes[] = count(array_filter($connection->getQueryLog(), fn (array $query) => str_contains($query['query'], 'overrule_note')));
            $totals[] = count($connection->getQueryLog());

            foreach ($versions as $listed) {
                $this->assertSame($listed['number'], $listed['evaluation']['overruled']);
                $this->assertArrayNotHasKey('overrules', $listed['evaluation']);
                $this->assertSame($listed['evaluation']['id'], $listed['passed_by']['id']);
                $this->assertSame($listed['number'], $listed['passed_by']['overruled']);
                $this->assertSame(array_fill(0, $listed['number'], 'v'.$listed['number']), array_column($listed['passed_by']['overrules'], 'by'));
            }
        }

        $this->assertSame([1, 1], $notes);
        // Nothing a version, and one query for each pass with overrules: its plays, read to weigh it again without them
        // (an accepted limit).
        $this->assertSame(2, $totals[1] - $totals[0]);
        $this->assertCount(3, $versions);
    }

    /** An evaluation of the version that counts under the flow's set now, ended as $status. */
    private function counted(Version $version, string $status, string $finished = '2026-11-28 09:00:00'): Evaluation
    {
        $flow = Flow::findOrFail($version->flow_id);

        return Evaluation::create([
            'flow_id' => $flow->getKey(), 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => $flow->cases_hash, 'status' => $status, 'runs' => 3,
            'started_at' => '2026-11-28 08:00:00', 'finished_at' => $finished,
        ]);
    }

    public function test_a_flows_active_version_that_is_not_its_latest_says_what_its_latest_counting_evaluation_came_to(): void
    {
        $one = $this->decide();
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $this->counted($one->fresh(), 'passed', '2026-11-28 09:00:00');
        // Failed later, as when an overrule is withdrawn: the version stays active, its mark taken.
        $failed = $this->counted($one->fresh(), 'failed', '2026-11-29 09:00:00');
        Flow::where('slug', 'decide')->update(['active_version_id' => $one->getKey()]);
        $two = $this->newerVersion($one);

        $expected = ['id' => $one->getKey(), 'number' => 1, 'hash' => $one->hash, 'evaluation' => ['id' => $failed->getKey(), 'status' => 'failed'], 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]];
        $this->assertSame($expected, $this->getJson('/plexus/api/flows')->assertOk()->json('flows.0.active_version'));
        $this->assertSame($expected, $this->getJson('/plexus/api/flows/decide')->assertOk()->json('flow.active_version'));
        $this->assertSame(2, $this->getJson('/plexus/api/flows/decide')->json('flow.latest_version.number'));
        // A version's answer says its flow's active version the same way, whichever version is read.
        foreach ([$one, $two] as $version) {
            $this->assertSame($expected, $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version.flow.active_version'));
        }
    }

    public function test_a_flows_active_version_with_no_counting_evaluation_says_none(): void
    {
        $one = $this->decide();
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $this->evaluate($one, 'passed');
        Flow::where('slug', 'decide')->update(['active_version_id' => $one->getKey()]);
        $this->newerVersion($one);

        // The evaluation played another case set than the flow's: it counts for nothing.
        $this->assertSame(['id' => $one->getKey(), 'number' => 1, 'hash' => $one->hash, 'evaluation' => null, 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]], $this->getJson('/plexus/api/flows')->json('flows.0.active_version'));
    }

    public function test_a_flows_active_version_that_is_its_latest_is_said_from_the_latest_versions_own_summary_at_no_cost(): void
    {
        $one = $this->decide();
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $failed = $this->counted($one->fresh(), 'failed');
        $connection = $one->getConnection();

        $none = $this->listQueries($connection);
        Flow::where('slug', 'decide')->update(['active_version_id' => $one->getKey()]);
        $active = $this->listQueries($connection);

        $flow = $this->getJson('/plexus/api/flows')->json('flows.0');
        $this->assertSame(['id' => $one->getKey(), 'number' => 1, 'hash' => $one->hash, 'evaluation' => ['id' => $failed->getKey(), 'status' => 'failed'], 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]], $flow['active_version']);
        $this->assertSame($flow['latest_version']['evaluation']['id'], $flow['active_version']['evaluation']['id']);
        // The active version's own row: its evaluation is the one the latest version's summary found.
        $this->assertSame(1, $active - $none);
    }

    public function test_a_flows_active_version_that_is_not_its_latest_costs_a_fixed_number_of_queries_a_flow(): void
    {
        $connection = $this->decide()->getConnection();
        $counts = [];

        foreach ([1, 3] as $total) {
            while (Flow::count() < $total) {
                $slug = 'f'.Flow::count();
                $active = $this->newerVersionOf($slug);
                $this->evaluate($active);
                Flow::where('slug', $slug)->update(['active_version_id' => $active->getKey()]);
                $this->evaluate($this->newerVersionOf($slug, 'Newer'));
            }
            $counts[] = $this->listQueries($connection);
        }

        // Thirteen a flow whose active version is not its newest (the rule of activation reads the active version from
        // the flow already read): two of them look for that version's evaluation (its flow, then, its cases being none,
        // the latest that ended; where they can be read, the rule of the latest that counts asks one or two more). A
        // flow whose active version is its newest asks none of them.
        $this->assertSame(13 * 2, $counts[1] - $counts[0]);
    }

    public function test_the_flows_band_says_how_many_plays_its_latest_versions_evaluation_overruled_and_reads_no_note(): void
    {
        $version = $this->decide();
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $this->countedWithOverrules($version->fresh(), 2);
        $connection = $version->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        foreach (['/plexus/api/flows/decide' => 'flow.latest_version', '/plexus/api/flows' => 'flows.0.latest_version'] as $address => $path) {
            $latest = $this->getJson($address)->assertOk()->json($path);

            $this->assertSame(2, $latest['evaluation']['overruled']);
            $this->assertArrayNotHasKey('overrules', $latest['evaluation']);
            $this->assertArrayNotHasKey('passed_by', $latest);
        }
        $this->assertSame([], array_filter($connection->getQueryLog(), fn (array $query) => str_contains($query['query'], 'overrule_note')));
    }

    /** A flow of the decide file under `$slug`, its knowledge read from the `site_docs` source. */
    private function sourcedFlow(string $slug): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow']['slug'] = $slug;
        $file['version']['knowledge'] = ['site' => ['driver' => 'in_context', 'source' => 'site_docs']];

        return $this->app->make(Plexus::class)->import($file);
    }

    /** A flow of the decide file under `$slug`, holding a copy of the library's `site` base as it was. */
    private function copyingFlow(string $slug): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow']['slug'] = $slug;
        $file['version']['knowledge'] = ['site' => ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'Services.txt', 'text' => 'Then.']]]];

        return $this->app->make(Plexus::class)->import($file);
    }

    public function test_two_flows_whose_active_versions_hold_one_library_base_say_it_is_behind_and_read_its_documents_once(): void
    {
        $base = KnowledgeBase::create(['name' => 'site']);
        KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => 0, 'name' => 'Services.txt', 'text' => 'Now.', 'bytes' => 4]);
        $one = $this->copyingFlow('one');
        $two = $this->copyingFlow('two');
        Flow::where('slug', 'one')->update(['active_version_id' => $one->getKey()]);
        Flow::where('slug', 'two')->update(['active_version_id' => $two->getKey()]);
        $flows = null;

        $queries = $this->queriesOnTheLibrary(function () use (&$flows) {
            $flows = collect($this->getJson('/plexus/api/flows')->assertOk()->json('flows'))->keyBy('slug');
        });

        $this->assertSame(['behind' => ['site'], 'gone' => []], $flows['one']['active_version']['documents']['library']);
        $this->assertSame(['behind' => ['site'], 'gone' => []], $flows['two']['active_version']['documents']['library']);
        $this->assertCount(1, array_filter($queries, fn (string $query) => preg_match('/\bfrom\s+[`"]?plexus_knowledge_documents\b/i', $query) === 1));
    }

    public function test_two_flows_on_one_source_ask_it_once_and_say_their_active_and_latest_versions_are_behind(): void
    {
        $asked = 0;
        $text = 'We build agent flows for Laravel.';
        $this->app->make(Registry::class)->source('site_docs', function () use (&$asked, &$text) {
            $asked++;

            return [['name' => 'Services.txt', 'text' => $text]];
        });
        $one = $this->sourcedFlow('one');
        $two = $this->sourcedFlow('two');
        $newer = $this->newerVersionOf('two');
        Flow::where('slug', 'one')->update(['active_version_id' => $one->getKey()]);
        Flow::where('slug', 'two')->update(['active_version_id' => $two->getKey()]);
        $text = 'Changed.';
        $asked = 0;

        $flows = collect($this->getJson('/plexus/api/flows')->assertOk()->json('flows'))->keyBy('slug');

        $behind = ['behind' => ['site'], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]];
        $this->assertSame($behind, $flows['one']['active_version']['documents']);
        $this->assertSame($behind, $flows['one']['latest_version']['documents']);
        $this->assertSame($behind, $flows['two']['active_version']['documents']);
        $this->assertSame($newer->getKey(), $flows['two']['latest_version']['id']);
        // The newer version carries its documents in the file and names no source.
        $this->assertSame(['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]], $flows['two']['latest_version']['documents']);
        $this->assertSame(1, $asked);
    }

    public function test_a_flows_versions_whose_source_cannot_be_read_or_that_name_none_say_so(): void
    {
        $this->app->make(Registry::class)->source('site_docs', fn () => [['name' => 'Services.txt', 'text' => 'x']]);
        $one = $this->sourcedFlow('one');
        Flow::where('slug', 'one')->update(['active_version_id' => $one->getKey()]);
        $this->decide();
        $this->app->make(Registry::class)->source('site_docs', fn () => 'not documents');

        $flows = collect($this->getJson('/plexus/api/flows')->assertOk()->json('flows'))->keyBy('slug');

        $this->assertSame(['behind' => [], 'unreadable' => ['site'], 'library' => ['behind' => [], 'gone' => []]], $flows['one']['active_version']['documents']);
        $this->assertSame(['behind' => [], 'unreadable' => ['site'], 'library' => ['behind' => [], 'gone' => []]], $flows['one']['latest_version']['documents']);
        $this->assertSame(['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]], $flows['decide']['latest_version']['documents']);
        $this->assertNull($flows['decide']['active_version']);
    }
}
