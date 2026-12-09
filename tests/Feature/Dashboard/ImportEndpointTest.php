<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use ArrayObject;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ImportEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function open(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        Gate::define('exportPlexus', fn (?Authenticatable $user) => true);
    }

    private function submit(string $body, string $type = 'application/json')
    {
        return $this->call('POST', '/plexus/api/flows/import', [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function send(array $file)
    {
        return $this->submit(json_encode($file));
    }

    private function file(string $name = 'decide'): array
    {
        return json_decode(file_get_contents(__DIR__."/../../fixtures/{$name}.json"), true);
    }

    private function cases(array $change = []): array
    {
        return $change + json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
    }

    private function decide(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    /** The decide flow with its cases, played rightly here: its version is passed. Returns that version. */
    private function passed(): Version
    {
        $version = $this->app->make(Plexus::class)->import($this->file());
        $this->app->make(Plexus::class)->cases('decide', $this->cases(['runs' => 1]));
        $this->app->instance(Caller::class, new FakeCaller(
            $this->decide('decline'), $this->decide('decline'), $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->decide('answer', 'A flow of 3 steps is quick.'),
        ));
        $this->app->make(Evaluator::class)->play($version);
        $this->assertSame('passed', $version->fresh()->state);

        return $version->fresh();
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table */
    private function rows(): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_'))->sort()->values();

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    public function test_a_file_for_a_new_slug_makes_the_flow_with_its_settings_and_cases_and_a_draft_by_the_actor(): void
    {
        $this->open();
        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'ann@example.test']));
        $file = $this->file();
        $file['flow']['settings'] = ['time_limit' => 30];
        $file['cases'] = $this->cases();
        $file['version']['note'] = 'From the file.';

        $response = $this->send($file)->assertCreated();

        $version = Version::query()->sole();
        $response->assertExactJson([
            'flow' => ['slug' => 'decide', 'name' => 'Decide, then act', 'created' => true],
            'version' => ['id' => $version->getKey(), 'number' => 1, 'state' => 'draft', 'hash' => $version->hash],
            'created' => true,
            'notes' => [],
            'evaluation' => null,
        ]);
        $flow = Flow::query()->sole();
        $this->assertSame(['time_limit' => 30], $flow->settings);
        // Stored as the case set normalizes it, as an import has always stored it.
        $this->assertSameStored(CaseSet::fromArray($file['cases'], $this->app->make(Registry::class))->toArray(), $flow->cases);
        $this->assertNotNull($flow->cases_hash);
        $this->assertSame('ann@example.test', $version->author);
        $this->assertSame('From the file.', $version->note);
        $this->assertSame('draft', $version->state);
    }

    public function test_a_file_for_a_slug_that_exists_adds_a_draft_and_leaves_the_flows_cases_and_settings_as_they_were(): void
    {
        $this->open();
        $this->app->make(Plexus::class)->import($this->file());
        $flow = Flow::query()->sole();
        $flow->update(['settings' => ['time_limit' => 60]]);
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $before = Flow::query()->sole();

        $file = $this->file();
        $file = $this->differentGraph($file);
        $file['flow']['name'] = 'Another name';
        $file['flow']['settings'] = ['time_limit' => 5];
        $file['cases'] = $this->cases(['runs' => 7, 'groups' => ['declining' => ['kind' => 'safety', 'threshold' => 0.5], 'answering' => ['kind' => 'quality', 'threshold' => 0.5]]]);

        $response = $this->send($file)->assertCreated();

        $response->assertJsonPath('flow', ['slug' => 'decide', 'name' => $before->name, 'created' => false])
            ->assertJsonPath('version.number', 2)
            ->assertJsonPath('created', true);
        $after = Flow::query()->sole();
        $this->assertSame($before->cases, $after->cases);
        $this->assertSame($before->cases_hash, $after->cases_hash);
        $this->assertSame($before->settings, $after->settings);
        $this->assertSame($before->name, $after->name);
        $this->assertSame(2, Version::query()->count());
    }

    #[DataProvider('newTriggers')]
    public function test_a_file_whose_graph_starts_at_a_schedule_or_a_webhook_trigger_makes_the_flow(string $type): void
    {
        $this->open();
        $file = $this->file();
        $file['version']['graph']['nodes'][0]['type'] = $type;
        unset($file['hash']);

        $response = $this->send($file)->assertCreated();

        $response->assertJsonPath('flow.slug', 'decide')->assertJsonPath('version.number', 1);
        $this->assertSame($type, Version::query()->sole()->startsAt($this->app->make(Registry::class)));
    }

    /** @return array<string, array{0: string}> */
    public static function newTriggers(): array
    {
        return ['schedule' => ['trigger.schedule'], 'webhook' => ['trigger.webhook']];
    }

    /** The same flow with one more node: another version, by content. */
    private function differentGraph(array $file): array
    {
        $file['version']['graph'] = ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.chat', 'config' => []],
            ['id' => 'reply', 'type' => 'output', 'config' => ['text' => 'Hello.']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'reply']]];
        $file['version']['knowledge'] = [];
        unset($file['hash']);

        return $file;
    }

    public function test_a_file_with_a_passed_evaluation_never_marks_the_version_passed(): void
    {
        $this->open();
        $file = json_decode(json_encode($this->app->make(Plexus::class)->export($this->passed())), true);
        Flow::query()->delete();
        $this->assertSame(0, Evaluation::query()->count());

        $this->send($file)->assertCreated()
            ->assertJsonPath('version.state', 'draft')
            ->assertJsonPath('evaluation', "The file's evaluation was not taken: an import in the browser never carries one. Use plexus:import to carry it.");

        $this->assertNull(Version::query()->sole()->passed_at);
        $this->assertSame(0, Evaluation::query()->count());
    }

    // A guard: an import in the browser never carries an evaluation, so it never asks the stored cases, and a check that throws does not reach it.
    public function test_a_file_with_an_evaluation_imports_as_before_into_a_flow_whose_check_now_throws(): void
    {
        $this->open();
        $file = json_decode(json_encode($this->app->make(Plexus::class)->export($this->passed())), true);
        Version::query()->update(['passed_at' => null, 'evaluation' => null, 'state' => 'draft']);
        // The file's own cases would be asked of the check too: it carries none, so the flow's stored ones are the cases there are.
        $file['cases'] = null;
        unset($file['hash']);
        $this->app->make(Registry::class)->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
        Exceptions::fake();

        $this->send($file)->assertOk()
            ->assertJsonPath('evaluation', "The file's evaluation was not taken: an import in the browser never carries one. Use plexus:import to carry it.");

        $this->assertStringNotContainsString('The host broke.', json_encode($this->send($file)->json()));
        Exceptions::assertNothingReported();
    }

    // Fails without: Portable::importWith() asks CaseSet::fromArray() to name a check that throws and refuses the file for it
    public function test_a_file_whose_cases_use_a_check_that_throws_is_refused_as_a_file_with_a_problem(): void
    {
        $this->open();
        $file = $this->file();
        $file['cases'] = $this->cases(['runs' => 1]);
        $file['cases']['cases'][0]['checks'][] = ['use' => 'picky', 'node' => 'declined'];
        $registry = $this->app->make(Registry::class);
        $registry->check('picky', fn () => null, ['node']);
        $before = $this->rows();

        $broken = [
            'picky' => function () use ($registry) {
                $registry->check('picky', fn () => null, ['node'], fn () => throw new \RuntimeException('The host broke.'));
            },
            'ends_at' => function () use ($registry) {
                $registry->check('picky', fn () => null, ['node']);
                $registry->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
            },
        ];
        foreach ($broken as $name => $break) {
            $break();
            Exceptions::fake();

            $response = $this->send($file)->assertStatus(422);

            $this->assertSame('The file was not imported.', $response->json('message'));
            $this->assertSame(["cases: The check {$name} could not be asked: it failed on the application's side."], $response->json('problems'));
            $this->assertStringNotContainsString('The host broke.', $response->getContent());
            Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
            $this->assertSame($before, $this->rows());
        }
    }

    public function test_a_version_already_passed_here_stays_passed_and_is_answered_with_200(): void
    {
        $this->open();
        $passed = $this->passed();
        $file = json_decode(json_encode($this->app->make(Plexus::class)->export($passed)), true);

        $this->send($file)->assertOk()
            ->assertJsonPath('version.id', $passed->getKey())
            ->assertJsonPath('version.state', 'passed')
            ->assertJsonPath('created', false)
            ->assertJsonPath('flow.created', false)
            ->assertJsonPath('evaluation', "The file's evaluation was not taken: the version is already passed here.");

        $this->assertSame(1, Evaluation::query()->count());
        $this->assertNotNull($passed->fresh()->passed_at);
    }

    public function test_the_same_file_twice_makes_one_version(): void
    {
        $this->open();
        $file = $this->file();

        $first = $this->send($file)->assertCreated();
        $second = $this->send($file)->assertOk();

        $this->assertSame($first->json('version.id'), $second->json('version.id'));
        $this->assertTrue($first->json('flow.created'));
        $this->assertFalse($second->json('flow.created'));
        $this->assertFalse($second->json('created'));
        $this->assertSame(1, Version::query()->count());
    }

    /** The file with a position on each node, from the one given on: the hash does not cover positions. */
    private function placed(array $file, int $from): array
    {
        foreach ($file['version']['graph']['nodes'] as $i => $node) {
            $file['version']['graph']['nodes'][$i]['position'] = ['x' => $from + $i, 'y' => $from + 10 * $i];
        }

        return $file;
    }

    public function test_a_file_of_content_the_flow_holds_leaves_that_versions_layout_and_date_alone(): void
    {
        $this->open();
        $existing = $this->app->make(Plexus::class)->import($this->placed($this->file(), 100));
        $this->travel(1)->hour();
        $before = DB::table('plexus_versions')->where('id', $existing->getKey())->first();

        $this->send($this->placed($this->file(), 500))->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('version.id', $existing->getKey());

        $after = DB::table('plexus_versions')->where('id', $existing->getKey())->first();
        $this->assertSame($before->layout, $after->layout);
        $this->assertSame($before->updated_at, $after->updated_at);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_a_version_the_import_makes_holds_the_files_positions(): void
    {
        $this->open();
        $this->app->make(Plexus::class)->import($this->placed($this->file(), 100));

        $made = $this->send($this->placed($this->differentGraph($this->file()), 500))->assertCreated();

        $this->assertSame(
            ['reply' => ['x' => 501, 'y' => 510], 'start' => ['x' => 500, 'y' => 500]],
            Version::query()->findOrFail($made->json('version.id'))->positions(),
        );

        Flow::query()->delete();
        $first = $this->send($this->placed($this->file(), 700))->assertCreated();

        $positions = Version::query()->findOrFail($first->json('version.id'))->positions();
        $this->assertSame(['x' => 700, 'y' => 700], $positions['start']);
        $this->assertSame(['x' => 704, 'y' => 740], $positions['answered']);
        $this->assertCount(5, $positions);
    }

    public function test_the_loser_of_two_imports_at_the_same_moment_is_told_to_import_again(): void
    {
        $this->open();
        $this->app->make(Plexus::class)->import($this->file());
        $competing = (array) DB::table('plexus_versions')->first();
        unset($competing['id']);
        $done = false;
        // Another import lands between this one's reading of the highest number and its insert.
        Version::creating(function (Version $version) use (&$done, $competing) {
            if ($done) {
                return;
            }
            $done = true;
            DB::table('plexus_versions')->insert(['number' => $version->number, 'hash' => 'another-import'] + $competing);
        });
        $before = $this->rows();

        $this->send($this->differentGraph($this->file()))->assertStatus(409)
            ->assertExactJson(['message' => 'Another import was made at the same moment: import again.']);

        $this->assertSame($before, $this->rows());
        // Importing again is what the sentence asks, and now it goes through.
        $this->send($this->differentGraph($this->file()))->assertCreated();
    }

    public function test_the_notes_of_readings_of_a_missing_node_reach_the_answer(): void
    {
        $this->open();
        $file = $this->file();
        foreach ($file['version']['graph']['nodes'] as &$node) {
            $node['id'] = $node['id'] === 'decide' ? 'ask' : $node['id'];
        }
        unset($node);
        foreach ($file['version']['graph']['edges'] as &$edge) {
            $edge['from'] = $edge['from'] === 'decide' ? 'ask' : $edge['from'];
            $edge['to'] = $edge['to'] === 'decide' ? 'ask' : $edge['to'];
        }
        unset($edge);

        $this->send($file)->assertCreated()->assertJsonPath('notes', [
            'route reads nodes.decide.structured.kind, and the graph has no node decide.',
            'answered reads nodes.decide.structured.text, and the graph has no node decide.',
        ]);
    }

    public function test_an_exported_file_comes_back_as_the_version_it_was(): void
    {
        $this->open();
        $version = $this->app->make(Plexus::class)->import($this->file());
        $exported = $this->get("/plexus/api/versions/{$version->getKey()}/export")->assertOk();

        $this->submit($exported->getContent())->assertOk()
            ->assertJsonPath('version.id', $version->getKey())
            ->assertJsonPath('created', false);
        $this->assertSame(1, Version::query()->count());
    }

    public static function refusals(): array
    {
        $bad = ['plexus' => 2, 'flow' => ['slug' => 'Bad Slug', 'name' => 'Bad'], 'evaluation' => 'x', 'version' => ['graph' => []]];

        return [
            'a list' => ['[1, 2]', 'The file must be a JSON object.', null],
            'a string' => ['"flow"', 'The file must be a JSON object.', null],
            'a number' => ['7', 'The file must be a JSON object.', null],
            'null' => ['null', 'The file must be a JSON object.', null],
            'nothing' => ['', 'The file must be a JSON object.', null],
            'not JSON' => ['{"plexus":', 'The file must be a JSON object.', null],
            'too deep' => [str_repeat('{"a":', 300).'1'.str_repeat('}', 300), 'The file must be a JSON object.', null],
            'not finite' => ['{"plexus":1,"flow":{"slug":"x","name":"X","settings":{"limits":1e999}}}', 'A number in the file is not finite.', null],
            'an empty object' => ['{}', 'The file was not imported.', [
                'plexus must be 1',
                'flow.slug must be a non-empty string',
                'flow.name must be a non-empty string',
                'version.graph must be an object',
            ]],
            'several problems' => [json_encode($bad), 'The file was not imported.', [
                'plexus must be 1',
                'flow.slug must be lower-case letters and digits in words joined by single hyphens, at most 64 characters',
                'evaluation must be an object',
                'version.graph must be an object',
            ]],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_is_a_422_with_its_sentence_and_stores_nothing(string $body, string $message, ?array $problems): void
    {
        $this->open();
        $before = $this->rows();

        $response = $this->submit($body)->assertStatus(422);

        $this->assertSame($message, $response->json('message'));
        $this->assertSame($problems, $response->json('problems'));
        $this->assertSame($before, $this->rows());
    }

    public function test_a_library_base_the_file_carries_is_held_and_one_the_library_lacks_is_a_422_with_its_sentence(): void
    {
        $this->open();
        $file = $this->file();
        $file['version']['knowledge']['faq'] = ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'Hours.txt', 'text' => 'Nine to five.']]];

        $this->submit(json_encode($file))->assertStatus(201);
        $this->assertTrue(Version::first()->knowledge['faq']['library']);

        $before = $this->rows();
        $file['flow']['slug'] = 'decide-again';
        $file['version']['knowledge']['faq'] = ['driver' => 'in_context', 'library' => true];
        $response = $this->submit(json_encode($file))->assertStatus(422);

        $this->assertSame('The file was not imported.', $response->json('message'));
        $this->assertSame(['knowledge "faq": the library has no documents under that name'], $response->json('problems'));
        $this->assertSame($before, $this->rows());
    }

    public function test_a_body_that_is_not_sent_as_json_is_a_415(): void
    {
        $this->open();
        $before = $this->rows();

        $this->submit(json_encode($this->file()), 'text/plain')->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);

        $this->assertSame($before, $this->rows());
    }

    public function test_one_who_may_not_edit_is_refused_and_nothing_is_stored(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);

        $this->send($this->file())->assertForbidden();

        $this->assertSame(0, Flow::query()->count());
    }

    public function test_one_who_may_not_view_is_refused_before_the_ability_is_asked_and_the_body_read(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);

        $this->submit('not json', 'text/plain')->assertForbidden();
    }

    public function test_the_ability_is_asked_before_the_body_is_read(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);

        $this->submit('not json', 'text/plain')->assertForbidden();
    }

    public function test_the_browsers_import_asks_the_plexus_the_application_bound(): void
    {
        // Fails without: the Plexus class has no importWith(), so a subclass cannot hear the browser's import, which asks the Portable behind it.
        $this->open();
        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'ann@example.test']));
        $asked = new ArrayObject;
        $this->app->instance(Plexus::class, new class($this->app->make(Registry::class), $this->app->make(Portable::class), $this->app->make(Interpreter::class), $asked) extends Plexus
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
        });
        $file = $this->placed($this->file(), 500);

        $response = $this->send($file)->assertCreated();

        $unplaced = $file;
        foreach ($unplaced['version']['graph']['nodes'] as $i => $node) {
            unset($unplaced['version']['graph']['nodes'][$i]['position']);
        }
        $this->assertCount(1, $asked);
        $this->assertSame([$unplaced, false, 'ann@example.test'], $asked[0]);
        $version = Version::query()->sole();
        $response->assertExactJson([
            'flow' => ['slug' => 'decide', 'name' => 'Decide, then act', 'created' => true],
            'version' => ['id' => $version->getKey(), 'number' => 1, 'state' => 'draft', 'hash' => $version->hash],
            'created' => true,
            'notes' => [],
            'evaluation' => null,
        ]);
    }

    public function test_a_request_without_the_csrf_token_is_refused_before_everything_else(): void
    {
        $this->open();
        // Laravel skips the CSRF check only in the testing environment.
        $this->app['env'] = 'production';

        $this->send($this->file())->assertStatus(419);

        $this->assertSame(0, Flow::query()->count());
    }
}
