<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Tests\Support\RecordsChecks;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\ReadFeed;

/** A flow's case set changed one case at a time, or by its own fields, under casePlexus and from the stamp the page read. */
class CasesWritingEndpointTest extends TestCase
{
    use RecordsChecks;
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;

    private const STALE = 'The cases of this flow have been changed since the page read them: read them again.';

    private const CASE_UNSOUND = 'The case has problems.';

    private const SET_UNSOUND = 'The set has problems.';

    private const NONE = 'This flow has no case set yet: give it runs and groups first.';

    private const LAST = 'A case set needs at least one case.';

    private const UNREADABLE = "The flow's stored cases no longer read here, so none can be saved from this page: register the checks they use again, or set them right with php artisan plexus:cases.";

    private const THREW = "The check sent_nothing_earlier could not be asked: it failed on the application's side.";

    private const URI = '/plexus/api/flows/decide';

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

    private function stamp(string $slug = 'decide'): ?string
    {
        return Flow::bySlug($slug)->cases_hash;
    }

    /** The cases column as stored, decoded; null when there is none. */
    private function stored(string $slug = 'decide'): ?array
    {
        $raw = DB::table('plexus_flows')->where('slug', $slug)->value('cases');

        return $raw === null ? null : json_decode($raw, true);
    }

    /** The set as the rules store it. */
    private function normal(array $set): array
    {
        return CaseSet::fromArray($set, $this->app->make(Registry::class))->toArray();
    }

    private function changes(): int
    {
        return DB::table('plexus_case_changes')->count();
    }

    private function saveCase(string $id, array $body, string $slug = 'decide'): TestResponse
    {
        return $this->putJson("/plexus/api/flows/{$slug}/cases/".rawurlencode($id), $body);
    }

    private function addCase(array $body, string $slug = 'decide'): TestResponse
    {
        return $this->postJson("/plexus/api/flows/{$slug}/cases", $body);
    }

    private function deleteCase(string $id, array $body, string $slug = 'decide'): TestResponse
    {
        return $this->deleteJson("/plexus/api/flows/{$slug}/cases/".rawurlencode($id), $body);
    }

    private function setFields(array $body, string $slug = 'decide'): TestResponse
    {
        return $this->putJson("/plexus/api/flows/{$slug}/cases-set", $body);
    }

    /** @return list<TestResponse> each of the four writes, from this stamp, each sound against the fixture's set */
    private function everyWrite(?string $stamp): array
    {
        $set = $this->fixture();

        return [
            $this->saveCase('answering-2', ['case' => $this->answering(['turns' => ['How long do 3 steps take?']]), 'stamp' => $stamp]),
            $this->addCase(['case' => $this->answering(['id' => 'answering-3']), 'stamp' => $stamp]),
            $this->deleteCase('declining-2', ['stamp' => $stamp]),
            $this->setFields(['runs' => 4, 'groups' => $set['groups'], 'judge' => null, 'stamp' => $stamp]),
        ];
    }

    public function test_a_case_is_saved_in_its_place_and_answered_with_the_new_stamp(): void
    {
        $case = $this->answering(['good' => [['text' => 'A flow of 3 steps takes a moment.', 'ended_at' => 'answered']]]);

        $answer = $this->saveCase('answering-2', ['case' => $case, 'stamp' => $this->stamp()])->assertOk();

        $expected = $this->fixture();
        $expected['cases'][3] = $case;
        $this->assertSameStored($this->normal($expected), $this->stored());
        $this->assertSame(['saved' => true, 'stamp' => $this->stamp()], $answer->json());
        $this->assertSame(CaseSet::fromArray($expected, $this->app->make(Registry::class))->hash(), $answer->json('stamp'));
    }

    public function test_a_case_may_be_renamed_and_is_then_found_by_its_new_id(): void
    {
        $this->saveCase('answering-2', ['case' => $this->answering(['id' => 'answering.3']), 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame(['declining-1', 'declining-2', 'answering-1', 'answering.3'], array_column($this->stored()['cases'], 'id'));

        $this->saveCase('answering.3', ['case' => $this->answering(['id' => 'answering.3', 'turns' => ['How long are 3 steps?']]), 'stamp' => $this->stamp()])->assertOk();
        $this->assertSame([['text' => 'How long are 3 steps?']], $this->stored()['cases'][3]['turns']);
    }

    public function test_a_case_is_added_after_the_last(): void
    {
        $case = $this->answering(['id' => 'answering-3']);

        $answer = $this->addCase(['case' => $case, 'stamp' => $this->stamp()])->assertOk();

        $expected = $this->fixture();
        $expected['cases'][] = $case;
        $this->assertSameStored($this->normal($expected), $this->stored());
        $this->assertSame(['saved' => true, 'stamp' => $this->stamp()], $answer->json());
    }

    public function test_a_case_is_deleted_and_the_others_keep_their_order(): void
    {
        $answer = $this->deleteCase('declining-2', ['stamp' => $this->stamp()])->assertOk();

        $this->assertSame(['declining-1', 'answering-1', 'answering-2'], array_column($this->stored()['cases'], 'id'));
        $this->assertSame(['saved' => true, 'stamp' => $this->stamp()], $answer->json());
    }

    public function test_the_last_case_cannot_be_deleted(): void
    {
        $set = $this->fixture();
        $set['cases'] = [$set['cases'][0]];
        $this->app->make(Plexus::class)->cases('decide', $set);
        $before = $this->stored();
        $changes = $this->changes();

        $this->deleteCase('declining-1', ['stamp' => $this->stamp()])
            ->assertStatus(422)->assertExactJson(['message' => self::LAST]);

        $this->assertSame($before, $this->stored());
        $this->assertSame($changes, $this->changes());
    }

    public function test_an_id_not_in_the_set_is_404_with_its_sentence(): void
    {
        $before = $this->stored();

        $this->saveCase('ghost', ['case' => $this->answering(['id' => 'ghost']), 'stamp' => $this->stamp()])
            ->assertNotFound()->assertExactJson(['message' => "There is no case ghost in this flow's set."]);
        $this->deleteCase('ghost', ['stamp' => $this->stamp()])
            ->assertNotFound()->assertExactJson(['message' => "There is no case ghost in this flow's set."]);
        // The id as stored, exactly.
        $this->deleteCase('Answering-2', ['stamp' => $this->stamp()])
            ->assertNotFound()->assertExactJson(['message' => "There is no case Answering-2 in this flow's set."]);

        $this->assertSame($before, $this->stored());
    }

    public function test_the_set_s_fields_are_saved_and_its_cases_kept(): void
    {
        $set = $this->fixture();
        $groups = $set['groups'] + ['spare' => ['kind' => 'quality', 'threshold' => 0.5]];
        $judge = ['model' => 'm1', 'instructions' => 'Flag a made-up number.', 'timeout' => 60];

        $answer = $this->setFields(['runs' => 7, 'groups' => $groups, 'judge' => $judge, 'stamp' => $this->stamp()])->assertOk();

        $this->assertSameStored($this->normal(['runs' => 7, 'groups' => $groups, 'judge' => $judge, 'cases' => $set['cases']]), $this->stored());
        $this->assertSame(['saved' => true, 'stamp' => $this->stamp()], $answer->json());

        // A null judge removes it.
        $this->setFields(['runs' => 7, 'groups' => $groups, 'judge' => null, 'stamp' => $this->stamp()])->assertOk();
        $this->assertArrayNotHasKey('judge', $this->stored());
        $this->assertSameStored($this->normal($set)['cases'], $this->stored()['cases']);
    }

    public function test_the_set_s_fields_send_a_judge_back_as_the_browser_read_it_so_a_whole_float_in_it_is_stored_without_its_fraction(): void
    {
        $set = $this->fixture();
        $judge = ['model' => 'm1', 'instructions' => 'Flag a made-up number.', 'options' => ['temperature' => 1.0]];
        $this->app->make(Plexus::class)->cases('decide', ['judge' => $judge] + $set);
        $raw = fn () => json_decode((string) DB::table('plexus_flows')->where('slug', 'decide')->value('cases'), false);
        $this->assertSame(1.0, $raw()->judge->options->temperature);

        // A browser reads 1.0 as 1 and sends 1.
        $judge['options']['temperature'] = 1;
        $this->setFields(['runs' => $set['runs'], 'groups' => $set['groups'], 'judge' => $judge, 'stamp' => $this->stamp()])->assertOk();

        if (! $this->databaseComparesNumbersByValue()) {
            $this->assertSame(1, $raw()->judge->options->temperature);
            $this->assertSame(1, Flow::bySlug('decide')->cases['judge']['options']['temperature']);
        }
    }

    public function test_the_set_s_faults_are_grouped_by_field(): void
    {
        $before = $this->stored();

        $answer = $this->setFields([
            'runs' => 30,
            'groups' => $this->fixture()['groups'] + ['spare' => ['kind' => 'bulk']],
            'judge' => ['model' => 'm1'],
            'stamp' => $this->stamp(),
        ])->assertStatus(422);

        $this->assertSame(['message' => self::SET_UNSOUND, 'problems' => [
            'runs' => ['runs must be an integer from 1 to 20'],
            'groups' => ['spare' => [
                'kind' => ['groups.spare.kind must be safety or quality'],
                'threshold' => ['groups.spare.threshold must be a number above 0 and at most 1'],
            ]],
            'judge' => ['instructions' => ['judge.instructions must be a non-empty string']],
        ]], $answer->json());
        $this->assertSame($before, $this->stored());
    }

    public function test_a_group_a_case_still_uses_cannot_be_removed(): void
    {
        $before = $this->stored();

        $this->setFields(['runs' => 3, 'groups' => ['declining' => ['kind' => 'safety']], 'judge' => null, 'stamp' => $this->stamp()])
            ->assertStatus(422)
            ->assertExactJson(['message' => self::SET_UNSOUND, 'problems' => ['set' => [
                'answering-1: group answering is not one of the groups',
                'answering-2: group answering is not one of the groups',
            ]]]);

        $this->assertSame($before, $this->stored());
    }

    public function test_a_flow_with_no_set_is_given_its_first_set_with_its_first_case(): void
    {
        $this->scheduled([$this->entry()], slug: 'empty');
        $groups = ['answering' => ['kind' => 'quality']];

        $answer = $this->setFields(['runs' => 2, 'groups' => $groups, 'judge' => null, 'case' => $this->answering(), 'stamp' => null], 'empty')->assertOk();

        $this->assertSameStored($this->normal(['runs' => 2, 'groups' => $groups, 'cases' => [$this->answering()]]), $this->stored('empty'));
        $this->assertSame(['saved' => true, 'stamp' => $this->stamp('empty')], $answer->json());
        $change = Flow::bySlug('empty')->caseChanges()->first();
        $this->assertNull($change->hash_before);
        $this->assertSame($this->stamp('empty'), $change->hash_after);
    }

    public function test_the_first_set_s_case_is_faulted_by_its_fields_and_a_set_without_one_is_refused(): void
    {
        $this->scheduled([$this->entry()], slug: 'empty');
        $groups = ['answering' => ['kind' => 'quality']];

        $answer = $this->setFields(['runs' => 2, 'groups' => $groups, 'judge' => null, 'case' => $this->answering(['group' => 'ghost', 'turns' => [42]]), 'stamp' => null], 'empty')
            ->assertStatus(422);
        $this->assertSame(['message' => self::SET_UNSOUND, 'problems' => [
            'group' => ['answering-2: group ghost is not one of the groups'],
            'turns' => ['0' => ['answering-2: turn 1 must be a non-empty string or an object']],
        ]], $answer->json());
        $this->assertStringContainsString('"turns":{"0":[', $answer->getContent());

        $this->setFields(['runs' => 2, 'groups' => $groups, 'judge' => null, 'stamp' => null], 'empty')
            ->assertStatus(422)
            ->assertExactJson(['message' => self::SET_UNSOUND, 'problems' => ['set' => ['cases must be a non-empty list']]]);

        $this->assertNull($this->stored('empty'));
        $this->assertSame(0, Flow::bySlug('empty')->caseChanges()->count());
    }

    public function test_a_case_cannot_be_added_to_a_flow_with_no_set(): void
    {
        $this->scheduled([$this->entry()], slug: 'empty');

        $this->addCase(['case' => $this->answering(), 'stamp' => null], 'empty')
            ->assertStatus(422)->assertExactJson(['message' => self::NONE]);
        $this->saveCase('answering-2', ['case' => $this->answering(), 'stamp' => null], 'empty')
            ->assertNotFound()->assertExactJson(['message' => "There is no case answering-2 in this flow's set."]);

        $this->assertNull($this->stored('empty'));
    }

    public function test_a_case_sent_with_the_set_s_fields_when_a_set_exists_is_refused_as_an_unknown_key(): void
    {
        $before = $this->stored();
        $changes = $this->changes();
        $groups = $this->fixture()['groups'];

        $this->setFields(['runs' => 3, 'groups' => $groups, 'judge' => null, 'case' => $this->answering(['id' => 'answering-3']), 'stamp' => $this->stamp()])
            ->assertStatus(422)
            ->assertExactJson(['message' => self::SET_UNSOUND, 'problems' => ['set' => ['case is not a known key when the flow has a case set']]]);
        $this->setFields(['runs' => 3, 'groups' => $groups, 'judge' => null, 'colour' => 'red', 'stamp' => $this->stamp()])
            ->assertStatus(422)
            ->assertExactJson(['message' => self::SET_UNSOUND, 'problems' => ['set' => ['colour is not a known key']]]);

        $this->assertSame($before, $this->stored());
        $this->assertSame($changes, $this->changes());
    }

    public function test_a_stale_stamp_is_answered_409_and_nothing_is_written(): void
    {
        $stale = $this->stamp();
        $set = $this->fixture();
        $set['runs'] = 9;
        $this->app->make(Plexus::class)->cases('decide', $set);
        $before = $this->stored();
        $changes = $this->changes();

        foreach ([...$this->everyWrite($stale), ...$this->everyWrite(null)] as $answer) {
            $answer->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        }

        $this->assertSame($before, $this->stored());
        $this->assertSame($changes, $this->changes());

        // A stamp given to a flow that has no set is stale too: the page read a set that is gone.
        $this->scheduled([$this->entry()], slug: 'empty');
        $this->addCase(['case' => $this->answering(), 'stamp' => $stale], 'empty')->assertStatus(409);
    }

    public function test_of_two_editors_from_one_read_the_second_is_refused_and_the_first_s_change_kept(): void
    {
        $read = $this->stamp();
        $first = $this->answering(['turns' => ['How long do 3 steps take?']]);

        $this->saveCase('answering-2', ['case' => $first, 'stamp' => $read])->assertOk();
        $kept = $this->stored();

        $second = $this->fixture()['cases'][0];
        $second['turns'] = ['What does it cost?'];
        $this->saveCase('declining-1', ['case' => $second, 'stamp' => $read])
            ->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame($kept, $this->stored());
        $this->assertSame([['text' => 'How long do 3 steps take?']], $this->stored()['cases'][3]['turns']);
        $this->assertSame([['text' => 'What does a flow cost?']], $this->stored()['cases'][0]['turns']);
    }

    public function test_a_case_s_faults_are_grouped_by_field_each_list_an_object_keyed_by_index_from_0(): void
    {
        $before = $this->stored();
        $case = $this->fixture()['cases'][0];
        $case['turns'] = [42, 'Fine.'];
        $case['checks'] = [['use' => 'contains_any', 'phrases' => 'documents'], ['use' => 'gone_check']];
        $case['good'] = [7];

        $answer = $this->saveCase('declining-1', ['case' => $case, 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame(['message' => self::CASE_UNSOUND, 'problems' => [
            'turns' => ['0' => ['declining-1: turn 1 must be a non-empty string or an object']],
            'checks' => [
                '0' => ['phrases' => ['declining-1: check 1 (contains_any) phrases must be a non-empty list of strings']],
                '1' => ['use' => ['declining-1: check 2 uses gone_check, which is not registered']],
            ],
            'good' => ['0' => ['declining-1: good example 1 must be a string or an object']],
        ]], $answer->json());
        $this->assertStringContainsString('"turns":{"0":[', $answer->getContent());
        $this->assertStringContainsString('"checks":{"0":{"phrases":[', $answer->getContent());
        $this->assertStringContainsString('"good":{"0":[', $answer->getContent());

        // An example that does not do what it should is the example's fault, and an id taken is the id's.
        $answer = $this->addCase(['case' => $this->answering(['id' => 'Declining-1', 'bad' => [['text' => 'Fine.', 'ended_at' => 'answered']]]), 'stamp' => $this->stamp()])->assertStatus(422);
        $this->assertSame(['message' => self::CASE_UNSOUND, 'problems' => [
            'id' => ['Declining-1: the id is used twice'],
            'bad' => ['0' => ['Declining-1: bad example 1 passes its checks']],
        ]], $answer->json());
        $this->assertStringContainsString('"bad":{"0":[', $answer->getContent());

        $this->assertSame($before, $this->stored());
    }

    public function test_a_rename_to_the_id_of_a_case_after_it_is_the_id_s_fault_as_a_try_says_it(): void
    {
        $before = $this->stored();
        $case = ['id' => 'Answering-2'] + $this->fixture()['cases'][0];

        $answer = $this->saveCase('declining-1', ['case' => $case, 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame(['message' => self::CASE_UNSOUND, 'problems' => ['id' => ['Answering-2: the id is used twice']]], $answer->json());
        $this->assertSame($answer->json('problems'), $this->postJson('/plexus/api/flows/decide/cases/try', ['case' => $case, 'original_id' => 'declining-1'])->json('problems'));
        $this->assertSame($before, $this->stored());
    }

    public function test_a_stored_set_that_no_longer_reads_refuses_every_write_with_its_sentence_and_faults(): void
    {
        $set = $this->stored();
        $set['cases'][0]['checks'][0] = ['use' => 'gone_check'];
        DB::table('plexus_flows')->where('slug', 'decide')->update(['cases' => json_encode($set)]);
        $changes = $this->changes();

        foreach ($this->everyWrite($this->stamp()) as $answer) {
            $answer->assertStatus(422)->assertExactJson([
                'message' => self::UNREADABLE,
                'problems' => ['set' => ['declining-1: check 1 uses gone_check, which is not registered']],
            ]);
        }
        // Even a write that would set the stored fault right: the console is the way out.
        $fixed = $this->fixture()['cases'][0];
        $this->saveCase('declining-1', ['case' => $fixed, 'stamp' => $this->stamp()])->assertStatus(422)->assertJsonPath('message', self::UNREADABLE);

        $this->assertSame($set, $this->stored());
        $this->assertSame($changes, $this->changes());
    }

    public function test_a_check_that_throws_while_a_write_plays_the_examples_is_answered_with_its_sentence_reported_and_nothing_stored(): void
    {
        $this->app->make(Plexus::class)->check('sent_nothing_earlier', fn () => throw new \RuntimeException('The host broke.'));
        Exceptions::fake();
        $before = $this->stored();
        $changes = $this->changes();

        $this->saveCase('answering-2', ['case' => $this->answering(['checks' => [['use' => 'sent_nothing_earlier']]]), 'stamp' => $this->stamp()])
            ->assertStatus(422)->assertExactJson(['message' => self::THREW]);
        $this->addCase(['case' => $this->answering(['id' => 'answering-3', 'checks' => [['use' => 'sent_nothing_earlier']]]), 'stamp' => $this->stamp()])
            ->assertStatus(422)->assertExactJson(['message' => self::THREW]);

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $this->assertSame($before, $this->stored());
        $this->assertSame($changes, $this->changes());

        // One stored that throws now: every write is answered so, before anything is stored.
        $set = $before;
        $set['cases'][0]['checks'][] = ['use' => 'sent_nothing_earlier'];
        DB::table('plexus_flows')->where('slug', 'decide')->update(['cases' => json_encode($set)]);
        foreach ($this->everyWrite($this->stamp()) as $answer) {
            $answer->assertStatus(422)->assertExactJson(['message' => self::THREW]);
        }
        $this->assertSame($set, $this->stored());
        $this->assertSame($changes, $this->changes());
    }

    // Fails without: CaseWriting::write() reading both sets before its transaction, or the model taking the read
    public function test_a_save_of_a_case_calls_no_check_inside_a_transaction_of_its_own(): void
    {
        $this->app->make(Plexus::class)->cases('decide', $this->recording($this->fixture()));
        $set = $this->fixture();

        $levels = $this->checkLevelsOf(function () use ($set) {
            $this->saveCase('answering-2', ['case' => $this->answering(['turns' => ['How long do 3 steps take?']]), 'stamp' => $this->stamp()])->assertOk();
            $this->addCase(['case' => $this->answering(['id' => 'answering-3']), 'stamp' => $this->stamp()])->assertOk();
            $this->deleteCase('declining-2', ['stamp' => $this->stamp()])->assertOk();
            $this->setFields(['runs' => 4, 'groups' => $set['groups'], 'judge' => null, 'stamp' => $this->stamp()])->assertOk();
        });

        $this->assertSame([PlexusConfig::db()->transactionLevel()], array_values(array_unique($levels)));
    }

    // Fails without: the model taking the set that was read, with the whole float and the empty map it holds
    public function test_a_save_reads_the_stored_set_once_and_the_changed_set_once(): void
    {
        $set = $this->recording($this->fixture());
        $set['groups']['declining']['threshold'] = 1;
        $set['judge'] = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag what is made up.', 'options' => []];
        $this->app->make(Plexus::class)->cases('decide', $set);
        $changed = $set;
        $changed['cases'][3]['turns'] = ['How long do 3 steps take?'];
        $once = fn (array $set) => count($this->checkLevelsOf(fn () => $this->normal($set)));
        $expected = $once($set) + $once($changed);
        $this->assertGreaterThan(0, $expected);

        $levels = $this->checkLevelsOf(fn () => $this->saveCase('answering-2', ['case' => $changed['cases'][3], 'stamp' => $this->stamp()])->assertOk());

        $this->assertCount($expected, $levels);
        $this->assertSameStored($this->normal($changed), $this->stored());
    }

    // Fails without: the row's cases_hash compared with the stamp again once the row is held
    public function test_a_save_whose_cases_changed_between_its_read_and_its_lock_is_refused_as_stale(): void
    {
        $set = $this->recording($this->fixture());
        $this->app->make(Plexus::class)->cases('decide', $set);
        $others = CaseSet::fromArray(['runs' => 9] + $set, $this->app->make(Registry::class));
        $changes = $this->changes();
        $this->atNextCheck = fn () => DB::table('plexus_flows')->where('slug', 'decide')
            ->update(['cases' => json_encode($others->toArray(), JSON_PRESERVE_ZERO_FRACTION), 'cases_hash' => $others->hash()]);

        $this->saveCase('answering-2', ['case' => $this->answering(['turns' => ['How long do 3 steps take?']]), 'stamp' => $this->stamp()])
            ->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSameStored($others->toArray(), $this->stored());
        $this->assertSame([$others->hash(), $changes], [$this->stamp(), $this->changes()]);
    }

    // Fails without: the sets read before the transaction of CaseWriting::write()
    public function test_a_check_that_throws_is_answered_before_any_row_is_taken(): void
    {
        $this->app->make(Plexus::class)->cases('decide', $this->recording($this->fixture()));
        Exceptions::fake();
        $before = $this->stored();
        $this->atNextCheck = fn () => throw new \RuntimeException('The host broke.');

        $levels = $this->checkLevelsOf(fn () => $this->saveCase('answering-2', ['case' => $this->answering(), 'stamp' => $this->stamp()])
            ->assertStatus(422)->assertExactJson(['message' => "The check records could not be asked: it failed on the application's side."]));

        $this->assertSame([PlexusConfig::db()->transactionLevel()], $levels);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $this->assertSame($before, $this->stored());
    }

    // Fails without: a set equal to the one stored left in the key order it is stored in (MySQL has its own)
    public function test_a_save_that_changes_nothing_does_not_write_the_flow(): void
    {
        $set = $this->stored();
        $set['cases'] = array_map(fn (array $case) => array_reverse($case, true), $set['cases']);
        DB::table('plexus_flows')->where('slug', 'decide')->update(['cases' => json_encode($set, JSON_PRESERVE_ZERO_FRACTION)]);
        $row = fn () => DB::table('plexus_flows')->where('slug', 'decide')->first(['cases', 'cases_hash', 'updated_at']);
        $before = $row();
        $this->travel(5)->minutes();

        $this->saveCase('answering-2', ['case' => $this->stored()['cases'][3], 'stamp' => $this->stamp()])
            ->assertOk()->assertExactJson(['saved' => true, 'stamp' => $before->cases_hash]);

        $this->assertEquals($before, $row());
    }

    public function test_the_gate_is_asked_by_its_own_name(): void
    {
        foreach (['changePlexus', 'editPlexus', 'exportPlexus', 'activatePlexus', 'evaluatePlexus', 'overrulePlexusJudge', 'runPlexus', 'triggerPlexus', 'fencePlexus'] as $other) {
            Gate::define($other, fn (?Authenticatable $user) => true);
        }
        $before = $this->stored();

        Gate::define('casePlexus', fn (?Authenticatable $user) => false);
        foreach ($this->everyWrite($this->stamp()) as $answer) {
            $answer->assertForbidden();
        }
        $this->assertSame($before, $this->stored());

        Gate::define('casePlexus', fn (?Authenticatable $user) => true);
        $this->addCase(['case' => $this->answering(['id' => 'answering-3']), 'stamp' => $this->stamp()])->assertOk();
    }

    public function test_the_body_guards(): void
    {
        $stamp = $this->stamp();
        $before = $this->stored();
        $raw = fn (string $method, string $uri, string $body, string $type = 'application/json') => $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);

        foreach ([['PUT', self::URI.'/cases/answering-2'], ['POST', self::URI.'/cases'], ['DELETE', self::URI.'/cases/answering-2'], ['PUT', self::URI.'/cases-set']] as [$method, $uri]) {
            $raw($method, $uri, '{"stamp":"'.$stamp.'"}', 'text/plain')->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
            $raw($method, $uri, json_encode(['case' => ['id' => str_repeat('x', 262144)], 'stamp' => $stamp]))
                ->assertStatus(413)->assertExactJson(['message' => 'The body is larger than 262144 bytes.']);
            $raw($method, $uri, '{"case":'.str_repeat('[', 40).str_repeat(']', 40).',"stamp":"'.$stamp.'"}')
                ->assertStatus(422)->assertExactJson(['message' => 'The body may nest at most 32 levels deep.']);
            $raw($method, $uri, '{"runs":1e999,"stamp":"'.$stamp.'"}')
                ->assertStatus(422)->assertExactJson(['message' => 'A number in the body is not finite.']);
            $raw($method, $uri, '[1,2]')->assertStatus(422)->assertExactJson(['message' => 'The body must be a JSON object.']);
        }

        // The stamp is the one the page read, or null for a flow that has no set; it is never left out.
        foreach ([5, 'xyz', strtoupper($stamp), substr($stamp, 1)] as $bad) {
            $this->saveCase('answering-2', ['case' => $this->answering(), 'stamp' => $bad])
                ->assertStatus(422)->assertExactJson(['message' => self::CASE_UNSOUND, 'problems' => ['stamp' => ['stamp must be the stamp the page read']]]);
            $this->setFields(['runs' => 3, 'groups' => [], 'stamp' => $bad])
                ->assertStatus(422)->assertExactJson(['message' => self::SET_UNSOUND, 'problems' => ['stamp' => ['stamp must be the stamp the page read']]]);
        }
        $this->deleteCase('answering-2', ['note' => 'x'])
            ->assertStatus(422)->assertExactJson(['message' => self::CASE_UNSOUND, 'problems' => ['stamp' => ['stamp must be the stamp the page read']]]);

        // A case is an object.
        foreach (['x', ['x'], null] as $bad) {
            $this->saveCase('answering-2', ['case' => $bad, 'stamp' => $stamp])->assertStatus(422)->assertExactJson(['message' => 'case must be an object.']);
            $this->addCase(['case' => $bad, 'stamp' => $stamp])->assertStatus(422)->assertExactJson(['message' => 'case must be an object.']);
        }

        $this->assertSame($before, $this->stored());
    }

    public function test_a_write_is_credited_to_the_dashboard_and_recorded(): void
    {
        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'ada@example.test']));
        $flow = Flow::bySlug('decide');
        $changes = $flow->caseChanges()->count();
        $before = $this->stored();
        $hash = $this->stamp();

        $this->deleteCase('declining-2', ['stamp' => $this->stamp()])->assertOk();

        $this->assertSame($changes + 1, $flow->caseChanges()->count());
        $change = $flow->caseChanges()->first();
        $this->assertSame(['dashboard', 'ada@example.test'], [$change->via, $change->actor]);
        $this->assertSame($before, $change->before);
        $this->assertSameStored($this->stored(), $change->after);
        $this->assertSame([$hash, $this->stamp()], [$change->hash_before, $change->hash_after]);

        // A save that changes nothing is a save: 200 with the same stamp, and no row.
        $same = $this->stored()['cases'][2];
        $this->saveCase('answering-2', ['case' => $same, 'stamp' => $this->stamp()])->assertOk()->assertJsonPath('stamp', $this->stamp());
        $this->assertSame($changes + 1, $flow->caseChanges()->count());
    }

    public function test_the_stamp_is_the_hash_plexus_cases_gives_for_the_same_set(): void
    {
        $case = $this->answering(['id' => 'answering-3', 'turns' => ['How long does a flow of 3 steps take?']]);

        $stamp = $this->addCase(['case' => $case, 'stamp' => $this->stamp()])->assertOk()->json('stamp');

        $this->scheduled([$this->entry()], slug: 'twin');
        $set = $this->fixture();
        $set['cases'][] = $case;
        $file = $this->file($set);
        $this->artisan('plexus:cases', ['flow' => 'twin', 'file' => $file])->assertSuccessful();
        unlink($file);
        $this->assertSame($this->stamp('twin'), $stamp);
        $this->assertSame($this->stored('twin'), $this->stored());
    }

    public function test_an_unknown_flow_is_404(): void
    {
        $this->saveCase('answering-2', ['case' => $this->answering(), 'stamp' => null], 'nowhere')->assertNotFound();
        $this->addCase(['case' => $this->answering(), 'stamp' => null], 'nowhere')->assertNotFound();
        $this->deleteCase('answering-2', ['stamp' => null], 'nowhere')->assertNotFound();
        $this->setFields(['runs' => 3, 'groups' => [], 'stamp' => null], 'nowhere')->assertNotFound();
    }

    // Fails without: the flow looked for before the body is read, on each write of cases (CasesController::written)
    public function test_an_unknown_flow_with_a_body_that_is_not_json_is_a_404(): void
    {
        $uri = '/plexus/api/flows/nowhere/cases';

        foreach ([['PUT', $uri.'/answering-2'], ['POST', $uri], ['DELETE', $uri.'/answering-2'], ['PUT', $uri.'-set']] as [$method, $address]) {
            $this->call($method, $address, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], 'x=1')
                ->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    private function file(array $set): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cases');
        file_put_contents($path, json_encode($set));

        return $path;
    }

    // Fails without: the written case's turns checked against the newest version's list, in CaseWriting::write()
    public function test_a_case_whose_turn_does_not_fit_the_newest_list_is_refused_and_the_stored_set_still_reads(): void
    {
        $this->withInput(Flow::bySlug('decide'), [['name' => 'order', 'type' => 'integer', 'required' => true]]);
        $before = $this->stored();
        $turns = ['turns' => [['text' => 'How long do 3 steps take?'], ['text' => 'And 4?', 'order' => 'x'], []]];
        $problems = ['turns' => [
            '0' => ['answering-2: turn 1 does not fit the input of version 2: order is required'],
            '1' => ['answering-2: turn 2 does not fit the input of version 2: order must be a whole number'],
            '2' => ['answering-2: turn 3 does not fit the input of version 2: order is required'],
        ]];

        $this->saveCase('answering-2', ['case' => $this->answering($turns), 'stamp' => $this->stamp()])
            ->assertStatus(422)->assertExactJson(['message' => self::CASE_UNSOUND, 'problems' => $problems]);
        $this->addCase(['case' => $this->answering(['id' => 'answering-3'] + $turns), 'stamp' => $this->stamp()])
            ->assertStatus(422)->assertExactJson(['message' => self::CASE_UNSOUND, 'problems' => ['turns' => [
                '0' => ['answering-3: turn 1 does not fit the input of version 2: order is required'],
                '1' => ['answering-3: turn 2 does not fit the input of version 2: order must be a whole number'],
                '2' => ['answering-3: turn 3 does not fit the input of version 2: order is required'],
            ]]]);
        $this->assertSame($before, $this->stored());

        // The stored set's own turns fit no better, and it reads: only a case written is checked.
        $this->assertCount(4, CaseSet::fromArray($this->stored(), $this->app->make(Registry::class))->cases());
        $this->saveCase('answering-2', ['case' => $this->answering(['turns' => [['text' => 'How long do 3 steps take?', 'order' => 7]]]), 'stamp' => $this->stamp()])->assertOk();
    }

    // Fails without: the first case of a set checked as any written case is
    public function test_the_first_case_of_a_set_is_checked_against_the_newest_list(): void
    {
        $this->scheduled([$this->entry()], slug: 'empty');
        $this->withInput($this->flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);

        $this->setFields(['runs' => 2, 'groups' => ['answering' => ['kind' => 'quality']], 'judge' => null, 'case' => $this->answering(), 'stamp' => null], 'empty')
            ->assertStatus(422)->assertExactJson(['message' => self::SET_UNSOUND, 'problems' => ['turns' => ['0' => ['answering-2: turn 1 does not fit the input of version 2: order is required']]]]);
        $this->assertNull($this->stored('empty'));
    }

    // Fails without: the cases of examples/news.json fitting the list its trigger names, which a case's save checks.
    public function test_the_news_examples_first_case_saved_as_read_keeps_its_turn_as_stored(): void
    {
        $news = __DIR__.'/../../../examples/news.json';
        $this->app->make(Plexus::class)->tool('read_feed', ReadFeed::class, '1');
        $this->artisan('plexus:import', ['file' => $news])->assertExitCode(0);
        $read = $this->getJson('/plexus/api/flows/news/cases')->assertOk();

        $this->saveCase('published', ['case' => $read->json('set.cases.0'), 'stamp' => $read->json('stamp')], 'news')->assertOk();

        $this->assertSameStored(json_decode(file_get_contents($news), true)['cases']['cases'][0]['turns'], $this->stored('news')['cases'][0]['turns']);
    }
}
