<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A case's checks tried against its examples, by the rules a save uses, with nothing stored. */
class CaseTryEndpointTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

    private const URI = '/plexus/api/flows/decide/cases/try';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'testing';
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('exportPlexus', fn (?Authenticatable $user) => false);
        Gate::define('casePlexus', fn (?Authenticatable $user) => true);
        $this->scheduled([$this->entry()]);
        $this->app->make(Plexus::class)->cases('decide', $this->fixture());
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
    }

    /** The fixture's case answering-2 (ends at answered, no new numbers), with $change over it. */
    private function answering(array $change = []): array
    {
        return $change + $this->fixture()['cases'][3];
    }

    private function tried(array $body): TestResponse
    {
        return $this->postJson(self::URI, $body);
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table, in primary key order */
    private function rows(): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_'))->sort()->values();
        $this->assertNotEmpty($tables);

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    public function test_a_sound_case_whose_examples_do_what_they_should_is_ok(): void
    {
        $answer = $this->tried(['case' => $this->answering(), 'original_id' => 'answering-2'])->assertOk();

        $this->assertSame(['ok', 'problems', 'examples'], array_keys($answer->json()));
        $this->assertTrue($answer->json('ok'));
        $this->assertStringContainsString('"problems":{}', $answer->getContent());
        $this->assertSame([
            ['kind' => 'good', 'index' => 0, 'does' => true, 'why' => null],
            ['kind' => 'bad', 'index' => 0, 'does' => true, 'why' => 'no_new_numbers: the text holds numbers no turn does: 14'],
        ], $answer->json('examples'));
    }

    public function test_each_example_is_played_and_marked_with_the_checks_reason(): void
    {
        $case = $this->answering([
            'good' => [
                ['text' => 'It reads up to 50 files.', 'ended_at' => 'answered'],
                ['text' => 'A flow of 3 steps is quick.', 'ended_at' => 'answered'],
                ['text' => 'A flow of 3 steps is quick.', 'ended_at' => 'declined'],
            ],
        ]);

        $answer = $this->tried(['case' => $case, 'original_id' => 'answering-2'])->assertOk();

        $this->assertFalse($answer->json('ok'));
        $this->assertStringContainsString('"problems":{}', $answer->getContent());
        $this->assertSame([
            ['kind' => 'good', 'index' => 0, 'does' => false, 'why' => 'no_new_numbers: the text holds numbers no turn does: 50'],
            ['kind' => 'good', 'index' => 1, 'does' => true, 'why' => null],
            ['kind' => 'good', 'index' => 2, 'does' => false, 'why' => 'ends_at: the run ended at declined, not answered'],
            ['kind' => 'bad', 'index' => 0, 'does' => true, 'why' => 'no_new_numbers: the text holds numbers no turn does: 14'],
        ], $answer->json('examples'));
    }

    public function test_a_bad_example_that_passes_says_it_proves_nothing(): void
    {
        $case = $this->answering(['bad' => [['text' => 'It takes 3 seconds.', 'ended_at' => 'answered']]]);

        $answer = $this->tried(['case' => $case, 'original_id' => 'answering-2'])->assertOk();

        $this->assertFalse($answer->json('ok'));
        $this->assertSame(
            ['kind' => 'bad', 'index' => 0, 'does' => false, 'why' => 'Passes its checks, so it proves nothing.'],
            $answer->json('examples.1'),
        );
    }

    public function test_an_id_another_case_holds_is_a_fault_unless_it_is_the_case_s_own(): void
    {
        $case = $this->answering(['id' => 'declining-1']);

        $answer = $this->tried(['case' => $case])->assertOk();
        $this->assertFalse($answer->json('ok'));
        $this->assertSame(['id' => ['declining-1: the id is used twice']], $answer->json('problems'));
        // The id is the case's own fault: its examples are played still, as the rules play them.
        $this->assertCount(2, $answer->json('examples'));

        $this->assertSame(['id' => ['Declining-1: the id is used twice']], $this->tried(['case' => $this->answering(['id' => 'Declining-1'])])->json('problems'));
        $this->assertSame(['id' => ['answering-2: the id is used twice']], $this->tried(['case' => $this->answering(), 'original_id' => 'answering-1'])->json('problems'));

        $this->assertTrue($this->tried(['case' => $case, 'original_id' => 'declining-1'])->assertOk()->json('ok'));
        $this->assertTrue($this->tried(['case' => $this->answering(['id' => 'answering-3'])])->assertOk()->json('ok'));
        $this->assertTrue($this->tried(['case' => $this->answering(['id' => 'answering-3']), 'original_id' => 'answering-2'])->json('ok'));
        $this->assertFalse($this->tried(['case' => $this->answering(), 'original_id' => null])->json('ok'));
    }

    public function test_a_group_the_stored_set_does_not_have_is_a_fault_and_the_examples_wait_for_a_sound_case(): void
    {
        $answer = $this->tried(['case' => $this->answering(['group' => 'ghost']), 'original_id' => 'answering-2'])->assertOk();

        $this->assertFalse($answer->json('ok'));
        $this->assertSame(['group' => ['answering-2: group ghost is not one of the groups']], $answer->json('problems'));
        $this->assertSame([], $answer->json('examples'));
    }

    public function test_an_empty_group_is_said_as_none_as_a_missing_one_is(): void
    {
        $empty = $this->tried(['case' => $this->answering(['group' => '']), 'original_id' => 'answering-2'])->assertOk();
        $missing = $this->answering();
        unset($missing['group']);

        $this->assertSame(['group' => ['answering-2: group (none) is not one of the groups']], $empty->json('problems'));
        $this->assertSame($empty->json('problems'), $this->tried(['case' => $missing, 'original_id' => 'answering-2'])->json('problems'));
    }

    public function test_faults_are_grouped_by_field_each_list_an_object_keyed_by_index(): void
    {
        $case = $this->answering([
            'turns' => [42, 'Fine.'],
            'checks' => [['use' => 'contains_any', 'phrases' => 'documents'], ['use' => 'gone_check'], ['use' => 'left_by']],
            'good' => [7],
            'bad' => ['Fine.', []],
        ]);

        $answer = $this->tried(['case' => $case, 'original_id' => 'answering-2'])->assertOk();

        $this->assertFalse($answer->json('ok'));
        $this->assertSame([
            'turns' => ['0' => ['answering-2: turn 1 must be a non-empty string or an object']],
            'checks' => [
                '0' => ['phrases' => ['answering-2: check 1 (contains_any) phrases must be a non-empty list of strings']],
                '1' => ['use' => ['answering-2: check 2 uses gone_check, which is not registered']],
                '2' => ['node' => ['answering-2: check 3 (left_by) needs node'], 'port' => ['answering-2: check 3 (left_by) needs port']],
            ],
            'good' => ['0' => ['answering-2: good example 1 must be a string or an object']],
            'bad' => ['1' => ['answering-2: bad example 2 must be a string or an object']],
        ], $answer->json('problems'));
        // Index 0 is an object's key, never the first item of a JSON array.
        $this->assertStringContainsString('"turns":{"0":[', $answer->getContent());
        $this->assertStringContainsString('"checks":{"0":{"phrases":[', $answer->getContent());
        $this->assertStringContainsString('"good":{"0":[', $answer->getContent());
        $this->assertSame([], $answer->json('examples'));
    }

    public function test_a_fault_of_the_whole_case_goes_under_set(): void
    {
        $answer = $this->tried(['case' => ['id' => 'answering-3', 'group' => 'answering', 'turns' => [], 'checks' => [['use' => 'is_fixed']], 'good' => ['Fine.'], 'bad' => ['Fine.']]])->assertOk();

        $this->assertSame(['set' => ['answering-3: has no turns']], $answer->json('problems'));
    }

    public function test_a_check_that_throws_is_answered_with_its_sentence_and_reported(): void
    {
        $this->app->make(Plexus::class)->check('sent_nothing_earlier', fn () => throw new \RuntimeException('The host broke.'));
        Exceptions::fake();

        $this->tried(['case' => $this->answering(['checks' => [['use' => 'sent_nothing_earlier']]]), 'original_id' => 'answering-2'])
            ->assertStatus(422)
            ->assertExactJson(['message' => "The check sent_nothing_earlier could not be asked: it failed on the application's side."]);

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    public function test_a_check_whose_validator_throws_is_answered_with_its_sentence_and_reported(): void
    {
        $this->app->make(Plexus::class)->check('picky', fn () => null, ['node'], fn () => throw new \RuntimeException('The host broke.'));
        Exceptions::fake();

        $this->tried(['case' => $this->answering(['checks' => [['use' => 'picky', 'node' => 'answered']]]), 'original_id' => 'answering-2'])
            ->assertStatus(422)
            ->assertExactJson(['message' => "The check picky could not be asked: it failed on the application's side."]);

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    public function test_a_try_writes_nothing(): void
    {
        $this->app->make(Plexus::class)->check('sent_nothing_earlier', fn () => throw new \RuntimeException('The host broke.'));
        Exceptions::fake();
        $before = $this->rows();
        $writing = [];
        DB::listen(function (QueryExecuted $query) use (&$writing) {
            if (! preg_match('/^\s*select\b/i', $query->sql)) {
                $writing[] = $query->sql;
            }
        });

        $this->tried(['case' => $this->answering(), 'original_id' => 'answering-2'])->assertOk();
        $this->tried(['case' => $this->answering(['id' => 'new-one', 'bad' => ['Fine.']])])->assertOk();
        $this->tried(['case' => $this->answering(['group' => 'ghost'])])->assertOk();
        $this->tried(['case' => $this->answering(['checks' => [['use' => 'sent_nothing_earlier']]])])->assertStatus(422);

        $this->assertSame([], $writing, 'A try ran a statement that is not a select: '.($writing[0] ?? ''));
        $this->assertSame($before, $this->rows());
    }

    public function test_a_flow_with_no_set_judges_the_group_against_none(): void
    {
        $this->scheduled([$this->entry()], slug: 'empty');

        $answer = $this->postJson('/plexus/api/flows/empty/cases/try', ['case' => $this->answering()])->assertOk();

        $this->assertSame(['group' => ['answering-2: group answering is not one of the groups']], $answer->json('problems'));
    }

    public function test_a_flow_with_no_set_judges_the_group_against_the_groups_the_body_gives(): void
    {
        $this->scheduled([$this->entry()], slug: 'empty');
        $uri = '/plexus/api/flows/empty/cases/try';

        $answer = $this->postJson($uri, ['case' => $this->answering(), 'groups' => ['answering' => ['kind' => 'quality']]])->assertOk();

        $this->assertTrue($answer->json('ok'));
        $this->assertStringContainsString('"problems":{}', $answer->getContent());
        $this->assertCount(2, $answer->json('examples'));

        $this->assertSame(
            ['group' => ['answering-2: group answering is not one of the groups']],
            $this->postJson($uri, ['case' => $this->answering(), 'groups' => ['declining' => ['kind' => 'safety']]])->assertOk()->json('problems'),
        );
        $this->postJson($uri, ['case' => $this->answering(), 'groups' => ['answering']])
            ->assertStatus(422)->assertExactJson(['message' => 'groups must be an object, or left out.']);
        $this->postJson($uri, ['case' => $this->answering(), 'groups' => 'answering'])
            ->assertStatus(422)->assertExactJson(['message' => 'groups must be an object, or left out.']);
    }

    public function test_groups_sent_for_a_flow_that_has_a_set_are_refused_as_an_unknown_key(): void
    {
        $this->tried(['case' => $this->answering(), 'original_id' => 'answering-2', 'groups' => ['answering' => ['kind' => 'quality']]])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'The case has problems.', 'problems' => ['set' => ['groups is not a known key when the flow has a case set']]]);
    }

    public function test_a_stored_set_that_no_longer_reads_still_lets_a_case_be_tried(): void
    {
        $set = json_decode(DB::table('plexus_flows')->where('slug', 'decide')->value('cases'), true);
        $set['cases'][0]['checks'][0] = ['use' => 'gone_check'];
        DB::table('plexus_flows')->where('slug', 'decide')->update(['cases' => json_encode($set)]);

        $this->assertTrue($this->tried(['case' => $this->answering(), 'original_id' => 'answering-2'])->assertOk()->json('ok'));
    }

    public function test_only_those_who_may_export_or_change_the_cases_may_try_one(): void
    {
        Gate::define('casePlexus', fn (?Authenticatable $user) => false);
        $this->tried(['case' => $this->answering()])->assertForbidden()
            ->assertExactJson(['message' => "Reading a flow's cases needs a permission you do not have."]);

        Gate::define('exportPlexus', fn (?Authenticatable $user) => true);
        $this->tried(['case' => $this->answering(), 'original_id' => 'answering-2'])->assertOk();

        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        $this->tried(['case' => $this->answering()])->assertForbidden();
    }

    public function test_the_body_is_guarded_and_the_flow_must_exist(): void
    {
        $this->postJson('/plexus/api/flows/nowhere/cases/try', ['case' => $this->answering()])->assertNotFound();
        $this->post(self::URI, ['case' => 'x'], ['Accept' => 'application/json'])->assertStatus(415);
        $this->call('POST', self::URI, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '[1]')->assertStatus(422);
        $this->tried(['case' => 'x'])->assertStatus(422)->assertExactJson(['message' => 'case must be an object.']);
        $this->tried(['case' => ['x']])->assertStatus(422)->assertExactJson(['message' => 'case must be an object.']);
        $this->tried(['original_id' => null])->assertStatus(422)->assertExactJson(['message' => 'case must be an object.']);
        $this->tried(['case' => $this->answering(), 'original_id' => 7])->assertStatus(422)->assertExactJson(['message' => "original_id must be a case's id, or null."]);
    }

    // Fails without: the flow looked for before the body is read (CasesController)
    public function test_an_unknown_flow_with_a_body_that_is_not_json_is_a_404(): void
    {
        $this->post('/plexus/api/flows/nowhere/cases/try', ['case' => 'x'], ['Accept' => 'application/json'])
            ->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }
}
