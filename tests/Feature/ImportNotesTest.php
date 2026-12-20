<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\QuietTool;
use NeuroMomentum\Plexus\Tests\TestCase;

class ImportNotesTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS_NOTE = 'The flow decide already exists here and keeps its own settings; the file\'s settings differ from them and were not taken.';

    private const CASES_NOTE = 'The flow decide already exists here and keeps its own cases; the file\'s cases differ from them and were not taken.';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function file(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
    }

    private function cases(array $over = []): array
    {
        return $over + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    public function test_an_import_into_a_flow_that_exists_keeps_its_settings_and_cases_and_says_so(): void
    {
        $plexus = $this->app->make(Plexus::class);
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 20];
        $file['cases'] = $this->cases();
        $this->assertSame([], $plexus->importReport($file)[2], 'A flow made by the import says nothing.');
        $before = Flow::query()->sole()->only(['settings', 'cases', 'cases_hash', 'name']);

        $file['flow']['settings'] = ['time_limit' => 99];
        $file['cases'] = $this->cases(['runs' => 7]);
        [$version, , $notes] = $plexus->importReport($file);

        $this->assertSame([
            'The flow decide already exists here and keeps its own settings; the file\'s settings differ from them and were not taken.',
            'The flow decide already exists here and keeps its own cases; the file\'s cases differ from them and were not taken.',
        ], $notes);
        $this->assertSame($before, Flow::query()->sole()->only(['settings', 'cases', 'cases_hash', 'name']));
        // Neither settings nor cases are in a version's hash: the file is the version the flow holds, found and not made again.
        $this->assertSame([1, 1], [$version->number, Version::query()->count()]);
    }

    public function test_the_same_settings_in_another_key_order_and_the_same_cases_say_nothing(): void
    {
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 20, 'schedules' => [
            ['name' => 'a', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => ['x' => 1, 'y' => ['p' => 1, 'q' => 2]], 'on' => true],
        ]];
        $file['cases'] = $this->cases();
        $this->plexus()->importReport($file);

        $again = $this->file();
        $again['flow']['settings'] = ['schedules' => [
            ['on' => true, 'input' => ['y' => ['q' => 2, 'p' => 1], 'x' => 1], 'timezone' => 'UTC', 'cron' => '0 8 * * 1', 'name' => 'a'],
        ], 'time_limit' => 20];
        $again['cases'] = array_reverse($this->cases(), true);

        $this->assertSame([], $this->plexus()->importReport($again)[2]);
    }

    public function test_two_schedules_in_another_order_differ(): void
    {
        $one = ['name' => 'a', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => [], 'on' => true];
        $two = ['name' => 'b'] + $one;
        $file = $this->file();
        $file['flow']['settings'] = ['schedules' => [$one, $two]];
        $this->plexus()->importReport($file);

        $file['flow']['settings'] = ['schedules' => [$two, $one]];

        $this->assertSame([self::SETTINGS_NOTE], $this->plexus()->importReport($file)[2]);
    }

    /** A pin, and the reason the comparison is canonical. */
    public function test_an_export_of_the_flow_imported_again_says_nothing(): void
    {
        $file = $this->file();
        $file['cases'] = $this->cases();
        [$version] = $this->plexus()->importReport($file);
        $this->assertSame([], $this->plexus()->importReport($this->plexus()->export($version))[2]);

        $entry = ['name' => 'a', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => [], 'on' => true];
        $other = $this->file();
        $other['flow']['slug'] = 'scheduled';
        $other['flow']['settings'] = ['schedules' => [$entry]];
        [$scheduled] = $this->plexus()->importReport($other);

        $this->assertSame([], $this->plexus()->importReport($this->plexus()->export($scheduled))[2]);
    }

    public function test_a_file_that_says_nothing_of_settings_or_cases_says_nothing_of_them(): void
    {
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 20];
        $file['cases'] = $this->cases();
        $this->plexus()->importReport($file);

        $bare = $this->file();
        unset($bare['flow']['settings'], $bare['cases']);
        $this->assertSame([], $this->plexus()->importReport($bare)[2]);

        $bare['cases'] = null;
        $this->assertSame([], $this->plexus()->importReport($bare)[2]);
    }

    public function test_only_the_one_that_differs_is_told(): void
    {
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 20];
        $file['cases'] = $this->cases();
        $this->plexus()->importReport($file);

        $file['flow']['settings'] = ['time_limit' => 99];
        $this->assertSame([self::SETTINGS_NOTE], $this->plexus()->importReport($file)[2]);

        $file['flow']['settings'] = ['time_limit' => 20];
        $file['cases'] = $this->cases(['runs' => 7]);
        $this->assertSame([self::CASES_NOTE], $this->plexus()->importReport($file)[2]);
    }

    public function test_a_file_whose_settings_cannot_be_written_canonically_is_imported_as_before_with_the_note(): void
    {
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 20];
        $this->plexus()->importReport($file);
        $before = Flow::query()->sole()->only(['settings', 'cases', 'cases_hash', 'name']);

        $file['flow']['settings'] = ['schedules' => [
            ['name' => 'a', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => json_decode('{"n":1e999}', true), 'on' => true],
        ]];
        $file['version']['note'] = 'A second version.';
        $file['version']['graph']['nodes'][3]['config']['text'] = 'No.';
        [$version, , $notes] = $this->plexus()->importReport($file);

        $this->assertSame([self::SETTINGS_NOTE], $notes);
        $this->assertSame(2, $version->number);
        $this->assertSame($before, Flow::query()->sole()->only(['settings', 'cases', 'cases_hash', 'name']));
    }

    public function test_the_readings_notes_come_first(): void
    {
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 20];
        $this->plexus()->importReport($file);

        $stale = $this->file();
        foreach ($stale['version']['graph']['nodes'] as &$node) {
            $node['id'] = $node['id'] === 'decide' ? 'ask' : $node['id'];
        }
        unset($node);
        foreach ($stale['version']['graph']['edges'] as &$edge) {
            $edge['from'] = $edge['from'] === 'decide' ? 'ask' : $edge['from'];
            $edge['to'] = $edge['to'] === 'decide' ? 'ask' : $edge['to'];
        }
        unset($edge);
        $stale['flow']['settings'] = ['time_limit' => 99];

        $notes = $this->plexus()->importReport($stale)[2];

        $this->assertCount(3, $notes);
        $this->assertSame('route reads nodes.decide.structured.kind, and the graph has no node decide.', $notes[0]);
        $this->assertSame(self::SETTINGS_NOTE, $notes[2]);
    }

    // Fails without: Graph::inputProblems() among the notes of Portable's import, after the readings' notes.
    public function test_a_triggers_list_that_cannot_be_read_is_imported_and_noted(): void
    {
        $file = $this->file();
        $file['version']['graph']['nodes'][0] = ['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => [['name' => 'a', 'type' => 'x']]]];
        $file['version']['graph']['nodes'][4]['config']['text'] = '{{ nodes.gone.text }}';

        [$version, , $notes] = $this->plexus()->importReport($file);

        $this->assertSame([
            'answered reads nodes.gone.text, and the graph has no node gone.',
            'start input.a has no type.',
        ], $notes);
        $this->assertSameStored([['name' => 'a', 'type' => 'x']], $version->graph['nodes'][array_search('start', array_column($version->graph['nodes'], 'id'), true)]['config']['input']);
    }

    // Fails without: the import noting Pieces' gone sentences, with the tools' arguments, where it noted Graph::unread()'s.
    public function test_a_file_that_holds_gone_pieces_is_imported_and_noted_in_node_order(): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->record('order', 'App\\Order', ['id' => 'integer', 'status']);
        $registry->tool('lookup', LookupTool::class);
        $file = $this->file();
        $file['version']['graph']['nodes'][0] = ['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 'order', 'on' => ['created']]];
        $file['version']['graph']['nodes'][3]['config']['text'] = '{{ nodes.decide.structured.txt }}';
        $file['version']['graph']['nodes'][4]['config']['text'] = '{{ input.fields.zzz }}';
        $file['version']['graph']['nodes'][] = ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'lookup', 'arguments' => ['q' => 'x', 'extra' => 'y']]];
        $file['version']['graph']['edges'][0] = ['from' => 'start', 'port' => 'out', 'to' => 'look'];
        $file['version']['graph']['edges'][] = ['from' => 'look', 'port' => 'out', 'to' => 'decide'];

        [$version, , $notes] = $this->plexus()->importReport($file);

        $this->assertSame('draft', $version->state);
        $this->assertSame([
            'declined reads nodes.decide.structured.txt, and decide gives no structured.txt.',
            'answered reads input.fields.zzz, and the record order has no field zzz.',
            'look lookup takes no argument named extra.',
        ], $notes);
    }

    // Fails without: ToolDescriptions::read() taking a schema that names no argument as not said, so no argument is noted.
    public function test_a_file_whose_tool_names_no_argument_in_its_schema_is_imported_with_no_note(): void
    {
        $this->app->make(Registry::class)->tool('quiet', QuietTool::class);
        $file = $this->file();
        $file['version']['graph']['nodes'][] = ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'quiet', 'arguments' => ['to' => 'x']]];
        $file['version']['graph']['edges'][0] = ['from' => 'start', 'port' => 'out', 'to' => 'look'];
        $file['version']['graph']['edges'][] = ['from' => 'look', 'port' => 'out', 'to' => 'decide'];

        [, , $notes] = $this->plexus()->importReport($file);

        $this->assertSame([], $notes);
    }

    public function test_the_console_prints_the_notes_after_the_versions_line(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'plexus');
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 20];
        $this->plexus()->importReport($file);
        $file['flow']['settings'] = ['time_limit' => 99];
        file_put_contents($path, json_encode($file));

        try {
            $this->artisan('plexus:import', ['file' => $path])
                ->expectsOutputToContain('Note: '.self::SETTINGS_NOTE)
                ->assertExitCode(0);
        } finally {
            unlink($path);
        }
    }

    public function test_the_dialogs_endpoint_answers_both_notes(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 20];
        $file['cases'] = $this->cases();
        $this->plexus()->importReport($file);

        $file['flow']['settings'] = ['time_limit' => 99];
        $file['cases'] = $this->cases(['runs' => 7]);
        $response = $this->call('POST', '/plexus/api/flows/import', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($file));

        $response->assertSuccessful();
        $this->assertSame([self::SETTINGS_NOTE, self::CASES_NOTE], $response->json('notes'));
    }
}
