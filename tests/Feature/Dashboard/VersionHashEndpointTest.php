<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Every answer that names a version for a page to show carries its hash, after its number, and the keys it had. */
class VersionHashEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Version $one;

    private Version $two;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        $this->one = $this->version('decide', 'First');
        $this->two = $this->version('decide', 'Second');
        Flow::where('slug', 'decide')->sole()->update(['active_version_id' => $this->one->getKey()]);
        foreach ([$this->one, $this->two] as $version) {
            $this->addRun($version);
            $this->evaluate($version);
        }
    }

    private function version(string $slug, string $instructions): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow']['slug'] = $slug;
        $file['version']['graph']['nodes'][1]['config']['instructions'] = $instructions;

        return $this->app->make(Plexus::class)->import($file);
    }

    private function addRun(Version $version): Run
    {
        return Run::create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual',
            'status' => 'done', 'input' => ['text' => 'Hello'], 'started_at' => '2026-11-28 08:00:00',
        ]);
    }

    private function evaluate(Version $version, string $status = 'passed'): Evaluation
    {
        return Evaluation::create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => str_repeat('c', 64), 'status' => $status, 'runs' => 3,
            'started_at' => '2026-11-28 08:00:00', 'finished_at' => '2026-11-28 09:00:00',
        ]);
    }

    /** @return array{id: int, number: int, hash: string} */
    private function named(Version $version): array
    {
        return ['id' => $version->getKey(), 'number' => $version->number, 'hash' => $version->hash];
    }

    public function test_the_flows_list_names_its_versions_with_their_hashes(): void
    {
        $flows = $this->getJson('/plexus/api/flows')->assertOk()->json('flows');
        $decide = $flows[0];

        $this->assertSame(['id', 'number', 'hash', 'evaluation', 'documents'], array_keys($decide['active_version']));
        $this->assertSame($this->one->hash, $decide['active_version']['hash']);
        $this->assertSame($this->two->hash, $decide['latest_version']['hash']);
        $this->assertSame($this->two->hash, $decide['latest_version']['evaluation']['version']['hash']);
        $this->assertSame($this->named($this->two), $decide['latest_version']['evaluation']['version']);
    }

    public function test_a_flow_whose_newest_version_is_not_evaluated_names_the_last_evaluated_one_with_its_hash_in_the_evaluation(): void
    {
        $one = $this->version('other', 'First');
        $this->evaluate($one);
        $two = $this->version('other', 'Second');

        $flow = collect($this->getJson('/plexus/api/flows')->assertOk()->json('flows'))->firstWhere('slug', 'other');

        $this->assertSame($two->number, $flow['latest_version']['number']);
        $this->assertSame(['id' => $one->getKey(), 'number' => 1], $flow['last_evaluated']['version']);
        $this->assertSame($this->named($one), $flow['last_evaluated']['evaluation']['version']);
    }

    public function test_a_flows_answer_names_its_active_version_with_its_hash(): void
    {
        $flow = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('flow');

        $this->assertSame(['id', 'number', 'hash', 'evaluation', 'documents'], array_keys($flow['active_version']));
        $this->assertSame($this->one->hash, $flow['active_version']['hash']);
    }

    public function test_the_versions_list_names_each_version_and_its_evaluation_with_the_hash(): void
    {
        $body = $this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json();

        foreach ($body['versions'] as $listed) {
            $version = Version::findOrFail($listed['id']);
            $this->assertSame($version->hash, $listed['hash']);
            $this->assertSame($this->named($version), $listed['evaluation']['version']);
        }
    }

    public function test_a_version_and_its_activation_name_the_active_version_with_its_hash(): void
    {
        $shown = $this->getJson("/plexus/api/versions/{$this->two->getKey()}")->assertOk()->json('version');
        $this->assertSame(['id', 'number', 'hash', 'evaluation', 'documents'], array_keys($shown['flow']['active_version']));
        $this->assertSame($this->one->hash, $shown['flow']['active_version']['hash']);

        // A version that calls no model is activated without an evaluation.
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $plain = Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hello']]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->app->make(Registry::class)));
        $activated = $this->postJson("/plexus/api/versions/{$plain->getKey()}/activate")->assertOk()->json();

        $this->assertSame($plain->hash, $activated['flow']['active_version']['hash']);
        $this->assertSame(['id', 'number', 'hash', 'evaluation', 'documents'], array_keys($activated['flow']['active_version']));
    }

    public function test_a_comparison_names_both_versions_with_their_hashes(): void
    {
        $comparison = $this->getJson("/plexus/api/versions/{$this->two->getKey()}/compare/{$this->one->getKey()}")->assertOk()->json('comparison');

        $this->assertSame($this->named($this->one), $comparison['from']);
        $this->assertSame($this->named($this->two), $comparison['to']);
        $this->assertSame(['id', 'number', 'hash'], array_keys($comparison['from']));
    }

    public function test_the_runs_name_their_version_with_its_hash(): void
    {
        $rows = $this->getJson('/plexus/api/runs')->assertOk()->json('runs');
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame($this->named(Version::findOrFail($row['version']['id'])), $row['version']);
        }

        $run = Run::query()->where('version_id', $this->two->getKey())->sole();
        $this->assertSame($this->named($this->two), $this->getJson("/plexus/api/runs/{$run->getKey()}")->assertOk()->json('run.version'));
    }

    public function test_the_evaluations_name_their_version_with_its_hash(): void
    {
        $rows = $this->getJson('/plexus/api/evaluations')->assertOk()->json('evaluations');
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame($this->named(Version::findOrFail($row['version']['id'])), $row['version']);
        }

        $evaluation = Evaluation::query()->where('version_id', $this->two->getKey())->sole();
        $this->assertSame($this->named($this->two), $this->getJson("/plexus/api/evaluations/{$evaluation->getKey()}")->assertOk()->json('evaluation.version'));
    }

    public function test_the_lists_still_ask_once_whatever_the_rows(): void
    {
        $connection = (new Run)->getConnection();
        $counts = [];
        // Asked of the schema once and remembered: not queries of the list.
        Run::countsFailedSteps();
        Wait::migrated();
        Halt::migrated();

        foreach ([1, 5] as $rows) {
            while (Run::count() < $rows + 2) {
                $this->addRun($this->one);
                $this->evaluate($this->one);
            }
            $row = [];
            foreach (['runs', 'evaluations'] as $list) {
                $connection->flushQueryLog();
                $connection->enableQueryLog();
                $this->getJson("/plexus/api/{$list}")->assertOk();
                $row[$list] = count($connection->getQueryLog());
            }
            $counts[] = $row;
        }

        $this->assertSame($counts[0], $counts[1]);
    }
}
