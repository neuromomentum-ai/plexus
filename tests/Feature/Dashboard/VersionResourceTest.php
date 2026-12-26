<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Dashboard\Resources\VersionResource;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\HoldsAToolGone;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Mode;

class VersionResourceTest extends TestCase
{
    use HoldsAToolGone;
    use ListeningFlow;
    use RefreshDatabase;

    private Version $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
    }

    private function resource(): VersionResource
    {
        return new VersionResource($this->app->make(Registry::class));
    }

    private function storeCases(): Flow
    {
        $this->app->make(Plexus::class)->cases('decide', json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true));

        return Flow::where('slug', 'decide')->first();
    }

    private function evaluation(Version $version, string $status, string $finishedAt): Evaluation
    {
        $flow = Flow::find($version->flow_id);

        return Evaluation::create([
            'flow_id' => $flow->getKey(),
            'version_id' => $version->getKey(),
            'version_hash' => $version->hash,
            'cases_hash' => $flow->cases_hash ?? str_repeat('c', 64),
            'status' => $status,
            'runs' => 3,
            'gate' => ['passed' => $status === 'passed', 'errors' => 0, 'failed' => 0, 'groups' => []],
            'started_at' => '2026-11-28 08:00:00',
            'finished_at' => $finishedAt,
        ]);
    }

    private function rawRow(Version $version): array
    {
        return (array) $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->first();
    }

    public function test_a_version_is_summarised_as_stored()
    {
        $summary = $this->resource()->summary($this->version);

        $this->assertSame([
            'id', 'number', 'state', 'note', 'author', 'hash', 'created_at', 'passed_at', 'nodes',
            'readable', 'problems', 'calls_model', 'components_changed', 'why_not_activatable', 'trigger_on', 'trigger_queue', 'trigger_off', 'evaluation', 'evaluation_checked',
            'latest_evaluation', 'documents', 'times_misfit', 'evaluations', 'evaluations_count',
        ], array_keys($summary));
        $this->assertSame($this->version->getKey(), $summary['id']);
        $this->assertSame(1, $summary['number']);
        $this->assertSame('draft', $summary['state']);
        $this->assertSame('Decides whether to answer, then answers or declines.', $summary['note']);
        $this->assertNull($summary['author']);
        $this->assertSame($this->version->hash, $summary['hash']);
        $this->assertSame($this->version->created_at->utc()->toIso8601String(), $summary['created_at']);
        $this->assertNull($summary['passed_at']);
        $this->assertSame(count($this->version->graph['nodes']), $summary['nodes']);
        $this->assertGreaterThan(1, $summary['nodes']);
        $this->assertTrue($summary['readable']);
        $this->assertSame([], $summary['problems']);
        $this->assertTrue($summary['calls_model']);
        $this->assertFalse($summary['components_changed']);
        $this->assertSame('A version that calls a model needs a passed evaluation.', $summary['why_not_activatable']);
        $this->assertFalse($summary['trigger_on']);
        $this->assertNull($summary['trigger_queue']);
        $this->assertFalse($summary['trigger_off']);
        $this->assertNull($summary['evaluation']);
        $this->assertFalse($summary['evaluation_checked']);
        $this->assertNull($summary['latest_evaluation']);
    }

    public function test_an_evaluation_of_a_case_set_no_longer_the_flows_is_the_latest_and_none_counts()
    {
        $this->storeCases();
        $evaluation = $this->evaluation($this->version, 'passed', '2026-11-28 09:00:00');
        $evaluation->forceFill(['cases_hash' => str_repeat('d', 64)])->saveQuietly();

        $summary = $this->resource()->summary($this->version->fresh());

        $this->assertNull($summary['evaluation']);
        $this->assertTrue($summary['evaluation_checked']);
        $this->assertSame((new EvaluationResource)->summary($evaluation->fresh()), $summary['latest_evaluation']);
    }

    public function test_a_running_evaluation_is_the_latest_while_an_older_one_counts()
    {
        $flow = $this->storeCases();
        $counting = $this->evaluation($this->version, 'failed', '2026-11-28 09:00:00');
        $running = Evaluation::create([
            'flow_id' => $flow->getKey(), 'version_id' => $this->version->getKey(), 'version_hash' => $this->version->hash,
            'cases_hash' => $flow->cases_hash, 'status' => 'running', 'runs' => 3, 'started_at' => '2026-11-28 10:00:00',
        ]);

        $summary = $this->resource()->summary($this->version->fresh());

        $this->assertSame($counting->getKey(), $summary['evaluation']['id']);
        $this->assertSame((new EvaluationResource)->summary($running->fresh()), $summary['latest_evaluation']);
        $this->assertSame('running', $summary['latest_evaluation']['status']);
    }

    public function test_a_version_with_a_passed_evaluation_names_it_checked()
    {
        $this->storeCases();
        $evaluation = $this->evaluation($this->version, 'passed', '2026-11-28 09:00:00');

        $summary = $this->resource()->summary($this->version);

        $this->assertTrue($summary['evaluation_checked']);
        $this->assertSame(
            (new EvaluationResource)->summary($evaluation->fresh()),
            $summary['evaluation'],
        );
        $this->assertSame('passed', $summary['evaluation']['status']);
    }

    public function test_a_stale_mark_is_shown_as_stored_and_nothing_is_written()
    {
        $this->storeCases();
        $passed = $this->evaluation($this->version, 'passed', '2026-11-28 09:00:00');
        $this->version->markPassed(['hash' => $this->version->hash, 'passed' => true, 'evaluation' => $passed->getKey()]);
        $failed = $this->evaluation($this->version, 'failed', '2026-11-28 10:00:00');
        $version = $this->version->fresh();
        $before = $this->rawRow($version);
        $this->assertSame('passed', $before['state']);

        $summary = $this->resource()->summary($version);

        $this->assertSame('passed', $summary['state']);
        $this->assertNotNull($summary['passed_at']);
        $this->assertSame($failed->getKey(), $summary['evaluation']['id']);
        $this->assertSame('failed', $summary['evaluation']['status']);
        $this->assertTrue($summary['evaluation_checked']);
        $this->assertSame($before, $this->rawRow($version));
    }

    public function test_why_a_version_may_not_be_activated_is_told_as_stored_and_null_for_the_active_one()
    {
        $this->version->forceFill(['passed_at' => now()])->saveQuietly();
        $this->assertNull($this->resource()->summary($this->version->fresh())['why_not_activatable']);

        $this->app->make(Registry::class)->version('engine', '9.9.9');
        $this->assertSame(ComponentsChanged::SENTENCE, $this->resource()->summary($this->version->fresh())['why_not_activatable']);

        Flow::where('slug', 'decide')->update(['active_version_id' => $this->version->getKey()]);
        $this->assertNull($this->resource()->summary($this->version->fresh())['why_not_activatable']);
    }

    public function test_a_version_this_application_cannot_run_is_summarised_from_what_is_stored()
    {
        $graph = $this->version->graph;
        $graph['nodes'][1]['type'] = 'host.gone';
        $this->version->getConnection()->table('plexus_versions')->where('id', $this->version->getKey())->update(['graph' => json_encode($graph)]);

        $summary = $this->resource()->summary($this->version->fresh());

        $this->assertFalse($summary['readable']);
        $this->assertNotSame([], $summary['problems']);
        $this->assertStringContainsString('host.gone', implode(' ', $summary['problems']));
        $this->assertNull($summary['calls_model']);
        $this->assertNull($summary['components_changed']);
        $this->assertSame('This application cannot run this version.', $summary['why_not_activatable']);
        $this->assertSame(count($graph['nodes']), $summary['nodes']);
    }

    public function test_a_version_whose_skill_brings_a_tool_no_longer_registered_cannot_be_run_here()
    {
        $version = $this->holdingAToolGone($this->version);

        $summary = $this->resource()->summary($version);
        $detail = $this->resource()->detail($version, request());

        foreach ([$summary, $detail] as $read) {
            $this->assertFalse($read['readable']);
            $this->assertSame([self::TOOL_GONE], $read['problems']);
            $this->assertNull($read['calls_model']);
            $this->assertSame('This application cannot run this version.', $read['why_not_activatable']);
        }
    }

    public function test_a_version_without_skills_is_read_as_before()
    {
        $summary = $this->resource()->summary($this->version->fresh());

        $this->assertTrue($summary['readable']);
        $this->assertSame([], $summary['problems']);
        $this->assertTrue($summary['calls_model']);
    }

    public function test_a_stored_graph_that_is_not_an_object_or_whose_nodes_are_not_a_list_has_no_nodes()
    {
        foreach (['{"schema":1,"nodes":5}', '{"schema":1,"nodes":"x"}', '{"schema":1}', '"a graph"', '7', 'null'] as $stored) {
            $this->version->getConnection()->table('plexus_versions')->where('id', $this->version->getKey())->update(['graph' => $stored]);

            $summary = $this->resource()->summary($this->version->fresh());

            $this->assertSame(0, $summary['nodes'], $stored);
            $this->assertFalse($summary['readable'], $stored);
            $this->assertNotSame([], $summary['problems'], $stored);
            $this->assertNull($summary['calls_model'], $stored);
        }
    }

    public function test_a_version_whose_flows_cases_cannot_be_read_shows_its_latest_finished_evaluation_unchecked()
    {
        $flow = $this->storeCases();
        $this->evaluation($this->version, 'passed', '2026-11-28 09:00:00');
        $latest = $this->evaluation($this->version, 'failed', '2026-11-28 10:00:00');
        $this->evaluation($this->version, 'error', '2026-11-28 11:00:00');
        Evaluation::create([
            'flow_id' => $flow->getKey(), 'version_id' => $this->version->getKey(), 'version_hash' => $this->version->hash,
            'cases_hash' => $flow->cases_hash, 'status' => 'running', 'runs' => 3, 'started_at' => '2026-11-28 12:00:00',
        ]);

        $cases = $flow->cases;
        $cases['cases'][0]['checks'][] = ['use' => 'host.rules'];
        $flow->getConnection()->table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => json_encode($cases)]);

        $summary = $this->resource()->summary($this->version->fresh());

        $this->assertFalse($summary['evaluation_checked']);
        $this->assertSame($latest->getKey(), $summary['evaluation']['id']);
        $this->assertSame('failed', $summary['evaluation']['status']);
        $this->assertTrue($summary['readable']);
    }

    public function test_a_version_answers_the_evaluations_it_has_had_oldest_first(): void
    {
        $this->assertSame([], $this->resource()->summary($this->version)['evaluations']);
        $this->assertSame(0, $this->resource()->summary($this->version)['evaluations_count']);

        $passed = $this->evaluation($this->version, 'passed', '2026-11-28 09:00:00');
        $failed = $this->evaluation($this->version, 'failed', '2026-11-28 10:00:00');
        $error = $this->evaluation($this->version, 'error', '2026-11-28 11:00:00');
        $running = $this->evaluation($this->version, 'running', '2026-11-28 12:00:00');

        $summary = $this->resource()->summary($this->version->fresh());

        $this->assertSame([
            ['id' => $passed->getKey(), 'status' => 'passed'],
            ['id' => $failed->getKey(), 'status' => 'failed'],
            ['id' => $error->getKey(), 'status' => 'error'],
            ['id' => $running->getKey(), 'status' => 'running'],
        ], $summary['evaluations']);
        $this->assertSame(4, $summary['evaluations_count']);
    }

    public function test_a_version_answers_the_twenty_latest_evaluations_and_how_many_there_are(): void
    {
        $made = [];
        foreach (range(1, 23) as $i) {
            $made[] = $this->evaluation($this->version, 'passed', '2026-11-28 09:00:00')->getKey();
        }

        $summary = $this->resource()->summary($this->version->fresh());

        $this->assertSame(array_slice($made, 3), array_column($summary['evaluations'], 'id'));
        $this->assertSame(23, $summary['evaluations_count']);
    }

    public function test_each_versions_graph_is_built_once_by_its_summary_and_by_the_list(): void
    {
        // Fails without: componentsChangedWith($graph) and whyNotActivatableAsStoredWith($graph, …) in VersionResource::summarised()
        $built = 0;
        // Graph::fromArray() asks each node's problems() once a build: the count is of the builds.
        $this->app->make(Registry::class)->node(new class('host.counted', fn () => new Outcome('out', []), function () use (&$built) {
            $built++;
        }) extends ClosureNode
        {

            private readonly Closure $counted;

            public function __construct(string $name, Closure $run, Closure $counted)
            {
                parent::__construct($name, $run);
                $this->counted = $counted;
            }

            public function problems(array $config): array
            {
                ($this->counted)();

                return [];
            }
        });

        $versions = [];
        foreach ([1, 2, 3] as $i) {
            $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
            $file['version']['graph']['nodes'][] = ['id' => 'counted', 'type' => 'host.counted', 'config' => ['n' => $i]];
            $file['version']['graph']['edges'][0] = ['from' => 'start', 'port' => 'out', 'to' => 'counted'];
            $file['version']['graph']['edges'][] = ['from' => 'counted', 'port' => 'out', 'to' => 'decide'];
            $versions[] = $this->app->make(Plexus::class)->import($file);
        }
        $this->assertNull(Flow::where('slug', 'decide')->value('active_version_id'));

        $built = 0;
        $this->resource()->summary($versions[0]->fresh());
        $this->assertSame(1, $built);

        $built = 0;
        $this->resource()->summaries(Version::query()->orderByDesc('number')->get());
        $this->assertSame(3, $built);
    }

    public function test_the_evaluations_cost_one_query_a_version_whatever_their_number(): void
    {
        $connection = $this->version->getConnection();
        $counts = [];
        foreach ([1, 30] as $total) {
            while (Evaluation::count() < $total) {
                $this->evaluation($this->version, 'passed', '2026-11-28 09:00:00');
            }
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->resource()->summary($this->version->fresh());
            $counts[] = count($connection->getQueryLog());
        }
        $this->assertSame($counts[0], $counts[1]);

        $windowed = array_filter($connection->getQueryLog(), fn (array $query) => str_contains($query['query'], 'over ()'));
        $this->assertCount(1, $windowed, 'the evaluations are read in one query');
    }

    // Fails without: a mail's run asked for on any queue, so its trigger is not said to start none.
    public function test_a_version_with_a_mail_trigger_is_not_said_to_start_no_run(): void
    {
        $said = [];
        foreach ([$this->listeningToMail(), $this->listening()] as $flow) {
            $listens = $flow->activeVersion;
            $next = Version::draft($flow->fresh(), Graph::fromArray(['schema' => 1, 'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'keep', 'type' => 'keeps'],
            ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'keep']]], $this->app->make(Registry::class)));
            $next->activate();
            config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
            $summary = $this->resource()->summary($listens->fresh());
            $said[] = [$summary['trigger_on'], $summary['trigger_queue']];
            config(['plexus.queue.connection' => 'database']);
        }

        $this->assertSame([[true, null], [true, Mode::NO_RUNS]], $said);
    }
}
