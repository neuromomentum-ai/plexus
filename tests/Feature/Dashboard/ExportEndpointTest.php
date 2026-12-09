<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;

class ExportEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WithoutForeignKeys;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('exportPlexus', fn (?Authenticatable $user) => true);
    }

    private function file(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
    }

    private function decide(?array $file = null): Version
    {
        return $this->app->make(Plexus::class)->import($file ?? $this->file());
    }

    private function raw(Version $version): array
    {
        return (array) $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->first();
    }

    private function storeCases(): void
    {
        $this->app->make(Plexus::class)->cases('decide', json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true));
    }

    public function test_the_body_is_what_the_command_prints_for_the_version(): void
    {
        $this->decide();
        $this->storeCases();
        $file = $this->file();
        $file['version']['graph']['nodes'][1]['config']['instructions'] = 'Another.';
        $two = $this->decide($file);
        $two->getConnection()->table('plexus_versions')->where('id', $two->getKey())->update(['layout' => json_encode(['decide' => ['x' => 480, 'y' => 120]])]);

        $response = $this->get("/plexus/api/versions/{$two->getKey()}/export")->assertOk();

        $this->assertSame(0, Artisan::call('plexus:export', ['flow' => 'decide', 'version' => 2]));
        $printed = Artisan::output();
        $this->assertSame($printed, $response->getContent()."\n");
        $this->assertSame(json_decode($response->getContent(), true), json_decode($printed, true));
        $this->assertSame(['x' => 480, 'y' => 120], json_decode($response->getContent(), true)['version']['graph']['nodes'][1]['position']);
    }

    public function test_the_headers(): void
    {
        $file = $this->file();
        $file['flow']['slug'] = 'decide-well';
        $version = $this->decide($file);

        $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Content-Disposition', 'attachment; filename="decide-well-version-1.json"');
    }

    public function test_a_stored_slug_that_is_not_a_slug_is_stripped_from_the_filename(): void
    {
        $version = $this->decide();
        Flow::query()->update(['slug' => "d\"e/c\r\nide.json;"]);

        $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="decidejson-version-1.json"');
    }

    public function test_the_file_holds_the_documents_and_the_cases_as_the_command_does(): void
    {
        $version = $this->decide();
        $this->storeCases();

        $content = $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertOk()->getContent();

        $this->assertStringContainsString('We build agent flows for Laravel.', $content);
        $this->assertStringContainsString('declining-1', $content);
    }

    public function test_importing_the_downloaded_body_gives_the_same_version(): void
    {
        $version = $this->decide();
        $body = json_decode($this->get("/plexus/api/versions/{$version->getKey()}/export")->assertOk()->getContent(), true);

        $again = $this->app->make(Plexus::class)->import($body);

        $this->assertSame($version->hash, $again->hash);
        $this->assertSame($version->getKey(), $again->getKey());
    }

    public function test_a_library_base_is_written_as_held_and_its_download_imports_as_the_same_version(): void
    {
        $file = $this->file();
        $file['version']['knowledge']['faq'] = ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'Hours.txt', 'text' => 'Nine to five.']]];
        $version = $this->decide($file);

        $body = $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertOk()->json();

        $this->assertSameStored(['documents' => [['name' => 'Hours.txt', 'text' => 'Nine to five.']], 'driver' => 'in_context', 'library' => true], $body['version']['knowledge']['faq']);
        $this->assertTrue($version->is($this->app->make(Plexus::class)->import($body)));
    }

    public function test_an_unknown_or_malformed_id_is_not_found_and_the_ability_is_needed(): void
    {
        $version = $this->decide();

        foreach (['9999', 'abc', '1x', '99999999999999999999'] as $id) {
            $this->get("/plexus/api/versions/{$id}/export")->assertNotFound();
        }

        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertForbidden();
    }

    public function test_a_version_of_an_unregistered_node_type_is_exported_as_stored(): void
    {
        $version = $this->decide();
        $graph = $version->graph;
        $graph['nodes'][1]['type'] = 'host.gone';
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);

        $body = $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertOk()->json();

        $this->assertSame('host.gone', $body['version']['graph']['nodes'][1]['type']);
    }

    public function test_cases_that_do_not_validate_here_do_not_stop_the_export(): void
    {
        $version = $this->decide();
        $this->storeCases();
        $cases = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
        $cases['cases'][0]['checks'][0]['use'] = 'host.gone';
        Flow::query()->update(['cases' => json_encode($cases)]);

        $body = $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertOk()->json();

        $this->assertSame('host.gone', $body['cases']['cases'][0]['checks'][0]['use']);
        $this->assertNull($body['evaluation']);
    }

    public function test_a_version_whose_stored_graph_cannot_be_read_as_a_flow_is_refused_with_a_sentence(): void
    {
        $version = $this->decide();
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['graph' => '"a graph"']);

        $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertStatus(422)
            ->assertExactJson(['message' => 'This application cannot export this version: what is stored of it cannot be read as a flow']);
    }

    public function test_a_stored_graph_that_cannot_be_read_is_reported_once_and_refused(): void
    {
        $version = $this->decide();
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['graph' => '"a graph"']);
        Exceptions::fake();

        $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertStatus(422);

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(\TypeError::class);
    }

    public function test_the_engines_own_refusals_are_answers_and_are_not_reported(): void
    {
        $version = $this->decide();
        Exceptions::fake();

        foreach ([new InvalidGraph(['a problem of the graph']), new InvalidCases(['a problem of the cases'])] as $refusal) {
            $this->mock(Plexus::class, fn ($mock) => $mock->shouldReceive('export')->andThrow($refusal));

            $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertStatus(422)
                ->assertExactJson(['message' => 'This application cannot export this version: '.$refusal->problems()[0]]);
        }

        Exceptions::assertNothingReported();
    }

    public function test_a_node_without_a_config_is_refused_with_a_sentence(): void
    {
        $version = $this->decide();
        $graph = $version->graph;
        unset($graph['nodes'][1]['config']);
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);

        $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertStatus(422)
            ->assertExactJson(['message' => 'This application cannot export this version: what is stored of it cannot be read as a flow']);
    }

    public function test_a_failing_query_is_a_fault_and_not_a_refusal(): void
    {
        $version = $this->decide();
        $this->storeCases();
        // The export reads the version's evaluations; the connection is lost when it does. A fault is the host's to
        // report, not a sentence about the stored row.
        DB::connection()->beforeExecuting(function (string $query, array $bindings) {
            if (str_contains($query, 'plexus_evaluations')) {
                throw new QueryException('testing', $query, $bindings, new \RuntimeException('server has gone away'));
            }
        });

        $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertStatus(500);
    }

    public function test_a_version_whose_flow_is_gone_is_refused_with_a_sentence(): void
    {
        $version = $this->decide();
        // Only a database not checking its foreign keys can hold such a row.
        $this->withoutForeignKeys(fn () => $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['flow_id' => 9999]));

        $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertStatus(422)
            ->assertExactJson(['message' => 'This application cannot export this version: its flow is gone']);
    }

    public function test_a_stale_mark_is_exported_and_nothing_is_written(): void
    {
        $version = $this->decide();
        $this->storeCases();
        $flow = Flow::firstOrFail();
        $make = fn (string $status, string $at) => Evaluation::create([
            'flow_id' => $flow->getKey(), 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => $flow->cases_hash, 'status' => $status, 'runs' => 3,
            'gate' => ['passed' => $status === 'passed', 'errors' => 0, 'failed' => 0, 'groups' => []],
            'started_at' => $at, 'finished_at' => $at,
        ]);
        $passed = $make('passed', '2026-11-28 09:00:00');
        $version->markPassed(['hash' => $version->hash, 'passed' => true, 'evaluation' => $passed->getKey()]);
        $make('failed', '2026-11-28 10:00:00');
        $before = $this->raw($version);
        $this->assertSame('passed', $before['state']);

        $writing = [];
        DB::listen(function (QueryExecuted $query) use (&$writing) {
            if (! preg_match('/^\s*select\b/i', $query->sql)) {
                $writing[] = $query->sql;
            }
        });

        $body = $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertOk()->json();

        $this->assertNull($body['evaluation']);
        $this->assertSame([], $writing);
        $this->assertSame($before, $this->raw($version));
    }
}
