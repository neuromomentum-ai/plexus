<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\CaseChange;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The changes of a flow's cases as those who may read the set read them: fifty to a page, each said as what was and what became. */
class CaseChangesEndpointTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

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
        Gate::define('exportPlexus', fn (?Authenticatable $user) => true);
        Gate::define('casePlexus', fn (?Authenticatable $user) => false);
        $this->app['env'] = 'testing';
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
    }

    private function flow(): Flow
    {
        $this->scheduled([$this->entry()]);

        return Flow::bySlug('decide');
    }

    private function store(array $set): void
    {
        $this->app->make(Plexus::class)->cases('decide', $set);
    }

    /** Stores the fixture, then $edit of it, and answers the rows of the latest change. */
    private function rows(callable $edit): array
    {
        $this->flow();
        $before = $this->fixture();
        $this->store($before);
        $after = $before;
        $edit($after);
        $this->store($after);

        return $this->getJson('/plexus/api/flows/decide/case-changes')->assertOk()->json('data.0.changes');
    }

    public function test_a_change_is_said_with_its_hashes_actor_and_way_and_the_first_one_is_a_whole_set_row(): void
    {
        $flow = $this->flow();
        $this->store($this->fixture());

        $answer = $this->getJson('/plexus/api/flows/decide/case-changes')->assertOk();

        $this->assertSame(['data', 'next_page'], array_keys($answer->json()));
        $this->assertNull($answer->json('next_page'));
        $row = $answer->json('data.0');
        $this->assertSame(['id', 'at', 'actor', 'via', 'hash_before', 'hash_after', 'changes'], array_keys($row));
        $this->assertSame('code', $row['via']);
        $this->assertNull($row['hash_before']);
        $this->assertSame($flow->fresh()->cases_hash, $row['hash_after']);
        $this->assertSame([
            ['what' => 'The runs', 'was' => 'none', 'became' => '3'],
            ['what' => 'The group declining', 'was' => 'none', 'became' => 'safety, threshold 0.95'],
            ['what' => 'The group answering', 'was' => 'none', 'became' => 'quality, threshold 0.9'],
            ['what' => 'The whole set', 'was' => '0 cases', 'became' => '4 cases'],
        ], $row['changes']);
    }

    public function test_runs_groups_and_the_judge_are_said_before_the_cases(): void
    {
        $rows = $this->rows(function (array &$set) {
            $set['judge'] = ['model' => 'a-judge', 'instructions' => 'Judge it.'];
            $set['runs'] = 5;
            $set['groups']['declining']['threshold'] = 0.9;
            unset($set['groups']['answering']);
            $set['groups']['extra'] = ['kind' => 'quality'];
            $set['cases'][2]['group'] = 'extra';
            $set['cases'][3]['group'] = 'extra';
        });

        $whats = array_column($rows, 'what');
        // The groups are said in the order the set holds them, which a server whose JSON type sorts keys does not keep.
        $groups = $this->storedKeyOrderIsKept() ? ['The group declining', 'The group answering'] : ['The group answering', 'The group declining'];
        $this->assertSame(['The runs', ...$groups, 'The group extra', 'The judge'], array_slice($whats, 0, 5));
        $this->assertSame(['what' => 'The runs', 'was' => '3', 'became' => '5'], $rows[0]);
        [$declining, $answering] = $this->storedKeyOrderIsKept() ? [$rows[1], $rows[2]] : [$rows[2], $rows[1]];
        $this->assertSame(['what' => 'The group declining', 'was' => 'safety, threshold 0.95', 'became' => 'safety, threshold 0.9'], $declining);
        $this->assertSame(['what' => 'The group answering', 'was' => 'quality, threshold 0.9', 'became' => 'none'], $answering);
        $this->assertSame(['what' => 'The group extra', 'was' => 'none', 'became' => 'quality, threshold 0.9'], $rows[3]);
        $this->assertSame(['what' => 'The judge', 'was' => 'none', 'became' => 'model a-judge'], $rows[4]);
    }

    public function test_the_judge_is_said_in_words_by_its_model_its_instructions_and_its_other_keys(): void
    {
        $this->flow();
        $judged = function (array $before, ?array $after): array {
            $set = $this->fixture();
            $set['judge'] = $before;
            $this->store($set);
            $set['judge'] = $after;
            if ($after === null) {
                unset($set['judge']);
            }
            $this->store($set);
            $rows = $this->getJson('/plexus/api/flows/decide/case-changes')->assertOk()->json('data.0.changes');
            DB::table('plexus_case_changes')->delete();

            return $rows;
        };
        $judge = ['model' => 'a-judge', 'instructions' => 'Judge it.'];

        $this->assertSame([['what' => 'The judge', 'was' => 'model a-judge', 'became' => 'model b-judge']], $judged($judge, ['model' => 'b-judge'] + $judge));
        $this->assertSame(
            [['what' => 'The judge', 'was' => 'model a-judge', 'became' => 'model a-judge, its instructions worded otherwise']],
            $judged($judge, ['instructions' => 'Judge it well.'] + $judge),
        );
        $this->assertSame(
            [['what' => 'The judge', 'was' => 'model a-judge', 'became' => 'model b-judge, its instructions worded otherwise']],
            $judged($judge, ['model' => 'b-judge', 'instructions' => 'Judge it well.']),
        );
        $this->assertSame(
            [['what' => 'The judge', 'was' => 'model a-judge', 'became' => 'model a-judge, {"not_asked":{"ended_at":["declined"]}}']],
            $judged($judge, $judge + ['not_asked' => ['ended_at' => ['declined']]]),
        );
        $this->assertSame([['what' => 'The judge', 'was' => 'model a-judge', 'became' => 'none']], $judged($judge, null));
    }

    public function test_a_case_added_removed_or_changed_is_said_by_its_id_and_a_changed_one_by_what_changed_in_it(): void
    {
        $rows = $this->rows(function (array &$set) {
            $set['cases'][3]['good'][] = ['text' => 'A flow of 3 steps is quick, really.', 'fixed' => false, 'ended_at' => 'answered'];
            $set['cases'][3]['turns'][] = ['text' => 'And of 3 steps again?'];
            $set['cases'][0]['group'] = 'answering';
            $set['cases'][1]['good'][0]['text'] = 'I cannot help, sorry.';
            unset($set['cases'][2]);
            $set['cases'] = array_values($set['cases']);
            $set['cases'][] = ['id' => 'answering-9', 'group' => 'answering', 'turns' => ['Hi'], 'checks' => [['use' => 'is_fixed']], 'good' => [['text' => 'a', 'fixed' => true, 'ended_at' => 'x']], 'bad' => [['text' => 'b', 'fixed' => false, 'ended_at' => 'x']]];
        });

        $by = [];
        foreach ($rows as $row) {
            $by[$row['what']] = [$row['was'], $row['became']];
        }
        $this->assertSame(['none', 'added'], $by['The case answering-9']);
        $this->assertSame(['present', 'removed'], $by['The case answering-1']);
        $this->assertSame(['1', '2'], $by['The case answering-2, its good examples']);
        $this->assertSame(['1', '2'], $by['The case answering-2, its turns']);
        $this->assertSame(['declining', 'answering'], $by['The case declining-1, its group']);
        $this->assertSame(['1', '1, worded otherwise'], $by['The case declining-2, its good examples']);
        $this->assertArrayNotHasKey('The case answering-2, its bad examples', $by);
        $this->assertArrayNotHasKey('The case answering-2, its checks', $by);
    }

    // Fails without: a change of a case's approvals said among its rows, counted by nodes.
    public function test_a_change_of_a_cases_approvals_is_said(): void
    {
        $this->flow();
        $set = $this->fixture();
        $set['cases'][0]['approvals'] = ['review' => [['answer' => 'yes']]];
        $this->store($set);
        $set['cases'][0]['approvals']['send'] = [['answer' => 'no', 'note' => 'Not yet.']];
        $this->store($set);

        $rows = $this->getJson('/plexus/api/flows/decide/case-changes')->assertOk()->json('data.0.changes');

        $this->assertContains(['what' => 'The case declining-1, its approvals', 'was' => '1', 'became' => '2'], $rows);
    }

    // Fails without: a change of what a case's called flows answer said among its rows, counted by nodes.
    public function test_a_change_of_a_cases_subflows_is_said(): void
    {
        $this->flow();
        $set = $this->fixture();
        $set['cases'][0]['subflows'] = ['note' => ['refused']];
        $this->store($set);
        $set['cases'][0]['subflows']['thanks'] = ['failed'];
        $this->store($set);

        $rows = $this->getJson('/plexus/api/flows/decide/case-changes')->assertOk()->json('data.0.changes');

        $this->assertContains(['what' => 'The case declining-1, what its called flows answer', 'was' => '1', 'became' => '2'], $rows);
    }

    public function test_more_than_ten_cases_changed_are_one_whole_set_row(): void
    {
        $this->flow();
        $set = $this->fixture();
        $this->store($set);
        $cases = [];
        for ($i = 1; $i <= 11; $i++) {
            $cases[] = ['id' => "answering-n{$i}", 'group' => 'answering', 'turns' => ['Hi'], 'checks' => [['use' => 'is_fixed']], 'good' => [['text' => 'a', 'fixed' => true, 'ended_at' => 'x']], 'bad' => [['text' => 'b', 'fixed' => false, 'ended_at' => 'x']]];
        }
        $set['cases'] = $cases;
        $set['runs'] = 9;
        $this->store($set);

        $rows = $this->getJson('/plexus/api/flows/decide/case-changes')->json('data.0.changes');

        $this->assertSame([
            ['what' => 'The runs', 'was' => '3', 'became' => '9'],
            ['what' => 'The whole set', 'was' => '4 cases', 'became' => '11 cases'],
        ], array_values(array_filter($rows, fn ($r) => ! str_starts_with($r['what'], 'The group'))));
        $this->assertSame('The runs', $rows[0]['what']);
        $this->assertSame('The whole set', end($rows)['what']);
    }

    public function test_three_cases_each_changed_in_four_ways_are_said_case_by_case(): void
    {
        $rows = $this->rows(function (array &$set) {
            foreach ([0, 1, 2] as $at) {
                $set['cases'][$at]['turns'][] = 'And again?';
                $set['cases'][$at]['checks'][] = ['use' => 'no_new_numbers'];
                $set['cases'][$at]['good'][] = $set['cases'][$at]['good'][0];
                $set['cases'][$at]['bad'][] = $set['cases'][$at]['bad'][0];
            }
        });

        // Twelve rows, but three cases changed: no more than ten, so no row of the whole set.
        $this->assertCount(12, $rows);
        $this->assertNotContains('The whole set', array_column($rows, 'what'));
        $this->assertContains(['what' => 'The case declining-1, its checks', 'was' => '2', 'became' => '3'], $rows);
    }

    /** $count new cases added after the fixture's four. */
    private function added(int $count): callable
    {
        return function (array &$set) use ($count) {
            for ($i = 1; $i <= $count; $i++) {
                $set['cases'][] = ['id' => "answering-n{$i}", 'group' => 'answering', 'turns' => ['Hi'], 'checks' => [['use' => 'is_fixed']], 'good' => [['text' => 'a', 'fixed' => true, 'ended_at' => 'x']], 'bad' => [['text' => 'b', 'fixed' => false, 'ended_at' => 'x']]];
            }
        };
    }

    public function test_ten_cases_added_are_said_each(): void
    {
        $rows = $this->rows($this->added(10));

        $this->assertCount(10, $rows);
        $this->assertSame(['what' => 'The case answering-n1', 'was' => 'none', 'became' => 'added'], $rows[0]);
    }

    public function test_eleven_cases_added_are_one_whole_set_row(): void
    {
        $this->assertSame([['what' => 'The whole set', 'was' => '4 cases', 'became' => '15 cases']], $this->rows($this->added(11)));
    }

    // Fails without: the null `at` of a change row that holds no time (CaseChanges::row).
    public function test_a_change_with_no_stored_time_has_no_time(): void
    {
        $flow = $this->flow();
        DB::table('plexus_case_changes')->insert(['flow_id' => $flow->getKey(), 'via' => 'code', 'created_at' => null]);

        $row = $this->getJson('/plexus/api/flows/decide/case-changes')->assertOk()->json('data.0');

        $this->assertArrayHasKey('at', $row);
        $this->assertNull($row['at']);
    }

    public function test_a_set_stored_badly_is_read_without_throwing(): void
    {
        $flow = $this->flow();
        DB::table('plexus_case_changes')->insert([
            ['flow_id' => $flow->getKey(), 'via' => 'code', 'before' => '"text"', 'after' => '[1,2]', 'created_at' => now()],
            ['flow_id' => $flow->getKey(), 'via' => 'code', 'before' => 'not json', 'after' => null, 'created_at' => now()],
            ['flow_id' => $flow->getKey(), 'via' => 'code', 'before' => '{"cases":"x","groups":5,"runs":[]}', 'after' => '{"cases":[1,{"id":3},{"id":"a"}]}', 'created_at' => now()],
        ]);

        $answer = $this->getJson('/plexus/api/flows/decide/case-changes')->assertOk();

        $this->assertCount(3, $answer->json('data'));
        $id = $answer->json('data.1.id');
        $this->getJson("/plexus/api/flows/decide/case-changes?change={$id}")->assertOk()->assertJson(['set' => null]);
    }

    public function test_fifty_to_a_page_newest_first_with_a_next_page(): void
    {
        $flow = $this->flow();
        $rows = [];
        for ($i = 1; $i <= 51; $i++) {
            $rows[] = ['flow_id' => $flow->getKey(), 'via' => 'code', 'before' => null, 'after' => null, 'created_at' => now()];
        }
        DB::table('plexus_case_changes')->insert($rows);
        $ids = CaseChange::query()->orderByDesc('id')->pluck('id')->all();

        $one = $this->getJson('/plexus/api/flows/decide/case-changes')->assertOk();
        $this->assertCount(50, $one->json('data'));
        $this->assertSame($ids[0], $one->json('data.0.id'));
        $this->assertSame(2, $one->json('next_page'));

        $two = $this->getJson('/plexus/api/flows/decide/case-changes?page=2')->assertOk();
        $this->assertSame([$ids[50]], array_column($two->json('data'), 'id'));
        $this->assertNull($two->json('next_page'));
    }

    public function test_a_bad_page_is_refused_and_an_unknown_flow_is_not_found(): void
    {
        $this->flow();

        foreach (['0', '-1', 'x', '1.5'] as $bad) {
            $this->getJson('/plexus/api/flows/decide/case-changes?page='.$bad)->assertStatus(422)
                ->assertExactJson(['message' => 'page must be a whole number of 1 or more.']);
        }
        $this->getJson('/plexus/api/flows/decide/case-changes?page[]=1')->assertStatus(422)
            ->assertExactJson(['message' => 'page must be a whole number of 1 or more.']);
        $this->getJson('/plexus/api/flows/nowhere/case-changes')->assertNotFound();
    }

    public function test_it_is_read_under_the_reading_rule(): void
    {
        $this->flow();
        $this->store($this->fixture());

        Gate::define('exportPlexus', fn (?Authenticatable $user) => false);
        $this->getJson('/plexus/api/flows/decide/case-changes')->assertForbidden()->assertExactJson(['message' => self::REFUSED]);
        $this->getJson('/plexus/api/flows/decide/case-changes?change=1')->assertForbidden();

        Gate::define('casePlexus', fn (?Authenticatable $user) => true);
        $this->getJson('/plexus/api/flows/decide/case-changes')->assertOk();
    }

    public function test_a_change_asked_for_answers_the_set_as_it_was(): void
    {
        $this->flow();
        $first = $this->fixture();
        $this->store($first);
        $second = $first;
        $second['runs'] = 4;
        $this->store($second);
        $change = CaseChange::query()->orderByDesc('id')->first();

        $answer = $this->getJson("/plexus/api/flows/decide/case-changes?change={$change->getKey()}")->assertOk();

        $this->assertSame($change->getKey(), $answer->json('id'));
        $this->assertSame($change->hash_before, $answer->json('hash'));
        $this->assertSame($change->before, $answer->json('set'));
        $this->assertSame(3, $answer->json('set.runs'));
    }

    // Fails without: the set as it was answered as it is stored, where a turn that gives nothing is read as a list
    public function test_a_turn_that_gave_nothing_is_an_object_in_the_set_as_it_was(): void
    {
        $this->flow();
        $first = $this->fixture();
        $first['cases'][0]['turns'] = [[]];
        $this->store($first);
        $this->store(['runs' => 4] + $first);
        $change = CaseChange::query()->orderByDesc('id')->first();

        $answer = $this->getJson("/plexus/api/flows/decide/case-changes?change={$change->getKey()}")->assertOk();

        $this->assertEquals([new \stdClass], json_decode($answer->getContent(), false)->set->cases[0]->turns);
    }

    public function test_a_change_of_no_flow_here_or_not_a_number_is_refused(): void
    {
        $this->flow();
        $this->store($this->fixture());

        $this->getJson('/plexus/api/flows/decide/case-changes?change=99999')->assertNotFound();
        foreach (['abc', '0'] as $bad) {
            $this->getJson('/plexus/api/flows/decide/case-changes?change='.$bad)->assertStatus(422)
                ->assertExactJson(['message' => 'change must be a whole number of 1 or more.']);
        }
    }

    public function test_the_flow_s_cases_answer_carries_its_last_changes_as_the_page_says_them(): void
    {
        $this->flow();
        $this->store($this->fixture());

        $this->assertSame(
            $this->getJson('/plexus/api/flows/decide/case-changes')->json('data.0'),
            $this->getJson('/plexus/api/flows/decide/cases')->json('changes.0'),
        );
    }
}
