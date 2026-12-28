<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\DraftsCallers;
use NeuroMomentum\Plexus\Tests\Support\HoldsAToolGone;
use NeuroMomentum\Plexus\Tests\TestCase;

class ActivateEndpointTest extends TestCase
{
    use DraftsCallers;
    use HoldsAToolGone;
    use RefreshDatabase;

    private const RIGHT = [
        ['kind' => 'decline', 'lang' => 'en', 'text' => ''], ['kind' => 'decline', 'lang' => 'en', 'text' => ''], ['kind' => 'decline', 'lang' => 'en', 'text' => ''],
        ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.'], ['kind' => 'answer', 'lang' => 'en', 'text' => 'A flow of 3 steps is quick.'],
    ];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(Registry::class)->version('engine', '0.1.0');
    }

    private function open(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
    }

    /** A version that calls no model, so nothing but its own state stands between it and the active place. */
    private function plain(string $slug = 'support', string $text = 'hello'): Version
    {
        $flow = Flow::query()->where('slug', $slug)->first() ?? Flow::create(['slug' => $slug, 'name' => 'Support']);

        return Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => $text]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->app->make(Registry::class)));
    }

    /** The decide flow, whose agents call a model, with its cases played against the canned answers. */
    private function playedDecide(array $answers = self::RIGHT): Version
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
        $set = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
        $set['runs'] = 1;
        $plexus->cases('decide', $set);
        $this->app->instance(Caller::class, new FakeCaller(...array_map(
            fn (array $structured) => new AgentResult('', $structured, [], 'stop', new Usage('anthropic', 'm1', 1, 1)),
            $answers,
        )));
        $this->app->make(Evaluator::class)->play($version);

        return $version->fresh();
    }

    private function raw(Version $version): array
    {
        return (array) $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->first();
    }

    private function activate(Version|string $version, string $body = '{}', string $type = 'application/json')
    {
        $id = $version instanceof Version ? $version->getKey() : $version;

        return $this->call('POST', "/plexus/api/versions/{$id}/activate", [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    public function test_a_draft_that_calls_no_model_becomes_the_active_version_and_the_one_before_is_retired(): void
    {
        $this->open();
        $one = $this->plain(text: 'one');
        $one->activate();
        $two = $this->plain(text: 'two');

        $this->activate($two)->assertOk()->assertExactJson([
            'version' => ['id' => $two->getKey(), 'number' => 2, 'state' => 'active', 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]],
            'flow' => ['slug' => 'support', 'name' => 'Support', 'active_version' => ['id' => $two->getKey(), 'number' => 2, 'hash' => $two->hash, 'evaluation' => null, 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]]],
            'retired' => ['id' => $one->getKey(), 'number' => 1],
            'callers' => ['active' => 0, 'passed' => 0, 'later' => false],
            'notes' => [],
        ]);

        $this->assertSame('active', $two->fresh()->state);
        $this->assertSame('retired', $one->fresh()->state);
        $this->assertSame($two->getKey(), $two->flow->fresh()->active_version_id);
    }

    public function test_the_active_version_activated_again_answers_as_active_and_retires_nothing(): void
    {
        $this->open();
        $one = $this->plain();
        $one->activate();

        $this->activate($one)->assertOk()->assertExactJson([
            'version' => ['id' => $one->getKey(), 'number' => 1, 'state' => 'active', 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]],
            'flow' => ['slug' => 'support', 'name' => 'Support', 'active_version' => ['id' => $one->getKey(), 'number' => 1, 'hash' => $one->hash, 'evaluation' => null, 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]]],
            'retired' => null,
            'callers' => ['active' => 0, 'passed' => 0, 'later' => false],
            'notes' => [],
        ]);
        $this->assertSame('active', $one->fresh()->state);
    }

    public function test_the_first_version_activated_retires_nothing(): void
    {
        $this->open();
        $one = $this->plain();

        $this->activate($one)->assertOk()->assertJsonPath('retired', null)->assertJsonPath('version.state', 'active');
    }

    public function test_a_version_that_calls_a_model_without_a_pass_is_refused_with_the_rules_sentence_and_nothing_changes(): void
    {
        $this->open();
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
        $before = $this->raw($version);

        $this->activate($version)->assertStatus(409)->assertExactJson([
            'message' => 'A version that calls a model needs a passed evaluation.',
            'notes' => [],
        ]);

        $this->assertSame($before, $this->raw($version));
        $this->assertNull($version->flow->fresh()->active_version_id);
    }

    public function test_a_version_whose_components_changed_is_refused(): void
    {
        $this->open();
        $version = $this->plain();
        $this->app->make(Registry::class)->version('engine', '0.2.0');

        $this->activate($version)->assertStatus(409)->assertExactJson([
            'message' => 'A component this version uses has changed since it was made: draft it again and evaluate it.',
            'notes' => [],
        ]);

        $this->assertSame('draft', $version->fresh()->state);
        $this->assertNull($version->flow->fresh()->active_version_id);
    }

    public function test_a_pass_that_a_later_failure_took_back_is_refused_and_the_note_says_what_was_settled(): void
    {
        $this->open();
        $this->travelTo('2026-11-27 10:00:00');
        $version = $this->playedDecide();
        $this->assertSame('passed', $version->state);
        // A failure that counts, left as a process killed between closing it and settling it would leave it.
        Evaluation::sole()->replicate()->fill(['status' => 'failed', 'finished_at' => now()->addHour()])->save();

        $this->activate($version)->assertStatus(409)->assertExactJson([
            'message' => 'A version that calls a model needs a passed evaluation.',
            'notes' => ['The version was passed and is a draft again: its latest evaluation failed.'],
        ]);

        $version = $version->fresh();
        $this->assertSame('draft', $version->state);
        $this->assertNull($version->passed_at);
        $this->assertNull($version->flow->active_version_id);
    }

    public function test_a_version_this_application_cannot_run_is_refused_with_its_problems(): void
    {
        $this->open();
        $version = $this->plain();
        $graph = $version->graph;
        $graph['nodes'][1]['type'] = 'ghost.type';
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);
        $before = $this->raw($version);

        $response = $this->activate($version)->assertStatus(409);

        $response->assertJsonPath('message', 'This application cannot run version 1, so it cannot be activated here.');
        $this->assertStringContainsString('ghost.type', implode("\n", $response->json('problems')));
        $this->assertSame([], $response->json('notes'));
        $this->assertSame(['message', 'problems', 'notes'], array_keys($response->json()));
        $this->assertSame($before, $this->raw($version));
    }

    public function test_a_version_whose_skill_brings_a_tool_no_longer_registered_is_refused_by_the_route_and_the_console(): void
    {
        $this->open();
        $version = $this->holdingAToolGone($this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true)));
        $before = $this->raw($version);

        $response = $this->activate($version)->assertStatus(409);

        $response->assertJsonPath('message', 'This application cannot run version 1, so it cannot be activated here.');
        $response->assertJsonPath('problems', [self::TOOL_GONE]);
        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])->expectsOutputToContain(self::TOOL_GONE)->assertExitCode(1);
        $this->assertSame($before, $this->raw($version));
        $this->assertNull($version->flow->fresh()->active_version_id);
    }

    public function test_a_version_that_cannot_be_run_says_what_the_request_settled_before_it_was_refused(): void
    {
        $this->open();
        $this->travelTo('2026-11-27 10:00:00');
        $version = $this->playedDecide();
        Evaluation::sole()->replicate()->fill(['status' => 'failed', 'finished_at' => now()->addHour()])->save();
        $graph = $version->graph;
        $graph['nodes'][0]['type'] = 'ghost.type';
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);

        $response = $this->activate($version)->assertStatus(409);

        $response->assertJsonPath('message', 'This application cannot run version 1, so it cannot be activated here.');
        $response->assertJsonPath('notes', ['The version was passed and is a draft again: its latest evaluation failed.']);
        $this->assertStringContainsString('ghost.type', implode("\n", $response->json('problems')));
        $this->assertSame(['message', 'problems', 'notes'], array_keys($response->json()));
        $this->assertSame('draft', $version->fresh()->state);
        $this->assertNull($version->fresh()->passed_at);
    }

    public function test_a_pass_on_a_replaced_case_set_activates_and_says_so(): void
    {
        $this->open();
        $version = $this->playedDecide();
        $set = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1, 'cases' => [$set['cases'][2]]] + $set);

        $this->activate($version)->assertOk()->assertExactJson([
            'version' => ['id' => $version->getKey(), 'number' => 1, 'state' => 'active', 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]],
            'flow' => ['slug' => 'decide', 'name' => $version->flow->name, 'active_version' => ['id' => $version->getKey(), 'number' => 1, 'hash' => $version->hash, 'evaluation' => null, 'documents' => ['behind' => [], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]]]],
            'retired' => null,
            'callers' => ['active' => 0, 'passed' => 0, 'later' => false],
            'notes' => ['The flow\'s case set has been replaced since the evaluation that passed this version.'],
        ]);
    }

    // A guard, passing at once: a check that throws is read as cases that no longer validate (Flow::caseSetOrProblems()),
    // so the version activates under its stored mark and the note says the mark was not checked. It breaks if the
    // host's exception reaches the answer or fails the request, or the mark is given or taken under a set that did not read.
    public function test_a_pass_whose_flows_check_now_throws_activates_under_its_mark_and_says_it_was_not_checked(): void
    {
        $this->open();
        $version = $this->playedDecide();
        $mark = $version->evaluation;
        $this->app->make(Plexus::class)->check('ends_at', fn () => throw new \RuntimeException('The host broke.'));
        Exceptions::fake();

        $response = $this->activate($version)->assertOk();

        $response->assertJsonPath('version.state', 'active');
        $response->assertJsonPath('notes', [Version::CASES_UNREADABLE]);
        $this->assertStringNotContainsString('The host broke.', $response->getContent());
        $this->assertSame('active', $version->fresh()->state);
        $this->assertSame($mark, $version->fresh()->evaluation);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    public function test_a_pass_on_the_case_set_still_stored_says_nothing_of_it(): void
    {
        $this->open();
        $version = $this->playedDecide();

        $this->activate($version)->assertOk()->assertJsonPath('notes', []);
    }

    /** Marks the first plays of the evaluation the version's pass rests on as overruled by the names given (null: none recorded). */
    private function overrule(Version $version, array $names, bool $imported = false): void
    {
        $evaluation = $version->passedBy();
        // In the order the evaluation says its overrules (case, run), so the names come out as given.
        $evaluation->results()->get()->sort(fn ($a, $b) => strcmp($a->case_id, $b->case_id) ?: $a->run_index <=> $b->run_index)->values()->take(count($names))->each(
            fn ($result, $i) => $result->update(['overruled_at' => '2026-12-01 09:00:00', 'overruled_by' => $names[$i], 'overrule_note' => 'Fine.']),
        );
        $evaluation->update(['imported' => $imported]);
    }

    public function test_a_pass_that_rests_on_one_overrule_says_so_in_the_notes(): void
    {
        $this->open();
        $version = $this->playedDecide();
        $this->overrule($version, ['ada@example.com']);

        $this->activate($version)->assertOk()->assertJsonPath('notes', ['Its evaluation passed with 1 play overruled, by ada@example.com.']);
    }

    public function test_two_people_are_joined_in_the_order_first_met_and_each_once(): void
    {
        $this->open();
        $version = $this->playedDecide();
        $this->overrule($version, ['ada@example.com', 'bo@example.com']);

        $this->activate($version)->assertOk()->assertJsonPath('notes', ['Its evaluation passed with 2 plays overruled, by ada@example.com and bo@example.com.']);
    }

    public function test_three_people_are_listed_with_a_comma_and_the_last_after_and_a_repeated_name_once(): void
    {
        $this->open();
        $version = $this->playedDecide();
        $this->overrule($version, ['ada@example.com', 'bo@example.com', 'ada@example.com', 'cy@example.com']);

        $this->activate($version)->assertOk()->assertJsonPath('notes', ['Its evaluation passed with 4 plays overruled, by ada@example.com, bo@example.com and cy@example.com.']);
    }

    public function test_a_name_not_recorded_is_someone_not_named(): void
    {
        $this->open();
        $version = $this->playedDecide();
        $this->overrule($version, [null]);

        $this->activate($version)->assertOk()->assertJsonPath('notes', ['Its evaluation passed with 1 play overruled, by someone not named.']);
    }

    public function test_a_named_and_an_unnamed_overrule_are_both_said(): void
    {
        $this->open();
        $version = $this->playedDecide();
        $this->overrule($version, ['ada@example.com', null]);

        $this->activate($version)->assertOk()->assertJsonPath('notes', ['Its evaluation passed with 2 plays overruled, by ada@example.com and someone not named.']);
    }

    public function test_an_imported_evaluation_says_the_overrules_were_made_elsewhere(): void
    {
        $this->open();
        $version = $this->playedDecide();
        $this->overrule($version, ['ada@example.com', 'ada@example.com'], imported: true);

        $this->activate($version)->assertOk()->assertJsonPath('notes', ['Its evaluation passed with 2 plays overruled elsewhere, by ada@example.com.']);
    }

    public function test_the_overrule_line_comes_after_the_notes_given_today(): void
    {
        $this->open();
        $version = $this->playedDecide();
        $this->overrule($version, ['ada@example.com']);
        $set = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1, 'cases' => [$set['cases'][2]]] + $set);

        $this->activate($version)->assertOk()->assertJsonPath('notes', [
            'The flow\'s case set has been replaced since the evaluation that passed this version.',
            'Its evaluation passed with 1 play overruled, by ada@example.com.',
        ]);
    }

    public function test_no_overrule_and_no_evaluation_add_no_such_note(): void
    {
        $this->open();

        $this->activate($this->plain())->assertOk()->assertJsonPath('notes', []);
    }

    public function test_two_versions_activated_one_after_the_other_leave_one_active(): void
    {
        $this->open();
        $one = $this->plain(text: 'one');
        $two = $this->plain(text: 'two');

        $this->activate($one)->assertOk();
        $this->activate($two)->assertOk()->assertJsonPath('retired.id', $one->getKey());

        $this->assertSame($two->getKey(), $two->flow->fresh()->active_version_id);
        $this->assertSame(['retired', 'active'], [$one->fresh()->state, $two->fresh()->state]);
        $this->assertSame(1, Version::query()->where('state', 'active')->count());
    }

    public function test_the_body_is_not_read(): void
    {
        $this->open();
        $one = $this->plain();

        $this->activate($one, '[1,2,3]')->assertOk();
        $this->activate($one, '')->assertOk();
        $this->activate($one, '{"state": "retired", "version": 99}')->assertOk()->assertJsonPath('version.state', 'active');
    }

    public function test_a_version_that_is_not_there_is_not_found(): void
    {
        $this->open();

        $this->activate('999')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->activate('abc')->assertNotFound();
        $this->activate('99999999999999999999')->assertNotFound();
    }

    public function test_a_body_that_is_not_json_is_refused_before_the_version_is_looked_for(): void
    {
        $this->open();
        $one = $this->plain();

        $this->activate($one, 'x=1', 'text/plain')->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
        $this->activate('999', 'x=1', 'text/plain')->assertStatus(415);
        $this->activate('999', str_repeat(' ', 262145).'{}')->assertNotFound();
        $this->assertSame('draft', $one->fresh()->state);
    }

    public function test_a_request_without_the_csrf_token_is_refused_before_everything_else(): void
    {
        $this->open();
        $one = $this->plain();
        // Laravel skips the CSRF check only in the testing environment.
        $this->app['env'] = 'production';

        $this->activate($one)->assertStatus(419);

        $this->assertSame('draft', $one->fresh()->state);
    }

    public function test_the_gates_are_asked_before_the_version_is_looked_for(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
        $this->activate('999', 'x=1', 'text/plain')->assertForbidden();

        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => false);
        $this->activate('999', 'x=1', 'text/plain')->assertForbidden();
        $this->activate('999')->assertForbidden();
    }

    public function test_it_needs_the_ability_to_activate_and_no_other_stands_in_for_it(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => true);
        $one = $this->plain();

        $this->activate($one)->assertForbidden();
        $this->assertSame('draft', $one->fresh()->state);

        Gate::define('activatePlexus', fn (?Authenticatable $user) => $user !== null && $user->getAuthIdentifier() === 1);
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->activate($one)->assertForbidden();
        $this->actingAs(new GenericUser(['id' => 1]));
        $this->activate($one)->assertOk();
    }

    public function test_with_no_gate_at_all_it_is_forbidden_outside_local_and_open_in_it(): void
    {
        $one = $this->plain();

        $this->app['env'] = 'testing';
        $this->activate($one)->assertForbidden();
        $this->assertSame('draft', $one->fresh()->state);

        $this->app['env'] = 'local';
        // Laravel skips the CSRF check only in the testing environment.
        $this->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\ValidateCsrfToken', 'Illuminate\Foundation\Http\Middleware\PreventRequestForgery']);
        $this->activate($one)->assertOk();
    }

    public function test_the_version_activated_says_whether_its_documents_are_behind_their_source(): void
    {
        $this->open();
        $text = 'one';
        $this->app->make(Registry::class)->source('site', function () use (&$text) {
            return [['name' => 'a.md', 'text' => $text]];
        });
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $version = Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hi']]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->app->make(Registry::class)), ['documents' => ['driver' => 'in_context', 'source' => 'site', 'documents' => [['name' => 'a.md', 'text' => 'one']]]]);
        $text = 'two';

        $response = $this->activate($version)->assertOk();

        $behind = ['behind' => ['documents'], 'unreadable' => [], 'library' => ['behind' => [], 'gone' => []]];
        $this->assertSame($behind, $response->json('version.documents'));
        $this->assertSame($behind, $response->json('flow.active_version.documents'));
    }

    public function test_the_version_activated_says_which_library_copies_are_behind_the_library_or_gone(): void
    {
        $this->open();
        $base = KnowledgeBase::create(['name' => 'faq']);
        KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => 0, 'name' => 'a.md', 'text' => 'now', 'bytes' => 3]);
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $copy = fn (string $text) => ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.md', 'text' => $text]]];
        $version = Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hi']]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->app->make(Registry::class)), ['faq' => $copy('then'), 'removed' => $copy('x')]);

        $response = $this->activate($version)->assertOk();

        $library = ['behind' => ['faq'], 'gone' => ['removed']];
        $this->assertSame($library, $response->json('version.documents.library'));
        $this->assertSame($library, $response->json('flow.active_version.documents.library'));
    }

    public function test_another_way_to_activate_has_no_route_and_is_a_405(): void
    {
        $this->open();
        $one = $this->plain();

        $this->putJson('/plexus/api/versions/'.$one->getKey().'/activate', [])->assertStatus(405);
        $this->deleteJson('/plexus/api/versions/'.$one->getKey().'/activate')->assertStatus(405);
    }

    // Fails without: `callers` in the activation's answer, counting those that call another version than the one activated
    public function test_the_answer_counts_the_callers_that_go_on_calling_another_version(): void
    {
        $this->open();
        $note = $this->flow('customer-note');
        $first = $this->active($note);
        $this->threeCallers('customer-note');
        $second = $this->draft($note, step: 'second');

        $this->activate($second)->assertOk()->assertJsonPath('callers', ['active' => 2, 'passed' => 1, 'later' => false]);

        // One caller takes the second version, and the first is activated again.
        $this->active($this->flow('billing'), ['customer-note']);
        $this->activate($first)->assertOk()->assertJsonPath('callers', ['active' => 1, 'passed' => 0, 'later' => true]);
    }
}
