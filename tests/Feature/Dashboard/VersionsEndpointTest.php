<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\DraftsCallers;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\Support\WatchesTheLibrary;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class VersionsEndpointTest extends TestCase
{
    use DraftsCallers;
    use RefreshDatabase;
    use TakesInput;
    use WatchesTheLibrary;
    use WithoutKnowledgeMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    private function decide(): Version
    {
        return $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
    }

    private function raw(Version $version, array $columns): void
    {
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update($columns);
    }

    public function test_a_version_is_read_with_its_graph_positions_and_what_the_reader_may_do(): void
    {
        $version = $this->decide();
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
        Gate::define('exportPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->raw($version, ['layout' => json_encode(['decide' => ['x' => 480, 'y' => 120]])]);
        Flow::where('slug', 'decide')->update(['active_version_id' => $version->getKey()]);

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version');

        $this->assertSame($version->getKey(), $body['id']);
        $this->assertTrue($body['readable']);
        $this->assertSame(['slug' => 'decide', 'name' => 'Decide, then act', 'active_version' => ['id' => $version->getKey(), 'number' => 1, 'hash' => $version->hash, 'evaluation' => null, 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]]], $body['flow']);
        $this->assertSame(['answered', 'decide', 'declined', 'route', 'start'], array_column($body['graph']['nodes'], 'id'));
        $decide = collect($body['graph']['nodes'])->firstWhere('id', 'decide');
        $this->assertSame(['id', 'type', 'known', 'trigger', 'calls_model', 'ports', 'reads', 'gives', 'states', 'config'], array_keys($decide));
        $this->assertSame(['input.text' => 'known'], $decide['states']);
        $this->assertSame(['input.text'], $decide['reads']);
        $this->assertSame(['nodes.decide.structured.kind'], collect($body['graph']['nodes'])->firstWhere('id', 'route')['reads']);
        $this->assertSame('agent', $decide['type']);
        $this->assertTrue($decide['known']);
        $this->assertFalse($decide['trigger']);
        $this->assertTrue($decide['calls_model']);
        $this->assertSame($this->app->make(Registry::class)->nodeType('agent')->ports($decide['config']), $decide['ports']);
        $this->assertSame($version->graph['edges'], $body['graph']['edges']);
        $this->assertContains(['from' => 'start', 'port' => 'out', 'to' => 'decide'], $body['graph']['edges']);
        $this->assertCount(4, $body['graph']['edges']);
        $this->assertSame(['decide' => ['x' => 480, 'y' => 120]], $body['positions']);
        $this->assertSame(['site'], $body['knowledge']);
        $this->assertSame(['change' => true, 'export' => true, 'edit' => true, 'activate' => false, 'evaluate' => false, 'run' => false], $body['can']);
    }

    public function test_a_flow_without_an_active_version_says_so(): void
    {
        $version = $this->decide();

        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->assertJsonPath('version.flow.active_version', null);
    }

    public function test_empty_maps_are_objects_in_the_body(): void
    {
        $version = $this->decide();

        $body = $this->get('/plexus/api/versions/'.$version->getKey())->assertOk()->getContent();

        $this->assertStringContainsString('"positions":{}', $body);
        $this->assertStringContainsString('"id":"start","type":"trigger.chat","known":true,"trigger":true,"calls_model":false,"ports":["out"],"reads":[],"gives":null,"states":{},"config":{}', $body);
    }

    public function test_knowledge_is_named_and_never_shown(): void
    {
        $version = $this->decide();

        $response = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk();

        $response->assertJsonPath('version.knowledge', ['site']);
        $this->assertStringNotContainsString('We build agent flows for Laravel.', $response->getContent());
        $this->assertStringNotContainsString('Services.txt', $response->getContent());
    }

    public function test_the_skills_it_holds_are_named_sorted_and_never_shown(): void
    {
        $version = $this->decide();
        $copy = fn (string $instructions) => ['description' => 'A line.', 'instructions' => $instructions, 'tools' => []];
        $this->raw($version, ['skills' => json_encode(['plain-words' => $copy('Use short words.'), 'draft-message' => $copy('Write it short.')])]);

        $response = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk();

        $response->assertJsonPath('version.skills', ['draft-message', 'plain-words']);
        $this->assertStringNotContainsString('Use short words.', $response->getContent());
        $this->assertStringNotContainsString('Write it short.', $response->getContent());
    }

    public function test_a_version_without_skills_names_none_and_skills_stored_as_something_else_are_none(): void
    {
        $version = $this->decide();

        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->assertJsonPath('version.skills', []);

        $this->raw($version, ['skills' => json_encode(['b', 'a'])]);
        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->assertJsonPath('version.skills', []);
    }

    public function test_knowledge_stored_as_something_else_is_none(): void
    {
        $version = $this->decide();
        $this->raw($version, ['knowledge' => json_encode(['b', 'a'])]);

        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->assertJsonPath('version.knowledge', []);
    }

    public function test_can_change_follows_the_gate_for_this_requests_user(): void
    {
        $version = $this->decide();
        $url = '/plexus/api/versions/'.$version->getKey();

        // No gate defined, in local: open.
        $this->app->forgetInstance(GateContract::class);
        Gate::clearResolvedInstance(GateContract::class);
        $this->app['env'] = 'local';
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.change', true);

        // viewPlexus defined and changePlexus not, outside local: the reader may look and not change.
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->app['env'] = 'testing';
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.change', false);

        Gate::define('changePlexus', fn (?Authenticatable $user) => false);
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.change', false);

        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.change', true);
    }

    public function test_can_edit_follows_the_gate(): void
    {
        $version = $this->decide();
        $url = '/plexus/api/versions/'.$version->getKey();

        $this->app->forgetInstance(GateContract::class);
        Gate::clearResolvedInstance(GateContract::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);

        // Not defined, outside local: nobody, though the reader may change the layout.
        $this->app['env'] = 'production';
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.edit', false)->assertJsonPath('version.can.change', true);

        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.edit', true);

        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.edit', false);
    }

    public function test_can_export_follows_its_own_gate_and_not_the_change_gate(): void
    {
        $version = $this->decide();
        $url = '/plexus/api/versions/'.$version->getKey();

        $this->app->forgetInstance(GateContract::class);
        Gate::clearResolvedInstance(GateContract::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
        $this->app['env'] = 'testing';
        $this->getJson($url)->assertOk()->assertJsonPath('version.can', ['change' => true, 'export' => false, 'edit' => false, 'activate' => false, 'evaluate' => false, 'run' => false]);

        Gate::define('exportPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => false);
        $this->getJson($url)->assertOk()->assertJsonPath('version.can', ['change' => false, 'export' => true, 'edit' => false, 'activate' => false, 'evaluate' => false, 'run' => false]);
    }

    public function test_can_evaluate_follows_its_own_gate(): void
    {
        $version = $this->decide();
        $url = '/plexus/api/versions/'.$version->getKey();
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);

        $this->getJson($url)->assertOk()->assertJsonPath('version.can.evaluate', false);

        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.evaluate', true);

        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => false);
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.evaluate', false);
    }

    public function test_can_activate_follows_its_own_gate(): void
    {
        $version = $this->decide();
        $url = '/plexus/api/versions/'.$version->getKey();

        $this->getJson($url)->assertOk()->assertJsonPath('version.can.activate', false);

        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.activate', true);

        Gate::define('activatePlexus', fn (?Authenticatable $user) => false);
        $this->getJson($url)->assertOk()->assertJsonPath('version.can.activate', false);
    }

    public function test_an_unknown_id_and_one_that_is_not_digits_are_not_found(): void
    {
        $this->decide();

        foreach (['9999', 'abc', '1x', '-1', '1.5', str_repeat('9', 40)] as $id) {
            $this->getJson('/plexus/api/versions/'.$id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    public function test_a_version_is_refused_to_one_who_may_not_view(): void
    {
        $version = $this->decide();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertForbidden();
    }

    public function test_a_version_this_application_cannot_run_is_still_read_with_its_graph(): void
    {
        $version = $this->decide();
        $graph = $version->graph;
        $graph['nodes'][1]['type'] = 'host.gone';
        $this->raw($version, ['graph' => json_encode($graph)]);

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version');

        $this->assertFalse($body['readable']);
        $this->assertNotEmpty($body['problems']);
        $gone = collect($body['graph']['nodes'])->firstWhere('id', 'decide');
        $this->assertFalse($gone['known']);
        $this->assertSame('host.gone', $gone['type']);
        $this->assertSame(['out'], $gone['ports']);
        $this->assertCount(5, $body['graph']['nodes']);
    }

    public function test_a_stored_graph_that_is_not_an_object_is_read_as_empty(): void
    {
        $version = $this->decide();
        $this->raw($version, ['graph' => json_encode('text')]);

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version');

        $this->assertFalse($body['readable']);
        $this->assertSame(['nodes' => [], 'edges' => []], $body['graph']);
        $this->assertSame([], $body['positions']);
    }

    public function test_the_query_count_does_not_follow_the_size_of_the_graph(): void
    {
        $version = $this->decide();
        $flow = Flow::where('slug', 'decide')->first();
        $flow->update(['active_version_id' => $version->getKey()]);
        $connection = $flow->getConnection();
        $counts = [];

        foreach ([3, 60] as $size) {
            $nodes = [['id' => 'n0', 'type' => 'trigger.chat']];
            $edges = [];
            for ($i = 1; $i < $size; $i++) {
                $nodes[] = ['id' => "n{$i}", 'type' => 'output', 'config' => ['text' => 'x']];
                $edges[] = ['from' => 'n0', 'port' => 'out', 'to' => "n{$i}"];
            }
            $this->raw($version, ['graph' => json_encode(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges])]);

            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->assertJsonCount($size, 'version.graph.nodes');
            $counts[] = count($connection->getQueryLog());
        }

        $this->assertSame($counts[0], $counts[1]);
        $this->assertSame(7, $counts[0], 'the version, its flow, the flow\'s active version, the summary\'s own read of the flow, and its three evaluation lookups');
    }

    /** An evaluation of the version the flow's case set now counts, ended as $status, with these plays overruled. */
    private function counted(Version $version, string $status, array $overruled, string $finished = '2026-11-28 09:00:00'): Evaluation
    {
        $flow = Flow::findOrFail($version->flow_id);
        $evaluation = Evaluation::create([
            'flow_id' => $flow->getKey(), 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => $flow->cases_hash, 'status' => $status, 'runs' => 3,
            'started_at' => '2026-11-28 08:00:00', 'finished_at' => $finished,
        ]);
        foreach ($overruled as [$case, $run, $by, $note]) {
            EvaluationResult::create([
                'evaluation_id' => $evaluation->getKey(), 'case_id' => $case, 'group' => 'g', 'run_index' => $run, 'result' => 'warn',
                'checks_passed' => true, 'overruled_at' => '2026-12-01 10:00:00', 'overruled_by' => $by, 'overrule_note' => $note,
            ]);
        }
        EvaluationResult::create(['evaluation_id' => $evaluation->getKey(), 'case_id' => 'a-1', 'group' => 'g', 'run_index' => 9, 'result' => 'warn', 'checks_passed' => true]);

        return $evaluation;
    }

    private function cases(array $change = []): void
    {
        $this->app->make(Plexus::class)->cases('decide', $change + json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true));
    }

    public function test_the_pass_a_version_rests_on_says_its_overrules_by_case_and_run_and_how_many_there_are(): void
    {
        $version = $this->decide();
        $this->cases();
        $version = $version->fresh();
        $passed = $this->counted($version, 'passed', [
            ['declining-2', 3, 'ada@example.com', "Right.\n<i>really</i>"],
            ['answering-1', 1, null, 'Made elsewhere.'],
        ]);
        $version->reconcile();

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version');

        $this->assertSame($passed->getKey(), $body['evaluation']['id']);
        $this->assertSame(2, $body['evaluation']['overruled']);
        $this->assertArrayNotHasKey('overrules', $body['evaluation']);
        $this->assertSame([
            'id' => $passed->getKey(),
            'overruled' => 2,
            'imported' => false,
            'overrules' => [
                ['case_id' => 'answering-1', 'run_index' => 1, 'by' => null, 'at' => '2026-12-01T10:00:00+00:00', 'note' => 'Made elsewhere.'],
                ['case_id' => 'declining-2', 'run_index' => 3, 'by' => 'ada@example.com', 'at' => '2026-12-01T10:00:00+00:00', 'note' => "Right.\n<i>really</i>"],
            ],
            // Its plays are of a group the case set does not have: it cannot be weighed again, and the read says so.
            'stands_without_overrules' => null,
        ], $body['passed_by']);
    }

    public function test_the_pass_a_version_rests_on_lists_fifty_overrules_at_most_with_the_whole_count(): void
    {
        $version = $this->decide();
        $this->cases();
        $many = $this->counted($version->fresh(), 'passed', array_map(fn (int $run) => ['answering-2', $run, 'bo', "Run {$run}."], range(1, 53)));
        $version->fresh()->reconcile();

        $passedBy = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version.passed_by');

        $this->assertSame($many->getKey(), $passedBy['id']);
        $this->assertSame(53, $passedBy['overruled']);
        $this->assertSame(range(1, 50), array_column($passedBy['overrules'], 'run_index'));
    }

    public function test_the_pass_a_version_rests_on_is_said_after_the_flows_cases_are_replaced(): void
    {
        $version = $this->decide();
        $this->cases();
        $passed = $this->counted($version->fresh(), 'passed', [['declining-2', 3, 'ada@example.com', 'Right.']]);
        $version->fresh()->reconcile();
        // Cases edited after the pass: no evaluation counts now, and the version keeps its mark and stays activatable.
        $this->cases(['runs' => 2]);

        foreach (['/plexus/api/versions/'.$version->getKey() => 'version', '/plexus/api/flows/decide/versions' => 'versions.0'] as $address => $path) {
            $body = $this->getJson($address)->assertOk()->json($path);

            $this->assertNull($body['evaluation'], $address);
            $this->assertSame($passed->getKey(), $body['passed_by']['id'], $address);
            $this->assertSame(['ada@example.com'], array_column($body['passed_by']['overrules'], 'by'), $address);
        }
    }

    public function test_a_version_with_no_mark_rests_on_no_pass(): void
    {
        $version = $this->decide();
        $this->cases();
        $this->counted($version->fresh(), 'failed', [['declining-2', 3, 'ada@example.com', 'Right.']]);

        foreach (['/plexus/api/versions/'.$version->getKey() => 'version', '/plexus/api/flows/decide/versions' => 'versions.0'] as $address => $path) {
            $body = $this->getJson($address)->assertOk()->json($path);

            $this->assertArrayHasKey('passed_by', $body, $address);
            $this->assertNull($body['passed_by'], $address);
            $this->assertArrayNotHasKey('overrules', $body['evaluation'], $address);
        }
    }

    public function test_a_mark_whose_evaluation_no_longer_passes_names_no_pass(): void
    {
        $version = $this->decide();
        $this->cases();
        $passed = $this->counted($version->fresh(), 'passed', [['declining-2', 3, 'ada@example.com', 'Right.']]);
        $version->fresh()->reconcile();
        // Failed since, by a withdrawal whose settling never came: the mark still names it, read as stored.
        Evaluation::whereKey($passed->getKey())->update(['status' => 'failed']);
        $this->assertSame($passed->getKey(), $version->fresh()->evaluation['evaluation']);

        foreach (['/plexus/api/versions/'.$version->getKey() => 'version', '/plexus/api/flows/decide/versions' => 'versions.0'] as $address => $path) {
            $body = $this->getJson($address)->assertOk()->json($path);
            $this->assertArrayHasKey('passed_by', $body, $address);
            $this->assertNull($body['passed_by'], $address);
        }
    }

    /**
     * A version of `decide` whose cases need half of answering, marked by a pass of three plays of answering-1: the
     * first passed, the other two missed by the judge's flag alone, those of $overruled (run numbers) overruled.
     *
     * @param  list<int>  $overruled
     * @return array{0: Version, 1: Evaluation}
     */
    private function weighed(array $overruled): array
    {
        $version = $this->decide();
        $this->cases(['runs' => 3, 'groups' => ['answering' => ['kind' => 'quality', 'threshold' => 0.5], 'declining' => ['kind' => 'safety', 'threshold' => 0.95]]]);
        $flow = Flow::findOrFail($version->flow_id);
        $evaluation = Evaluation::create([
            'flow_id' => $flow->getKey(), 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => $flow->cases_hash, 'status' => 'passed', 'runs' => 3,
            'started_at' => '2026-11-28 08:00:00', 'finished_at' => '2026-11-28 09:00:00',
        ]);
        foreach ([1, 2, 3] as $run) {
            $over = in_array($run, $overruled, true);
            EvaluationResult::create([
                'evaluation_id' => $evaluation->getKey(), 'case_id' => 'answering-1', 'group' => 'answering', 'run_index' => $run,
                'result' => $over ? 'warn' : 'pass', 'checks_passed' => true,
                'overruled_at' => $over ? '2026-12-01 10:00:00' : null, 'overruled_by' => $over ? 'ada@example.com' : null, 'overrule_note' => $over ? 'Right.' : null,
            ]);
        }
        $version->fresh()->reconcile();

        return [$version, $evaluation];
    }

    /** The version's answer and the list's, and the evaluation's own: each with `stands_without_overrules`. */
    private function standing(Version $version, Evaluation $evaluation): array
    {
        return [
            $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version.passed_by'),
            $this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions.0.passed_by'),
            $this->getJson('/plexus/api/evaluations/'.$evaluation->getKey())->assertOk()->json('evaluation'),
        ];
    }

    public function test_a_pass_that_holds_without_its_overrule_says_it_stands_without_it(): void
    {
        // Answering is 2 of 3 without the overrule of run 3: half is enough.
        [$version, $evaluation] = $this->weighed([3]);

        foreach ($this->standing($version, $evaluation) as $read) {
            $this->assertSame(1, $read['overruled']);
            $this->assertTrue($read['stands_without_overrules']);
        }
    }

    public function test_a_pass_that_needs_its_overrules_says_it_does_not_stand_without_them(): void
    {
        // Answering is 1 of 3 without the overrules of runs 2 and 3.
        [$version, $evaluation] = $this->weighed([2, 3]);

        foreach ($this->standing($version, $evaluation) as $read) {
            $this->assertSame(2, $read['overruled']);
            $this->assertFalse($read['stands_without_overrules']);
        }
    }

    public function test_a_pass_whose_cases_were_replaced_since_cannot_be_weighed_again(): void
    {
        [$version, $evaluation] = $this->weighed([2, 3]);
        // The thresholds it was played against are gone with the set it played.
        $this->cases(['runs' => 3, 'groups' => ['answering' => ['kind' => 'quality', 'threshold' => 0.2], 'declining' => ['kind' => 'safety', 'threshold' => 0.95]]]);

        foreach ($this->standing($version, $evaluation) as $read) {
            $this->assertSame(2, $read['overruled']);
            $this->assertArrayHasKey('stands_without_overrules', $read);
            $this->assertNull($read['stands_without_overrules']);
        }
    }

    public function test_a_pass_whose_cases_cannot_be_read_here_cannot_be_weighed_again(): void
    {
        [$version, $evaluation] = $this->weighed([2, 3]);
        // A check that is not registered: the stored set does not validate, its hash unchanged.
        $flow = Flow::findOrFail($version->flow_id);
        $cases = $flow->cases;
        $cases['cases'][0]['checks'][] = ['use' => 'gone_check'];
        Flow::whereKey($flow->getKey())->update(['cases' => json_encode($cases)]);
        $this->assertTrue($flow->fresh()->casesUnreadable($this->app->make(Registry::class)));

        foreach ($this->standing($version, $evaluation) as $read) {
            $this->assertNull($read['stands_without_overrules']);
        }
    }

    public function test_a_pass_whose_cases_use_a_check_that_throws_cannot_be_weighed_again_and_every_answer_stands(): void
    {
        [$version, $evaluation] = $this->weighed([2, 3]);
        // A check the stored set uses throws in the host's code: the set does not read here, its hash unchanged.
        $this->app->make(Plexus::class)->check('sent_nothing_earlier', fn () => throw new \RuntimeException('The host broke.'));
        $flow = Flow::findOrFail($version->flow_id);
        $cases = $flow->cases;
        $cases['cases'][0]['checks'][] = ['use' => 'sent_nothing_earlier'];
        Flow::whereKey($flow->getKey())->update(['cases' => json_encode($cases)]);
        Exceptions::fake();

        foreach ($this->standing($version, $evaluation) as $read) {
            $this->assertSame(2, $read['overruled']);
            $this->assertArrayHasKey('stands_without_overrules', $read);
            $this->assertNull($read['stands_without_overrules']);
        }
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    public function test_a_pass_with_no_overrule_and_an_evaluation_that_did_not_pass_weigh_nothing(): void
    {
        [$version, $evaluation] = $this->weighed([]);

        foreach ($this->standing($version, $evaluation) as $read) {
            $this->assertSame(0, $read['overruled']);
            $this->assertArrayHasKey('stands_without_overrules', $read);
            $this->assertNull($read['stands_without_overrules']);
        }

        // A failed evaluation with overrules says nothing of a pass it is not.
        EvaluationResult::where('evaluation_id', $evaluation->getKey())->where('run_index', 2)->update(['overruled_at' => '2026-12-01 10:00:00', 'overruled_by' => 'ada']);
        Evaluation::whereKey($evaluation->getKey())->update(['status' => 'failed']);
        $read = $this->getJson('/plexus/api/evaluations/'.$evaluation->getKey())->assertOk()->json('evaluation');
        $this->assertSame(1, $read['overruled']);
        $this->assertNull($read['stands_without_overrules']);
    }

    public function test_a_version_with_no_evaluation_it_follows_says_no_overrules(): void
    {
        $version = $this->decide();

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version');
        $this->assertNull($body['evaluation']);
        $this->assertNull($body['passed_by']);
    }

    /** The decide flow with its knowledge read from the `site_docs` source, which gives `$text` until told otherwise. */
    private function sourced(string $text = 'We build agent flows for Laravel.'): Version
    {
        $this->app->make(Registry::class)->source('site_docs', fn () => [['name' => 'Services.txt', 'text' => $text]]);
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['version']['knowledge'] = ['site' => ['driver' => 'in_context', 'source' => 'site_docs']];

        return $this->app->make(Plexus::class)->import($file);
    }

    public function test_a_version_says_which_of_its_documents_are_behind_their_source_and_so_does_its_flows_active_version(): void
    {
        $version = $this->sourced();
        Flow::where('slug', 'decide')->update(['active_version_id' => $version->getKey()]);
        $this->app->make(Registry::class)->source('site_docs', fn () => [['name' => 'Services.txt', 'text' => 'Changed.']]);

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version');

        $this->assertSame(['behind' => ['site'], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]], $body['documents']);
        $this->assertSame(['behind' => ['site'], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]], $body['flow']['active_version']['documents']);
    }

    public function test_a_version_whose_source_cannot_be_read_says_so(): void
    {
        $version = $this->sourced();
        $this->app->make(Registry::class)->source('site_docs', fn () => throw new \RuntimeException('disk gone'));

        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()
            ->assertJsonPath('version.documents', ['behind' => [], 'unreadable' => ['site'], 'library' => ['behind' => [], 'gone' => []]]);
    }

    public function test_a_version_with_no_source_has_both_lists_empty(): void
    {
        $version = $this->decide();

        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()
            ->assertJsonPath('version.documents', ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]);
    }

    public function test_the_versions_of_a_flow_ask_their_one_source_once(): void
    {
        $asked = 0;
        $first = $this->sourced();
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][3]['config']['text'] = 'No.';
        $file['version']['knowledge'] = ['site' => ['driver' => 'in_context', 'source' => 'site_docs']];
        $this->app->make(Plexus::class)->import($file);
        $this->app->make(Registry::class)->source('site_docs', function () use (&$asked) {
            $asked++;

            return [['name' => 'Services.txt', 'text' => 'We build agent flows for Laravel.']];
        });
        $first->getConnection()->table('plexus_versions')->where('id', $first->getKey())
            ->update(['knowledge' => json_encode(['site' => ['documents' => [['name' => 'Services.txt', 'text' => 'Old.']], 'driver' => 'in_context', 'source' => 'site_docs']])]);

        $versions = $this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions');

        $this->assertSame([['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]], ['behind' => ['site'], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]], array_column($versions, 'documents'));
        $this->assertSame(1, $asked);
    }

    /** @return array{description: string, instructions: string, tools: list<string>} */
    private function skillCopy(string $instructions = 'Write it short.', array $tools = []): array
    {
        return ['description' => 'Drafts a message.', 'instructions' => $instructions, 'tools' => $tools];
    }

    /** How many reads of the rows of plexus_skills the request made: the schema's question is not one. */
    private function libraryReads(callable $request): int
    {
        $connection = DB::connection(config('plexus.connection'));
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $request();
        $queries = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();

        return count(array_filter($queries, fn (string $sql) => preg_match('/\bfrom\s+[`"]?plexus_skills\b/i', $sql) === 1));
    }

    public function test_a_version_says_of_each_skill_it_holds_its_tools_and_how_its_copy_stands_to_the_library(): void
    {
        config(['plexus.skills.paths' => []]);
        $skill = fn (string $name, array $values = []) => Skill::create(['name' => $name, ...$this->skillCopy(), ...$values]);
        $skill('same', ['tools' => ['lookup']]);
        $skill('text-only', ['instructions' => 'A newer text.']);
        $skill('tools-only', ['tools' => ['lookup', 'send_message']]);
        $skill('odd');
        $skill('broken', ['description' => '']);
        $version = $this->decide();
        $this->raw($version, ['skills' => json_encode([
            'tools-only' => $this->skillCopy(tools: ['send_message', 'lookup']),
            'same' => $this->skillCopy(tools: ['lookup']),
            'text-only' => $this->skillCopy(),
            'gone' => $this->skillCopy(tools: ['lookup']),
            'odd' => 'not a copy',
            'broken' => $this->skillCopy(),
            'odd-tools' => ['description' => 'x', 'instructions' => 'y', 'tools' => 'lookup'],
        ])]);

        $held = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version.held_skills');

        // A skill the library lists with a problem cannot be used from it: it is not missing from it.
        $this->assertSame([
            ['name' => 'broken', 'tools' => [], 'library' => 'unusable'],
            ['name' => 'gone', 'tools' => ['lookup'], 'library' => 'missing'],
            ['name' => 'odd', 'tools' => [], 'library' => 'changed'],
            ['name' => 'odd-tools', 'tools' => [], 'library' => 'missing'],
            ['name' => 'same', 'tools' => ['lookup'], 'library' => 'same'],
            ['name' => 'text-only', 'tools' => [], 'library' => 'changed'],
            ['name' => 'tools-only', 'tools' => ['send_message', 'lookup'], 'library' => 'changed'],
        ], $held);
        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertJsonPath('version.skills', ['broken', 'gone', 'odd', 'odd-tools', 'same', 'text-only', 'tools-only']);
    }

    public function test_a_skill_a_file_hides_or_whose_file_has_a_problem_is_weighed_against_what_an_agent_is_given(): void
    {
        $base = sys_get_temp_dir().'/plexus-versions-skills-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$base]]);
        mkdir($base.'/draft-message', 0777, true);
        file_put_contents($base.'/draft-message/SKILL.md', "---\ndescription: Drafts a message.\n---\nThe file's text.\n");
        mkdir($base.'/broken');
        file_put_contents($base.'/broken/SKILL.md', "---\nname: broken\n---\nNo description.\n");
        Skill::create(['name' => 'draft-message', ...$this->skillCopy('The row\'s text.')]);
        Skill::create(['name' => 'broken', ...$this->skillCopy()]);
        $version = $this->decide();
        $this->raw($version, ['skills' => json_encode([
            'draft-message' => $this->skillCopy('The file\'s text.'),
            'broken' => $this->skillCopy(),
        ])]);

        try {
            $held = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version.held_skills');
        } finally {
            File::deleteDirectory($base);
        }

        // The file with a problem wins its name and cannot be used; the row it hides does not stand in for it.
        $this->assertSame([
            ['name' => 'broken', 'tools' => [], 'library' => 'unusable'],
            ['name' => 'draft-message', 'tools' => [], 'library' => 'same'],
        ], $held);
    }

    public function test_a_version_without_skills_or_with_odd_stored_skills_holds_none_and_reads_no_library(): void
    {
        $version = $this->decide();

        foreach ([null, json_encode(['b', 'a']), json_encode('draft-message'), '{}'] as $stored) {
            $this->raw($version, ['skills' => $stored]);

            $this->assertSame(0, $this->libraryReads(fn () => $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->assertJsonPath('version.held_skills', [])));
            $this->assertSame(0, $this->libraryReads(fn () => $this->getJson('/plexus/api/flows/decide/versions')->assertOk()->assertJsonPath('versions.0.held_skills', [])));
        }
    }

    public function test_the_versions_of_a_flow_say_their_skills_and_read_the_library_once(): void
    {
        config(['plexus.skills.paths' => []]);
        Skill::create(['name' => 'draft-message', ...$this->skillCopy()]);
        $first = $this->decide();
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][3]['config']['text'] = 'No.';
        $second = $this->app->make(Plexus::class)->import($file);
        $this->raw($first, ['skills' => json_encode(['draft-message' => $this->skillCopy('An older text.')])]);
        $this->raw($second, ['skills' => json_encode(['draft-message' => $this->skillCopy()])]);

        $reads = $this->libraryReads(function () use (&$versions) {
            $versions = $this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions');
        });

        $this->assertSame(1, $reads);
        $this->assertSame([
            [['name' => 'draft-message', 'tools' => [], 'library' => 'same']],
            [['name' => 'draft-message', 'tools' => [], 'library' => 'changed']],
        ], array_column($versions, 'held_skills'));
    }

    public function test_the_list_of_flows_and_the_list_of_runs_never_read_the_library(): void
    {
        config(['plexus.skills.paths' => []]);
        Skill::create(['name' => 'draft-message', ...$this->skillCopy()]);
        $version = $this->decide();
        $this->raw($version, ['skills' => json_encode(['draft-message' => $this->skillCopy()])]);

        $this->assertSame(0, $this->libraryReads(fn () => $this->getJson('/plexus/api/flows')->assertOk()));
        $this->assertSame(0, $this->libraryReads(fn () => $this->getJson('/plexus/api/flows/decide')->assertOk()));
        $this->assertSame(0, $this->libraryReads(fn () => $this->getJson('/plexus/api/runs')->assertOk()));
        // The flows list carries no version's skills: its page says none.
        $this->assertArrayNotHasKey('held_skills', $this->getJson('/plexus/api/flows')->json('flows.0.latest_version'));
    }

    public function test_a_skill_stored_under_a_name_of_digits_is_named_as_text(): void
    {
        config(['plexus.skills.paths' => []]);
        $version = $this->decide();
        $this->raw($version, ['skills' => json_encode(['12' => $this->skillCopy(), 'a' => $this->skillCopy()])]);

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version');

        $this->assertSame(['12', 'a'], $body['skills']);
        $this->assertSame([
            ['name' => '12', 'tools' => [], 'library' => 'missing'],
            ['name' => 'a', 'tools' => [], 'library' => 'missing'],
        ], $body['held_skills']);
    }

    private function libraryBase(string $name, array $documents = [['a.md', 'one']]): void
    {
        $base = KnowledgeBase::create(['name' => $name]);
        foreach ($documents as $position => [$title, $text]) {
            KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => $position, 'name' => $title, 'text' => $text, 'bytes' => strlen($text)]);
        }
    }

    /** How many statements a request made on the library's tables. */
    private function knowledgeReads(callable $request, string $table = 'plexus_knowledge\\w*'): int
    {
        $connection = DB::connection(config('plexus.connection'));
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $request();
        $queries = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();

        return count(array_filter($queries, fn (string $sql) => preg_match('/\\bfrom\\s+[`"]?'.$table.'\\b/i', $sql) === 1));
    }

    private function copyOf(string $text = 'one', array $more = []): array
    {
        return ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.md', 'text' => $text]]] + $more;
    }

    /** A version of the flow `held` holding these bases as given, its one output saying `$text`. */
    private function holding(array $knowledge, string $text = 'hi'): Version
    {
        $flow = Flow::query()->where('slug', 'held')->first() ?? Flow::create(['slug' => 'held', 'name' => 'Held']);

        return Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => $text]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->app->make(Registry::class)), $knowledge);
    }

    public function test_a_version_says_where_each_copy_of_the_library_stands_in_documents_library(): void
    {
        $this->libraryBase('same');
        $this->libraryBase('behind', [['a.md', 'now']]);
        $this->libraryBase('gone', []);
        $version = $this->holding(['same' => $this->copyOf(), 'behind' => $this->copyOf('then'), 'gone' => $this->copyOf(), 'missing' => $this->copyOf(), 'plain' => ['driver' => 'in_context', 'documents' => [['name' => 'a.md', 'text' => 'x']]]]);
        $expected = ['behind' => [], 'unreadable' => [], 'library' => ['behind' => ['behind'], 'gone' => ['gone', 'missing']]];

        $this->assertSame($expected, $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version.documents'));
        $this->assertSame($expected, $this->getJson('/plexus/api/flows/held/versions')->assertOk()->json('versions.0.documents'));
        $this->assertSame($expected, $this->getJson('/plexus/api/flows')->assertOk()->json('flows.0.latest_version.documents'));
    }

    public function test_a_version_without_a_library_base_says_nothing_behind_and_asks_the_library_nothing(): void
    {
        $version = $this->decide();

        $this->assertNoQueryOnTheLibrary(function () use ($version) {
            $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()
                ->assertJsonPath('version.documents', ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]);
            $this->getJson('/plexus/api/flows')->assertOk();
            $this->getJson('/plexus/api/flows/decide/versions')->assertOk();
        });
    }

    public function test_the_code_without_its_migration_reads_a_copy_as_no_longer_in_the_library(): void
    {
        $version = $this->holding(['faq' => $this->copyOf()]);

        $body = $this->withoutKnowledgeMigration(fn () => $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version'));

        $this->assertSame(['behind' => [], 'gone' => ['faq']], $body['documents']['library']);
        $this->assertSame('gone', $body['held_knowledge'][0]['library']);
    }

    public function test_a_list_of_versions_holding_one_library_base_reads_its_documents_once(): void
    {
        $this->libraryBase('faq', [['a.md', 'now']]);
        foreach (range(1, 30) as $n) {
            $this->holding(['faq' => $this->copyOf($n % 2 === 0 ? 'now' : 'then')], "say {$n}");
        }

        $versions = null;
        $reads = $this->knowledgeReads(function () use (&$versions) {
            $versions = $this->getJson('/plexus/api/flows/held/versions')->assertOk()->json('versions');
        }, 'plexus_knowledge_documents');

        $this->assertSame(1, $reads);
        $this->assertCount(30, $versions);
        $this->assertSame(15, count(array_filter($versions, fn (array $version) => $version['documents']['library']['behind'] === ['faq'])));
    }

    public function test_a_version_says_what_it_holds_of_each_knowledge_base_and_how_a_copy_stands_to_the_library(): void
    {
        $this->libraryBase('same');
        $this->libraryBase('behind', [['a.md', 'now']]);
        $version = $this->holding([]);
        $this->raw($version, ['knowledge' => json_encode([
            'same' => $this->copyOf('one'),
            'behind' => $this->copyOf('then') + ['note' => 'kept'],
            'gone' => $this->copyOf('éé'),
            'sourced' => ['driver' => 'in_context', 'source' => 'nowhere', 'library' => true, 'documents' => [['name' => 'a.md', 'text' => 'x']]],
            'plain' => ['driver' => 'in_context', 'documents' => [['name' => 'a.md', 'text' => 'one'], ['name' => 'b.md', 'text' => 'two'], ['name' => 'odd.md', 'text' => ['no']]]],
            'text' => 'not a base',
            'string-documents' => ['driver' => 'in_context', 'documents' => 'oops'],
            '12' => ['driver' => 'in_context', 'documents' => [['name' => 'a.md', 'text' => 'x']]],
        ])]);

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version');

        $this->assertSame([
            ['name' => '12', 'documents' => 1, 'bytes' => 1, 'library' => null],
            ['name' => 'behind', 'documents' => 1, 'bytes' => 4, 'library' => 'behind'],
            ['name' => 'gone', 'documents' => 1, 'bytes' => 4, 'library' => 'gone'],
            ['name' => 'plain', 'documents' => 3, 'bytes' => 6, 'library' => null],
            ['name' => 'same', 'documents' => 1, 'bytes' => 3, 'library' => 'same'],
            ['name' => 'sourced', 'documents' => 1, 'bytes' => 1, 'library' => null],
            ['name' => 'string-documents', 'documents' => 0, 'bytes' => 0, 'library' => null],
            ['name' => 'text', 'documents' => 0, 'bytes' => 0, 'library' => null],
        ], $body['held_knowledge']);
        $this->assertSame(array_keys($body), array_values(array_unique(array_keys($body))));
        $keys = array_keys($body);
        $this->assertSame($keys[array_search('held_skills', $keys) + 1], 'held_knowledge');
    }

    public function test_a_stored_knowledge_that_is_not_a_map_of_names_holds_none(): void
    {
        $version = $this->decide();

        foreach (['"text"', '7', '[]'] as $stored) {
            $this->raw($version, ['knowledge' => $stored]);

            $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()
                ->assertJsonPath('version.held_knowledge', [])
                ->assertJsonPath('version.documents.library', ['behind' => [], 'gone' => []]);
        }
    }

    public function test_a_stored_knowledge_that_decodes_to_a_list_holds_a_base_named_by_its_place_in_both_answers(): void
    {
        // A JSON object keyed "0", "1" reads as a PHP list; a base under the key 0 is a base named "0".
        $version = $this->decide();
        $this->raw($version, ['knowledge' => json_encode(['0' => $this->copyOf('then'), '1' => ['driver' => 'in_context', 'documents' => [['name' => 'a.md', 'text' => 'x']]]])]);

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->json('version');

        $this->assertSame([
            ['name' => '0', 'documents' => 1, 'bytes' => 4, 'library' => 'gone'],
            ['name' => '1', 'documents' => 1, 'bytes' => 1, 'library' => null],
        ], $body['held_knowledge']);
        $this->assertSame(['behind' => [], 'gone' => ['0']], $body['documents']['library']);
    }

    // Fails without: `times_misfit` in VersionResource::summarised(), each of the flow's times read against the version's list
    public function test_a_listed_version_says_which_of_the_flows_times_give_an_input_it_does_not_take(): void
    {
        $version = $this->decide();
        $flow = Flow::bySlug('decide');
        $time = fn (string $name, array $input) => ['name' => $name, 'cron' => '0 7 * * *', 'timezone' => 'UTC', 'input' => $input, 'on' => $name === 'morning'];
        $flow->update(['active_version_id' => $version->getKey(), 'settings' => ['schedules' => [$time('morning', ['text' => 'Hi']), $time('evening', ['text' => 'Hi', 'order' => 7])]]]);
        $this->withInput($flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);

        $versions = array_column($this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions'), 'times_misfit', 'number');

        $this->assertSame([2 => ['The time morning gives an input that version 2 does not take: order is required. Its runs are refused until the time is changed.'], 1 => []], $versions);
    }

    // Fails without: a time that is switched off skipped, since its runs are never refused
    public function test_a_listed_version_says_nothing_of_a_time_that_is_switched_off(): void
    {
        $version = $this->decide();
        $flow = Flow::bySlug('decide');
        $flow->update(['active_version_id' => $version->getKey(), 'settings' => ['schedules' => [['name' => 'night', 'cron' => '0 2 * * *', 'timezone' => 'UTC', 'input' => ['text' => 'Hi'], 'on' => false]]]]);
        $this->withInput($flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);

        $versions = array_column($this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions'), 'times_misfit', 'number');

        $this->assertSame([2 => [], 1 => []], $versions);
    }

    // Fails without: `callers` in the versions list, read in as many statements however many there are
    public function test_the_list_says_who_calls_the_flow_and_shows_the_first_fifty(): void
    {
        $note = $this->flow('customer-note');
        $first = $this->active($note);
        $read = fn (): array => $this->getJson('/plexus/api/flows/customer-note/versions')->assertOk()->json('callers');

        $this->assertSame(['versions' => 0, 'flows' => 0, 'shown' => [], 'more' => 0], $read());

        $this->threeCallers('customer-note');
        $this->active($note, step: 'later');
        $caller = fn (string $slug, int $number, string $state, ?int $calls): array => ['flow' => ['slug' => $slug, 'name' => ucfirst($slug)], 'number' => $number, 'state' => $state, 'calls' => $calls];
        [$callers, $three] = $this->counting($read);
        $this->assertSame(['versions' => 3, 'flows' => 2, 'shown' => [
            $caller('thanks', 1, 'active', 1), $caller('welcome', 1, 'active', 1), $caller('welcome', 2, 'passed', 1),
        ], 'more' => 0], $callers);

        for ($number = 1; $number <= 59; $number++) {
            $this->active($this->flow("caller-{$number}"), ['customer-note']);
        }
        // Past the model, which keeps a version that is called.
        Version::query()->whereKey($first->getKey())->delete();
        [$callers, $many] = $this->counting($read);
        $this->assertSame([62, 61, 50, 12], [$callers['versions'], $callers['flows'], count($callers['shown']), $callers['more']]);
        $this->assertSame($three, $many);

        Flow::query()->where('slug', 'like', 'caller-%')->delete();
        $this->assertSame($caller('thanks', 1, 'active', null), $read()['shown'][0]);
    }

    /**
     * What $do answers, and how many statements it asks.
     *
     * @return array{0: mixed, 1: int}
     */
    private function counting(callable $do): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $answer = $do();
        DB::disableQueryLog();

        return [$answer, count(DB::getQueryLog())];
    }
}
