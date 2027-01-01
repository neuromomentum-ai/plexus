<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Evaluation\Checks;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A flow's case set as those who may export or change it read it, and the counts every reader of the flow is given. */
class CasesReadEndpointTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;

    private const REFUSED = "Reading a flow's cases needs a permission you do not have.";

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->app['env'] = 'testing';
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
    }

    /** The flow `decide` with the fixture's set stored, and the two gates as given. */
    private function withCases(bool $export, bool $change): Flow
    {
        $this->scheduled([$this->entry()]);
        $this->app->make(Plexus::class)->cases('decide', $this->fixture());
        Gate::define('exportPlexus', fn (?Authenticatable $user) => $export);
        Gate::define('casePlexus', fn (?Authenticatable $user) => $change);

        return Flow::bySlug('decide');
    }

    public function test_an_exporter_reads_the_set_whole_with_its_stamp_its_checks_and_its_last_changes(): void
    {
        $flow = $this->withCases(export: true, change: false);

        $answer = $this->getJson('/plexus/api/flows/decide/cases')->assertOk();

        $this->assertSame(['set', 'stamp', 'problems', 'checks', 'judge_fields', 'changes', 'can_change', 'active', 'takes', 'runs_now'], array_keys($answer->json()));
        $this->assertSame($flow->cases, $answer->json('set'));
        $this->assertSame($flow->cases_hash, $answer->json('stamp'));
        $this->assertSame([], $answer->json('problems'));
        $this->assertFalse($answer->json('can_change'));
        $this->assertCount(1, $answer->json('changes'));
        $this->assertSame($flow->caseChanges()->first()->getKey(), $answer->json('changes.0.id'));
        $this->assertSame('code', $answer->json('changes.0.via'));
        $this->assertNull($answer->json('changes.0.hash_before'));
        $this->assertSame($flow->cases_hash, $answer->json('changes.0.hash_after'));
    }

    // Fails without: `takes` of the newest version and `runs_now` of the active one in CaseResource::of()
    public function test_the_set_is_read_with_what_the_newest_version_takes_and_which_version_runs_now(): void
    {
        $flow = $this->withCases(export: true, change: false);
        $fields = [['name' => 'order', 'type' => 'integer', 'required' => true]];
        $this->withInput($flow, $fields);
        $flow->update(['active_version_id' => $this->version->getKey()]);

        $answer = $this->getJson('/plexus/api/flows/decide/cases')->assertOk();

        $this->assertSame(['version' => 2, 'trigger' => 'trigger.schedule', 'source' => null, 'on' => [], 'named' => [], 'fields' => $fields], $answer->json('takes'));
        $this->assertSame(1, $answer->json('runs_now'));
    }

    public function test_one_whom_caseplexus_allows_reads_it_too_and_may_change_it(): void
    {
        $flow = $this->withCases(export: false, change: true);

        $answer = $this->getJson('/plexus/api/flows/decide/cases')->assertOk();

        $this->assertSame($flow->cases, $answer->json('set'));
        $this->assertTrue($answer->json('can_change'));
    }

    public function test_anyone_else_is_refused_with_the_sentence_while_the_flow_s_box_still_counts(): void
    {
        $this->withCases(export: false, change: false);

        $this->getJson('/plexus/api/flows/decide/cases')->assertForbidden()->assertExactJson(['message' => self::REFUSED]);

        $this->assertSame(
            ['count' => 4, 'groups' => 2, 'runs' => 3, 'readable' => true, 'can_read' => false, 'can_change' => false, 'threw' => null],
            $this->getJson('/plexus/api/flows/decide')->assertOk()->json('cases_box'),
        );
    }

    public function test_the_box_says_who_may_read_and_who_may_change(): void
    {
        $this->withCases(export: true, change: false);
        $this->assertSame([true, false], array_values(array_intersect_key($this->getJson('/plexus/api/flows/decide')->json('cases_box'), ['can_read' => 0, 'can_change' => 0])));

        Gate::define('exportPlexus', fn (?Authenticatable $user) => false);
        Gate::define('casePlexus', fn (?Authenticatable $user) => true);
        $this->assertSame([true, true], array_values(array_intersect_key($this->getJson('/plexus/api/flows/decide')->json('cases_box'), ['can_read' => 0, 'can_change' => 0])));
    }

    public function test_an_undefined_gate_is_closed_outside_local_and_open_in_local(): void
    {
        $this->scheduled([$this->entry()]);
        $this->app->make(Plexus::class)->cases('decide', $this->fixture());

        $this->getJson('/plexus/api/flows/decide/cases')->assertForbidden();
        $this->assertFalse($this->getJson('/plexus/api/flows/decide')->json('cases_box.can_read'));

        $this->app['env'] = 'local';
        $this->getJson('/plexus/api/flows/decide/cases')->assertOk();
        $this->assertTrue($this->getJson('/plexus/api/flows/decide')->json('cases_box.can_change'));
    }

    public function test_each_gate_is_asked_once_by_its_own_name_for_the_flow_s_answer_and_for_the_set(): void
    {
        $this->withCases(export: true, change: true);
        $asked = ['exportPlexus' => 0, 'casePlexus' => 0];
        foreach (array_keys($asked) as $ability) {
            Gate::define($ability, function (?Authenticatable $user) use (&$asked, $ability) {
                $asked[$ability]++;

                return true;
            });
        }

        $this->getJson('/plexus/api/flows/decide')->assertOk();
        $this->assertSame(['exportPlexus' => 1, 'casePlexus' => 1], $asked);

        $this->getJson('/plexus/api/flows/decide/cases')->assertOk();
        $this->assertSame(['exportPlexus' => 2, 'casePlexus' => 2], $asked);
    }

    public function test_checks_lists_every_registered_check_by_name_with_what_it_requires(): void
    {
        $this->withCases(export: true, change: false);
        $this->app->make(Plexus::class)->check('a_host_check', fn () => null, ['limit', 'unit']);

        $checks = $this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('checks');

        $names = array_column($checks, 'name');
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names);
        $this->assertContains(['name' => 'a_host_check', 'requires' => ['limit', 'unit'], 'fields' => [], 'validates' => false], $checks);
        $this->assertContains(['name' => 'contains_any', 'requires' => ['phrases'], 'fields' => Checks::FIELDS['contains_any'], 'validates' => true], $checks);
        $this->assertContains(['name' => 'left_by', 'requires' => ['node', 'port'], 'fields' => Checks::FIELDS['left_by'], 'validates' => true], $checks);
        $this->assertContains(['name' => 'is_fixed', 'requires' => [], 'fields' => [], 'validates' => false], $checks);
    }

    // Fails without: the answer's checks carry only name and requires, so no form can be drawn from a check's fields.
    public function test_checks_carry_their_fields_and_whether_they_validate(): void
    {
        $this->withCases(export: true, change: false);

        $byName = array_column($this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('checks'), null, 'name');

        $this->assertTrue($byName['matches_none']['validates']);
        $this->assertSame('Add a pattern', $byName['matches_none']['fields'][0]['add']);
    }

    // Fails without: the answer has no judge_fields, so the judge's model block cannot be drawn.
    public function test_the_answer_says_the_fields_of_the_judges_model(): void
    {
        $this->withCases(export: true, change: false);

        $fields = $this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('judge_fields');

        $this->assertSame(['model', 'provider', 'max_tokens', 'timeout'], array_column($fields, 'key'));
        $this->assertSame('One of the models of Settings.', $fields[0]['help']);
        $this->assertSame('models', $fields[0]['options']);
    }

    // Fails without: the evaluation's judge keeping its own help when a step's is rewritten.
    public function test_the_judge_of_an_evaluation_keeps_its_own_help_and_names_no_group(): void
    {
        $this->withCases(export: true, change: false);

        $read = $this->getJson('/plexus/api/flows/decide/cases')->assertOk();
        $fields = array_column($read->json('judge_fields'), null, 'key');

        $this->assertSame([
            'provider' => 'A provider of config/ai.php. It follows the model where the catalog names the model\'s provider; the SDK\'s default when left at "The SDK\'s default".',
            'max_tokens' => 'An upper bound on the answer\'s length, a positive whole number; the SDK\'s default when left empty.',
            'timeout' => 'Seconds the call may take, from 1 to 600; the SDK\'s default when left empty.',
        ], array_map(fn (array $field) => $field['help'], array_diff_key($fields, ['model' => true])));
        $this->assertSame([], array_column($fields, 'section'));
    }

    public function test_a_stored_set_that_no_longer_reads_is_read_as_stored_with_its_faults(): void
    {
        $flow = $this->withCases(export: true, change: false);
        $set = $flow->cases;
        $set['cases'][0]['checks'][0] = ['use' => 'gone_check'];
        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => json_encode($set)]);

        $answer = $this->getJson('/plexus/api/flows/decide/cases')->assertOk();

        $this->assertSame($set, $answer->json('set'));
        $this->assertSame(['declining-1: check 1 uses gone_check, which is not registered'], $answer->json('problems'));
        $this->assertFalse($this->getJson('/plexus/api/flows/decide')->json('cases_box.readable'));
        $this->assertSame(4, $this->getJson('/plexus/api/flows/decide')->json('cases_box.count'));
    }

    public function test_a_stored_set_whose_check_throws_is_read_with_the_sentence_and_the_exception_reported(): void
    {
        $flow = $this->withCases(export: true, change: false);
        $this->app->make(Plexus::class)->check('sent_nothing_earlier', fn () => throw new \RuntimeException('The host broke.'));
        $set = $flow->cases;
        $set['cases'][0]['checks'][] = ['use' => 'sent_nothing_earlier'];
        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => json_encode($set)]);
        Exceptions::fake();

        $answer = $this->getJson('/plexus/api/flows/decide/cases')->assertOk();

        $this->assertSame(["The check sent_nothing_earlier could not be asked: it failed on the application's side."], $answer->json('problems'));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    public function test_a_flow_whose_stored_cases_use_a_check_that_throws_still_answers_and_its_box_says_so(): void
    {
        $flow = $this->withCases(export: false, change: false);
        $asked = 0;
        $this->app->make(Plexus::class)->check('sent_nothing_earlier', function () use (&$asked) {
            $asked++;
            throw new \RuntimeException('The host broke.');
        });
        $set = $flow->cases;
        $set['cases'][0]['checks'][] = ['use' => 'sent_nothing_earlier'];
        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => json_encode($set)]);
        Exceptions::fake();

        $answer = $this->getJson('/plexus/api/flows/decide')->assertOk();

        $this->assertSame([
            'count' => 4, 'groups' => 2, 'runs' => 3, 'readable' => false, 'can_read' => false, 'can_change' => false,
            'threw' => "The check sent_nothing_earlier could not be asked: it failed on the application's side.",
        ], $answer->json('cases_box'));
        // The flow's own counts and its version's mark read the set as one that does not read here.
        $this->assertSame(['count' => 4, 'runs' => 3, 'readable' => false], $answer->json('flow.cases'));
        $this->assertFalse($answer->json('flow.latest_version.evaluation_checked'));
        // Played once for the answer, and the host's exception reported once.
        $this->assertSame(1, $asked);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');

        // The list of flows, the flow's versions and a version answer too.
        $this->assertFalse(collect($this->getJson('/plexus/api/flows')->assertOk()->json('flows'))->firstWhere('slug', 'decide')['cases']['readable']);
        $this->assertFalse($this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions.0.evaluation_checked'));
        $this->assertFalse($this->getJson('/plexus/api/versions/'.$flow->active_version_id)->assertOk()->json('version.evaluation_checked'));
    }

    public function test_a_flow_whose_stored_cases_use_a_check_whose_validator_throws_still_answers_and_its_box_says_so(): void
    {
        $flow = $this->withCases(export: false, change: false);
        $this->app->make(Plexus::class)->check('picky', fn () => null, ['node'], fn () => throw new \RuntimeException('The host broke.'));
        $set = $flow->cases;
        $set['cases'][0]['checks'][] = ['use' => 'picky', 'node' => 'declined'];
        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => json_encode($set)]);
        Exceptions::fake();

        $answer = $this->getJson('/plexus/api/flows/decide')->assertOk();

        $this->assertFalse($answer->json('cases_box.readable'));
        $this->assertSame("The check picky could not be asked: it failed on the application's side.", $answer->json('cases_box.threw'));
        $this->assertFalse($answer->json('flow.latest_version.evaluation_checked'));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $this->assertFalse($this->getJson('/plexus/api/flows/decide/versions')->assertOk()->json('versions.0.evaluation_checked'));
    }

    public function test_a_flow_whose_stored_cases_read_is_played_once_for_its_answer(): void
    {
        $flow = $this->withCases(export: false, change: false);
        $asked = 0;
        $this->app->make(Plexus::class)->check('sent_nothing_earlier', function () use (&$asked) {
            $asked++;

            return null;
        });
        $set = $flow->cases;
        $set['cases'][0]['checks'][] = ['use' => 'sent_nothing_earlier'];
        $set['cases'][0]['bad'][0]['ended_at'] = 'answered';
        $this->app->make(Plexus::class)->cases('decide', $set);
        $asked = 0;

        $answer = $this->getJson('/plexus/api/flows/decide')->assertOk();

        $this->assertTrue($answer->json('cases_box.readable'));
        $this->assertNull($answer->json('cases_box.threw'));
        $this->assertTrue($answer->json('flow.cases.readable'));
        $this->assertTrue($answer->json('flow.latest_version.evaluation_checked'));
        // Its two examples played for the box, the flow's counts and the version's mark together; the latest counting
        // evaluation is looked for by the model's own read, which plays them again.
        $this->assertSame(4, $asked);
    }

    public function test_a_flow_with_no_set_is_read_as_none_and_counted_as_none(): void
    {
        $this->scheduled([$this->entry()]);
        Gate::define('exportPlexus', fn (?Authenticatable $user) => true);

        $this->assertSame(
            ['set' => null, 'stamp' => null, 'problems' => [], 'changes' => []],
            array_intersect_key($this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json(), ['set' => 0, 'stamp' => 0, 'problems' => 0, 'changes' => 0]),
        );
        $this->assertSame(
            ['count' => 0, 'groups' => 0, 'runs' => null, 'readable' => true, 'can_read' => true, 'can_change' => false, 'threw' => null],
            $this->getJson('/plexus/api/flows/decide')->json('cases_box'),
        );
    }

    public function test_the_last_three_changes_are_given_newest_first_with_who_made_them(): void
    {
        $this->withCases(export: true, change: false);
        foreach ([4, 5, 6] as $runs) {
            SettingsAuthor::as('dashboard', 'ada@example.com', fn () => $this->app->make(Plexus::class)->cases('decide', ['runs' => $runs] + $this->fixture()));
        }

        $changes = $this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('changes');

        $this->assertCount(3, $changes);
        $this->assertSame(Flow::bySlug('decide')->cases_hash, $changes[0]['hash_after']);
        $this->assertSame($changes[1]['hash_after'], $changes[0]['hash_before']);
        $this->assertSame(['dashboard', 'ada@example.com'], [$changes[0]['via'], $changes[0]['actor']]);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $changes[0]['at']);
        $this->assertGreaterThan($changes[1]['id'], $changes[0]['id']);
    }

    /** The active version marked passed by an evaluation made on the set whose hash is $hash. */
    private function passedOn(Flow $flow, string $hash): Evaluation
    {
        $version = $flow->activeVersion()->firstOrFail();
        $evaluation = Evaluation::create([
            'flow_id' => $flow->getKey(), 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => $hash, 'status' => 'passed', 'runs' => 3,
            'started_at' => '2026-11-28 08:00:00', 'finished_at' => '2026-11-28 09:00:00',
        ]);
        $version->update(['state' => 'passed', 'passed_at' => now(), 'evaluation' => ['evaluation' => $evaluation->getKey(), 'hash' => $version->hash, 'passed' => true]]);

        return $evaluation;
    }

    public function test_active_says_the_active_version_s_passing_evaluation_was_made_on_this_set(): void
    {
        $flow = $this->withCases(export: true, change: false);
        $this->passedOn($flow, $flow->cases_hash);

        $this->assertSame(['version' => 1, 'on_this_set' => true], $this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('active'));
    }

    public function test_active_says_the_active_version_s_passing_evaluation_was_made_on_an_earlier_set(): void
    {
        $flow = $this->withCases(export: true, change: false);
        $this->passedOn($flow, $flow->cases_hash);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 4] + $this->fixture());

        $this->assertSame(['version' => 1, 'on_this_set' => false], $this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('active'));
    }

    public function test_active_does_not_tell_which_set_when_the_flow_holds_none(): void
    {
        $flow = $this->withCases(export: true, change: false);
        $this->passedOn($flow, $flow->cases_hash);
        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => null, 'cases_hash' => null]);

        $this->assertSame(['version' => 1, 'on_this_set' => null], $this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('active'));
    }

    public function test_active_is_null_with_no_passing_evaluation_or_no_active_version(): void
    {
        $flow = $this->withCases(export: true, change: false);
        $this->assertNull($this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('active'));

        // A mark naming an evaluation that no longer passes rests on nothing.
        $this->passedOn($flow, $flow->cases_hash)->update(['status' => 'failed']);
        $this->assertNull($this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('active'));

        $flow->update(['active_version_id' => null]);
        $this->assertNull($this->getJson('/plexus/api/flows/decide/cases')->assertOk()->json('active'));
    }

    public function test_an_unknown_flow_is_not_found_and_a_closed_viewing_gate_refuses_first(): void
    {
        $this->withCases(export: true, change: true);

        $this->getJson('/plexus/api/flows/nowhere/cases')->assertNotFound();

        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        $this->getJson('/plexus/api/flows/decide/cases')->assertForbidden();
    }

    // Fails without: the abilities asked before the flow is looked for, so a 404 does not tell which slugs exist
    public function test_one_without_the_ability_is_refused_for_an_unknown_flow_and_not_told_it_is_not_there(): void
    {
        $this->withCases(export: false, change: false);

        foreach (['/plexus/api/flows/nowhere/cases', '/plexus/api/flows/nowhere/case-changes'] as $uri) {
            $this->getJson($uri)->assertForbidden()->assertExactJson(['message' => self::REFUSED]);
        }
        $this->postJson('/plexus/api/flows/nowhere/cases/try', [])->assertForbidden()->assertExactJson(['message' => self::REFUSED]);
    }
}
