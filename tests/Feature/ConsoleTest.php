<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use ArrayObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;

class ConsoleTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;
    use TakesInput;

    private string $path;

    private function fixture(): string
    {
        return __DIR__.'/../fixtures/decide.json';
    }

    private function tmp(string $content): string
    {
        $this->path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($this->path, $content);

        return $this->path;
    }

    protected function tearDown(): void
    {
        if (isset($this->path) && file_exists($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    private function fake(string $kind = 'answer'): void
    {
        $this->app->instance(Caller::class, new FakeCaller(
            new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => 'Hello.'], [], 'stop', new Usage('anthropic', 'm1', 1, 1)),
        ));
    }

    private function fileHash(Version $version): string
    {
        return Portable::hash($version->graph, $version->knowledge);
    }

    private function imported()
    {
        return $this->app->make(Plexus::class)->import(json_decode(file_get_contents($this->fixture()), true));
    }

    public function test_import_prints_the_flow_the_number_and_the_hash()
    {
        $this->artisan('plexus:import', ['file' => $this->fixture()])->assertExitCode(0);
        $version = Flow::first()->versions()->first();

        $this->artisan('plexus:import', ['file' => $this->fixture()])
            ->expectsOutputToContain("decide version 1 {$version->hash}")
            ->assertExitCode(0);
    }

    /** A Plexus the application bound, which records what importWith() is asked. */
    private function plexusThatRecordsImportWith(ArrayObject $asked): Plexus
    {
        $plexus = new class($this->app->make(Registry::class), $this->app->make(Portable::class), $this->app->make(Interpreter::class), $asked) extends Plexus
        {
            public function __construct(Registry $registry, Portable $portable, Interpreter $interpreter, private ArrayObject $asked)
            {
                parent::__construct($registry, $portable, $interpreter);
            }

            public function importWith(array $file, bool $carry = true, ?string $author = null): array
            {
                $this->asked[] = [$file, $carry, $author];

                return parent::importWith($file, $carry, $author);
            }
        };
        $this->app->instance(Plexus::class, $plexus);

        return $plexus;
    }

    public function test_plexus_import_asks_the_import_with_of_the_plexus_the_application_bound()
    {
        // Fails without: plexus:import asks importReport(), which hands on to the Portable, so a subclass's importWith() is asked zero times (here once per run: twice).
        $asked = new ArrayObject;
        $this->plexusThatRecordsImportWith($asked);
        $file = json_decode(file_get_contents($this->fixture()), true);

        $this->artisan('plexus:import', ['file' => $this->fixture()])->assertExitCode(0);
        $version = Flow::first()->versions()->sole();
        $this->assertSame(1, $version->number);

        $this->artisan('plexus:import', ['file' => $this->fixture()])
            ->expectsOutputToContain("decide version 1 {$version->hash}")
            ->assertExitCode(0);

        $this->assertCount(2, $asked);
        $this->assertSame([$file, true, null], $asked[0]);
        $this->assertSame([$file, true, null], $asked[1]);
        $this->assertSame(1, Flow::first()->versions()->count());
    }

    public function test_the_plexus_import_and_import_report_each_ask_import_with_once()
    {
        // Fails without: import() and importReport() hand on to the Portable, so a subclass's importWith() is asked zero times.
        $asked = new ArrayObject;
        $plexus = $this->plexusThatRecordsImportWith($asked);
        $file = json_decode(file_get_contents($this->fixture()), true);

        $version = $plexus->import($file);
        $this->assertCount(1, $asked);
        $this->assertSame([$file, true, null], $asked[0]);

        $report = $plexus->importReport($file);
        $this->assertCount(2, $asked);
        $this->assertSame([$file, true, null], $asked[1]);
        $this->assertTrue($version->is($report[0]));
        $this->assertCount(3, $report);
    }

    /** The fixture with the node `decide` renamed `ask`, its edges moved and nothing else. */
    private function staleFile(): string
    {
        $file = json_decode(file_get_contents($this->fixture()), true);
        foreach ($file['version']['graph']['nodes'] as &$node) {
            $node['id'] = $node['id'] === 'decide' ? 'ask' : $node['id'];
        }
        unset($node);
        foreach ($file['version']['graph']['edges'] as &$edge) {
            $edge['from'] = $edge['from'] === 'decide' ? 'ask' : $edge['from'];
            $edge['to'] = $edge['to'] === 'decide' ? 'ask' : $edge['to'];
        }
        unset($edge);

        return $this->tmp(json_encode($file));
    }

    public function test_import_of_a_file_with_a_stale_reading_stores_the_version_and_notes_each_reading()
    {
        $this->artisan('plexus:import', ['file' => $this->staleFile()])
            ->expectsOutputToContain('Note: route reads nodes.decide.structured.kind, and the graph has no node decide.')
            ->expectsOutputToContain('Note: answered reads nodes.decide.structured.text, and the graph has no node decide.')
            ->assertExitCode(0);

        $this->assertSame(1, Version::count());
    }

    public function test_the_notes_come_after_the_version_line_and_before_the_evaluations()
    {
        $version = $this->imported();
        $plexus = \Mockery::mock(Plexus::class);
        $plexus->shouldReceive('importReport')->andReturn([$version, 'The evaluation line.', ['route reads nodes.a.b, and the graph has no node a.']]);
        $this->app->instance(Plexus::class, $plexus);

        $this->assertSame(0, Artisan::call('plexus:import', ['file' => $this->fixture()]));

        $lines = array_map('trim', explode("\n", trim(Artisan::output())));
        $this->assertSame(
            ["decide version 1 {$version->hash}", 'Note: route reads nodes.a.b, and the graph has no node a.', 'The evaluation line.'],
            $lines,
        );
    }

    public function test_a_report_of_two_items_prints_no_note_and_exits_as_before()
    {
        // A host that decorates the importer may still answer with the version and the evaluation line only.
        $version = $this->imported();
        $plexus = \Mockery::mock(Plexus::class);
        $plexus->shouldReceive('importReport')->andReturn([$version, 'The evaluation line.']);
        $this->app->instance(Plexus::class, $plexus);

        $this->assertSame(0, Artisan::call('plexus:import', ['file' => $this->fixture()]));

        $lines = array_map('trim', explode("\n", trim(Artisan::output())));
        $this->assertSame(["decide version 1 {$version->hash}", 'The evaluation line.'], $lines);
    }

    public function test_import_of_a_file_whose_readings_resolve_prints_no_note()
    {
        $this->artisan('plexus:import', ['file' => $this->fixture()])
            ->doesntExpectOutputToContain('Note:')
            ->assertExitCode(0);
    }

    public function test_import_of_a_bad_file_prints_every_problem_and_fails()
    {
        $bad = json_decode(file_get_contents($this->fixture()), true);
        $bad['plexus'] = 2;
        $bad['flow'] = [];

        $this->artisan('plexus:import', ['file' => $this->tmp(json_encode($bad))])
            ->expectsOutputToContain('plexus must be 1')
            ->expectsOutputToContain('flow.slug must be a non-empty string')
            ->assertExitCode(1);
        $this->assertSame(0, Flow::count());
    }

    public function test_import_of_a_missing_or_unreadable_file_fails_plainly()
    {
        $this->artisan('plexus:import', ['file' => '/nonexistent/flow.json'])->expectsOutputToContain('does not exist')->assertExitCode(1);
        $this->artisan('plexus:import', ['file' => $this->tmp('not json')])->expectsOutputToContain('not valid JSON')->assertExitCode(1);
    }

    public function test_export_prints_the_json_or_writes_a_file()
    {
        $version = $this->imported();

        $this->artisan('plexus:export', ['flow' => 'decide'])
            ->expectsOutputToContain('"hash": "'.$this->fileHash($version).'"')
            ->assertExitCode(0);

        $out = $this->tmp('');
        $this->artisan('plexus:export', ['flow' => 'decide', '--out' => $out])->assertExitCode(0);
        $this->assertSame($this->fileHash($version), json_decode(file_get_contents($out), true)['hash']);
    }

    public function test_export_prefers_the_active_version_and_names_a_missing_one()
    {
        $first = $this->imported();
        $file = json_decode(file_get_contents($this->fixture()), true);
        $file['version']['graph']['nodes'][3]['config']['text'] = 'No.';
        $second = $this->app->make(Plexus::class)->import($file);
        $out = $this->tmp('');

        $this->artisan('plexus:export', ['flow' => 'decide', '--out' => $out])->assertExitCode(0);
        $this->assertSame($this->fileHash($second), json_decode(file_get_contents($out), true)['hash']);

        $first->markPassed(['hash' => $first->hash, 'passed' => true]);
        $first->activate();
        $this->artisan('plexus:export', ['flow' => 'decide', '--out' => $out])->assertExitCode(0);
        $this->assertSame($this->fileHash($first), json_decode(file_get_contents($out), true)['hash']);

        $this->artisan('plexus:export', ['flow' => 'decide', 'version' => 2, '--out' => $out])->assertExitCode(0);
        $this->assertSame($this->fileHash($second), json_decode(file_get_contents($out), true)['hash']);
        $this->artisan('plexus:export', ['flow' => 'decide', 'version' => 9])->assertExitCode(1);
        $this->artisan('plexus:export', ['flow' => 'ghost'])->assertExitCode(1);
    }

    public function test_activate_refuses_what_has_not_passed_and_activates_what_has()
    {
        $version = $this->imported();

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutputToContain('needs a passed evaluation')
            ->assertExitCode(1);

        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])->assertExitCode(0);
        $this->assertSame($version->getKey(), Flow::first()->active_version_id);
    }

    public function test_run_prints_the_text_or_the_run_as_json()
    {
        $this->imported();
        $this->fake();
        $this->artisan('plexus:run', ['flow' => 'decide', '--input' => 'hi', 'version' => 1])
            ->expectsOutputToContain('Hello.')
            ->assertExitCode(0);

        $this->fake();
        $this->assertSame(0, Artisan::call('plexus:run', ['flow' => 'decide', '--input' => 'hi', 'version' => 1, '--json' => true]));
        $this->assertSame('Hello.', json_decode(Artisan::output(), true)['output']['text']);
    }

    // Fails without: the sentence in place of an empty error on the command's line
    public function test_plexus_run_says_that_no_error_was_recorded_where_the_message_is_empty()
    {
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'stop', 'type' => 'fail'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'stop']]], $this->app->make(Registry::class));
        Version::draft(Flow::create(['slug' => 'stops', 'name' => 'Stops']), $graph);

        $this->artisan('plexus:run', ['flow' => 'stops', 'version' => 1])
            ->expectsOutputToContain('No error was recorded.')
            ->assertExitCode(1);
    }

    // Fails without: a last step's `text` that is a list read as no text by plexus:run
    public function test_plexus_run_writes_an_output_whose_text_is_a_list_as_json()
    {
        $this->app->make(Registry::class)->node(new ClosureNode('test.tags', fn () => new Outcome('out', ['list' => ['one', 'two']])));
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'tags', 'type' => 'test.tags'],
            ['id' => 'shape', 'type' => 'transform', 'config' => ['values' => [['name' => 'text', 'from' => ['path' => 'nodes.tags.list']]]]],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'tags'],
            ['from' => 'tags', 'port' => 'out', 'to' => 'shape'],
        ]], $this->app->make(Registry::class));
        Version::draft(Flow::create(['slug' => 'shapes', 'name' => 'Shapes']), $graph);

        $this->artisan('plexus:run', ['flow' => 'shapes', 'version' => 1])
            ->expectsOutputToContain('{"text":["one","two"],')
            ->assertExitCode(0);
    }

    // Fails without: a waiting run read as a failure with an empty error.
    public function test_plexus_run_says_a_run_waits_and_succeeds()
    {
        $this->news();
        $this->app->instance(Caller::class, new FakeCaller($this->drafted('Draft one.')));

        $this->assertSame(0, Artisan::call('plexus:run', ['flow' => 'news', '--input' => 'Hi']));
        $this->assertStringContainsString('Run '.Run::query()->latest('id')->first()->getKey().' is waiting at the node review.', Artisan::output());

        $this->app->instance(Caller::class, new FakeCaller($this->drafted('Draft one.')));
        $this->assertSame(0, Artisan::call('plexus:run', ['flow' => 'news', '--input' => 'Hi', '--json' => true]));
        $this->assertSame('waiting', json_decode(Artisan::output(), true)['status']);
    }

    public function test_run_json_carries_the_steps()
    {
        $this->imported();
        $this->fake();
        Artisan::call('plexus:run', ['flow' => 'decide', '--input' => 'hi', 'version' => 1, '--json' => true]);
        $run = json_decode(Artisan::output(), true);

        $this->assertSame('done', $run['status']);
        $this->assertSame(['start', 'decide', 'route', 'answered'], array_column($run['steps'], 'node_id'));
        $this->assertSame('m1', $run['steps'][1]['model']);
        $this->assertSame(1, $run['steps'][1]['input_tokens']);
        $this->assertArrayHasKey('cost_usd', $run);
    }

    public function test_run_fails_without_an_active_version_and_on_a_failed_run()
    {
        $this->imported();
        $this->artisan('plexus:run', ['flow' => 'decide', '--input' => 'hi'])->expectsOutputToContain('no active version')->assertExitCode(1);

        $this->app->instance(Caller::class, new FakeCaller(new AgentResult('', null, [], 'error', new Usage('anthropic', 'm1', 1, 1))));
        $this->artisan('plexus:run', ['flow' => 'decide', '--input' => 'hi', 'version' => 1])
            ->expectsOutputToContain('The model call ended in an error')
            ->assertExitCode(1);
    }

    // Fails without: plexus:run catching InputDoesNotFit by name, where the exception left the command
    public function test_run_says_an_input_that_does_not_fit_and_fails()
    {
        $imported = $this->imported();
        $imported->flow->update(['active_version_id' => $imported->getKey()]);
        $this->withInput($imported->flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);

        $this->artisan('plexus:run', ['flow' => 'decide', '--input' => 'hi'])
            ->expectsOutputToContain('The input does not fit what the flow takes. order is required')
            ->assertExitCode(1);
        $this->assertSame(0, Run::count());
    }

    public function test_export_to_an_unwritable_path_fails_without_a_warning()
    {
        $this->imported();
        $path = '/nonexistent-dir/flow.json';

        $this->artisan('plexus:export', ['flow' => 'decide', '--out' => $path])
            ->expectsOutputToContain("Could not write {$path}.")
            ->assertExitCode(1);
    }

    public function test_run_and_activate_name_an_unknown_flow()
    {
        $this->artisan('plexus:run', ['flow' => 'ghost'])->expectsOutputToContain('There is no flow ghost.')->assertExitCode(1);
        $this->artisan('plexus:activate', ['flow' => 'ghost', 'version' => 1])->expectsOutputToContain('There is no flow ghost.')->assertExitCode(1);
        $this->imported();
        $this->artisan('plexus:run', ['flow' => 'decide', 'version' => 9])->expectsOutputToContain('has no version 9')->assertExitCode(1);
    }

    // Fails without: the sentence that names the unknown flow, printed by plexus:export and plexus:eval.
    public function test_export_and_eval_name_an_unknown_flow()
    {
        foreach (['plexus:export', 'plexus:eval'] as $command) {
            $this->artisan($command, ['flow' => 'ghost'])->expectsOutputToContain('There is no flow ghost.')->assertExitCode(1);
        }
    }

    public function test_activate_prints_the_problems_of_a_stored_graph_that_no_longer_validates()
    {
        $registry = $this->app->make(Registry::class);
        $registry->guard('house_rule', fn (string $text) => $text);
        $file = json_decode(file_get_contents($this->fixture()), true);
        $file['flow']['slug'] = 'ruled';
        $file['version']['graph'] = [
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'rule', 'type' => 'guard', 'config' => ['use' => 'house_rule']]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'rule']],
        ];
        $this->app->make(Plexus::class)->import($file);
        // The host does not register the guard: a fresh registry has only the built-in ones.
        $this->app->forgetInstance(Registry::class);

        $this->artisan('plexus:activate', ['flow' => 'ruled', 'version' => 1])
            ->expectsOutputToContain('rule: no guard is registered as "house_rule"')
            ->assertExitCode(1);
    }

    public function test_settings_prints_replaces_and_names_each_problem_of_a_bad_file()
    {
        $this->imported();

        $this->artisan('plexus:settings', ['flow' => 'decide'])->expectsOutputToContain('{}')->assertExitCode(0);

        $good = $this->tmp(json_encode(['time_limit' => 35, 'refused' => ['budget' => 'Later.']]));
        $this->artisan('plexus:settings', ['flow' => 'decide', 'file' => $good])->assertExitCode(0);
        $this->assertSameStored(['time_limit' => 35, 'refused' => ['budget' => 'Later.']], Flow::first()->settings);
        $this->artisan('plexus:settings', ['flow' => 'decide'])->expectsOutputToContain('"time_limit": 35')->assertExitCode(0);

        $bad = $this->tmp(json_encode(['time_limit' => 0, 'mystery' => 1]));
        $this->artisan('plexus:settings', ['flow' => 'decide', 'file' => $bad])
            ->expectsOutputToContain('settings.time_limit must be an integer from 1 to 600')
            ->expectsOutputToContain('settings.mystery is not a known key')
            ->assertExitCode(1);
        $this->assertSame(35, Flow::first()->setting('time_limit'));
    }

    public function test_settings_fails_plainly_for_an_unknown_flow_or_a_bad_file()
    {
        $this->imported();

        $this->artisan('plexus:settings', ['flow' => 'ghost'])->expectsOutputToContain('There is no flow ghost.')->assertExitCode(1);
        $this->artisan('plexus:settings', ['flow' => 'decide', 'file' => '/nonexistent.json'])->expectsOutputToContain('does not exist')->assertExitCode(1);
        $this->artisan('plexus:settings', ['flow' => 'decide', 'file' => $this->tmp('[1]')])->expectsOutputToContain('not a JSON object')->assertExitCode(1);
    }

    public function test_activate_refuses_a_version_whose_host_component_changed()
    {
        $version = $this->imported();
        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        $this->app->make(Registry::class)->version('node:agent', 'changed-for-this-test');

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutputToContain('A component this version uses has changed since it was made: draft it again and evaluate it.')
            ->assertExitCode(1);
        $this->assertNull(Flow::first()->active_version_id);
    }

    public function test_activate_says_that_the_case_set_was_replaced_since_the_pass_and_activates()
    {
        $version = $this->imported();
        $plexus = $this->app->make(Plexus::class);
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $plexus->cases('decide', ['runs' => 1] + $set);
        $decide = fn (string $kind, string $text = '') => new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 1, 1));
        $this->app->instance(Caller::class, new FakeCaller(
            $decide('decline'), $decide('decline'), $decide('decline'),
            $decide('answer', 'We build agent flows for Laravel.'), $decide('answer', 'A flow of 3 steps is quick.'),
        ));
        $this->app->make(Evaluator::class)->play($version);
        $this->assertSame('passed', $version->fresh()->state);

        $plexus->cases('decide', ['runs' => 1, 'cases' => [$set['cases'][2]]] + $set);

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutputToContain('The flow\'s case set has been replaced since the evaluation that passed this version.')
            ->expectsOutputToContain('decide version 1 is active.')
            ->assertExitCode(0);
        $this->assertSame('active', $version->fresh()->state);
    }

    public function test_activate_says_how_many_results_were_overruled_and_by_whom_after_its_own_lines()
    {
        $version = $this->imported();
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));
        $decide = fn (string $kind, string $text = '') => new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 1, 1));
        $this->app->instance(Caller::class, new FakeCaller(
            $decide('decline'), $decide('decline'), $decide('decline'),
            $decide('answer', 'We build agent flows for Laravel.'), $decide('answer', 'A flow of 3 steps is quick.'),
        ));
        $evaluation = $this->app->make(Evaluator::class)->play($version);
        $evaluation->results()->orderBy('id')->get()->take(2)->each(
            fn ($result, $i) => $result->update(['overruled_at' => now(), 'overruled_by' => ['ada@example.com', 'bo@example.com'][$i]]),
        );

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutputToContain('decide version 1 is active.')
            ->expectsOutputToContain('Its evaluation passed with 2 plays overruled, by ada@example.com and bo@example.com.')
            ->assertExitCode(0);
    }

    public function test_activate_prints_what_putting_the_mark_right_changed_and_refuses()
    {
        $version = $this->imported();
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1] + $set);
        $decide = fn (string $kind, string $text = '') => new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 1, 1));
        $this->app->instance(Caller::class, new FakeCaller(
            $decide('decline'), $decide('decline'), $decide('decline'),
            $decide('answer', 'We build agent flows for Laravel.'), $decide('answer', 'A flow of 3 steps is quick.'),
        ));
        $passed = $this->app->make(Evaluator::class)->play($version);
        // A failure that counts and was never settled: the process ended between closing it and settling it.
        $passed->replicate()->fill(['status' => 'failed', 'finished_at' => now()->addHour()])->save();

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutputToContain('The version was passed and is a draft again: its latest evaluation failed.')
            ->expectsOutputToContain('A version that calls a model needs a passed evaluation.')
            ->assertExitCode(1);
        $this->assertSame('draft', $version->fresh()->state);
    }

    public function test_import_prints_the_problems_of_cases_that_no_longer_validate()
    {
        $plexus = \Mockery::mock(Plexus::class);
        $plexus->shouldReceive('importReport')->andThrow(new InvalidCases(['declining-1: check 1 uses gone, which is not registered']));
        $this->app->instance(Plexus::class, $plexus);

        $this->artisan('plexus:import', ['file' => $this->fixture()])
            ->expectsOutputToContain('declining-1: check 1 uses gone, which is not registered')
            ->assertExitCode(1);
    }

    public function test_import_names_a_flow_name_too_long()
    {
        $file = json_decode(file_get_contents($this->fixture()), true);
        $file['flow']['name'] = str_repeat('n', 256);

        $this->artisan('plexus:import', ['file' => $this->tmp(json_encode($file))])
            ->expectsOutputToContain('flow.name must be at most 255 characters')
            ->assertExitCode(1);
        $this->assertSame(0, Flow::count());
    }

    public function test_run_prints_the_reason_of_a_refused_run()
    {
        $version = $this->imported();
        $version->flow->update(['settings' => [
            'budget' => ['day' => 1, 'month' => 10, 'currency' => 'EUR', 'usd_rate' => 0.9],
            'refused' => ['unpriced' => 'Not priced.'],
        ]]);
        $this->fake();

        $this->artisan('plexus:run', ['flow' => 'decide', '--input' => 'hi', 'version' => 1])
            ->expectsOutputToContain('The run was refused (unpriced): Not priced.')
            ->assertExitCode(1);
    }

    private function active(): Version
    {
        $version = $this->imported();
        $version->flow->update(['active_version_id' => $version->getKey()]);

        return $version;
    }

    public function test_run_with_queue_asks_for_a_queued_run_and_prints_its_id()
    {
        Queue::fake();
        $this->active();

        $this->assertSame(0, Artisan::call('plexus:run', ['flow' => 'decide', '--input' => 'hi', '--queue' => true]));

        $run = Run::sole();
        $this->assertSame($run->getKey()."\n", Artisan::output());
        $this->assertSame(['queued', 'manual', ['text' => 'hi'], null], [$run->status, $run->triggered_by, $run->input, $run->caller]);
        Queue::assertPushed(RunQueued::class, 1);
    }

    public function test_run_with_queue_and_a_version_says_so_and_stores_nothing()
    {
        Queue::fake();
        $this->active();

        $this->artisan('plexus:run', ['flow' => 'decide', 'version' => 1, '--queue' => true])
            ->expectsOutputToContain('A queued run plays the active version: give no version with --queue.')
            ->assertExitCode(1);

        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
    }

    public function test_run_with_queue_without_an_active_version_fails()
    {
        Queue::fake();
        $this->imported();

        $this->artisan('plexus:run', ['flow' => 'decide', '--input' => 'hi', '--queue' => true])
            ->expectsOutputToContain('no active version')
            ->assertExitCode(1);

        $this->assertSame(0, Run::count());
    }

    public function test_run_with_queue_prints_a_refusal_the_fences_give_and_stores_no_row()
    {
        Queue::fake();
        $version = $this->active();
        $version->flow->update(['settings' => ['refused' => ['rate' => 'Slow down.']]]);
        $this->app->instance(Fences::class, new class extends Fences
        {
            public function __construct() {}

            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                return $this->refuse($flow, 'rate');
            }
        });

        $this->artisan('plexus:run', ['flow' => 'decide', '--input' => 'hi', '--queue' => true])
            ->expectsOutputToContain('The run was refused (rate): Slow down.')
            ->assertExitCode(1);

        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
    }

    public function test_run_with_queue_and_json_prints_the_id_and_the_status()
    {
        Queue::fake();
        $this->active();

        $this->assertSame(0, Artisan::call('plexus:run', ['flow' => 'decide', '--input' => 'hi', '--queue' => true, '--json' => true]));

        $this->assertSame(['id' => Run::sole()->getKey(), 'status' => 'queued'], json_decode(Artisan::output(), true));
    }

    public function test_run_with_queue_on_the_sync_driver_plays_the_run_and_prints_its_id()
    {
        config(['queue.default' => 'sync']);
        $this->active();
        $this->fake();

        $this->assertSame(0, Artisan::call('plexus:run', ['flow' => 'decide', '--input' => 'hi', '--queue' => true]));

        $run = Run::sole();
        $this->assertSame($run->getKey()."\n", Artisan::output());
        $this->assertSame('done', $run->status);
    }
}
