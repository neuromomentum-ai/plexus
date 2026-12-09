<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\EvaluationComparison;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class EvaluationComparisonTest extends TestCase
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
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $this->one = $this->app->make(Plexus::class)->import($file);
        $file['version']['graph']['nodes'][1]['config']['instructions'] = 'Decide, and be brief.';
        $this->two = $this->app->make(Plexus::class)->import($file);
    }

    private function cases(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
    }

    /**
     * @param  array<string, string>  $plays  case id => the results of its plays, as letters: p pass, f fail, e error
     * @param  array<string, mixed>  $attributes
     */
    private function evaluate(Version $version, string $status, ?string $finishedAt, array $plays = [], array $attributes = []): Evaluation
    {
        $evaluation = Evaluation::create($attributes + [
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'version_hash' => $version->hash,
            'cases_hash' => str_repeat('c', 64),
            'status' => $status,
            'runs' => 3,
            'started_at' => '2026-11-28 08:00:00',
            'finished_at' => $finishedAt,
        ]);
        foreach ($plays as $case => $letters) {
            foreach (str_split($letters) as $index => $letter) {
                EvaluationResult::create([
                    'evaluation_id' => $evaluation->getKey(), 'case_id' => $case, 'group' => 'g', 'run_index' => $index + 1,
                    'result' => ['p' => 'pass', 'f' => 'fail', 'e' => 'error'][$letter],
                ]);
            }
        }

        return $evaluation;
    }

    /** @return array<int, mixed> */
    private function rows(): array
    {
        return [
            DB::table('plexus_evaluations')->orderBy('id')->get()->all(),
            DB::table('plexus_evaluation_results')->orderBy('id')->get()->all(),
            DB::table('plexus_versions')->orderBy('id')->get()->all(),
            DB::table('plexus_flows')->orderBy('id')->get()->all(),
        ];
    }

    private function queries(callable $do): int
    {
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count) {
            $count++;
        });
        $do();

        return $count;
    }

    public function test_two_evaluations_of_one_version_are_set_case_by_case(): void
    {
        $base = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'pff', 'b' => 'ppp', 'c' => 'pe', 'd' => 'ff']);
        $next = $this->evaluate($this->one, 'passed', '2026-11-28 11:00:00', ['a' => 'ppf', 'b' => 'ppf', 'c' => 'pp', 'e' => 'p'], ['started_at' => '2026-11-28 10:00:00']);

        $comparison = EvaluationComparison::between($base->fresh(), $next->fresh());

        $this->assertSame([
            'with' => [
                'id' => $base->getKey(),
                'version' => ['id' => $this->one->getKey(), 'number' => 1],
                'status' => 'failed',
                'finished_at' => '2026-11-28T09:00:00+00:00',
                'overruled' => 0,
            ],
            'same_version' => true,
            'same_cases' => true,
            'before' => true,
            'better' => [['id' => 'a', 'before' => '1/3', 'after' => '2/3']],
            'worse' => [['id' => 'b', 'before' => '3/3', 'after' => '2/3']],
            'overruled' => 0,
        ], $comparison);
    }

    public function test_two_versions_and_two_case_sets_are_told_so(): void
    {
        $base = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'f']);
        $other = $this->evaluate($this->two, 'passed', '2026-11-28 11:00:00', ['a' => 'p'], ['cases_hash' => str_repeat('d', 64)]);

        $comparison = EvaluationComparison::between($base->fresh(), $other->fresh());

        $this->assertFalse($comparison['same_version']);
        $this->assertFalse($comparison['same_cases']);
        $this->assertSame(['id' => $this->one->getKey(), 'number' => 1], $comparison['with']['version']);
        $this->assertSame([['id' => 'a', 'before' => '0/1', 'after' => '1/1']], $comparison['better']);
    }

    public function test_a_hash_that_is_not_text_leaves_the_case_set_unsaid(): void
    {
        $base = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'f']);
        $other = $this->evaluate($this->one, 'passed', '2026-11-28 11:00:00', ['a' => 'p']);
        $held = $base->fresh();
        $held->cases_hash = null;

        $this->assertNull(EvaluationComparison::between($held, $other->fresh())['same_cases']);
    }

    public function test_the_one_before_is_the_latest_that_ended_passed_or_failed_before_this_one_started(): void
    {
        $old = $this->evaluate($this->one, 'failed', '2026-11-28 08:30:00', [], ['started_at' => '2026-11-28 08:00:00']);
        $this->evaluate($this->two, 'passed', '2026-11-28 09:00:00', [], ['started_at' => '2026-11-28 08:40:00']);
        $latest = $this->evaluate($this->two, 'passed', '2026-11-28 09:55:00', [], ['started_at' => '2026-11-28 09:10:00']);
        $this->evaluate($this->two, 'error', '2026-11-28 09:58:00');
        $this->evaluate($this->two, 'running', null);
        $this->evaluate($this->two, 'passed', null);
        $this->evaluate($this->two, 'passed', '2026-11-28 10:30:00');
        $current = $this->evaluate($this->two, 'failed', '2026-11-28 11:30:00', [], ['started_at' => '2026-11-28 10:00:00']);

        $this->assertSame($latest->getKey(), EvaluationComparison::before($current->fresh())?->getKey());
        $this->assertNull(EvaluationComparison::before($old->fresh()));
    }

    public function test_an_evaluation_that_finished_in_the_second_another_began_is_before_it(): void
    {
        $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'pp'], ['started_at' => '2026-11-28 08:00:00']);
        $first = $this->evaluate($this->one, 'failed', '2026-11-28 10:00:00', ['a' => 'ff'], ['started_at' => '2026-11-28 09:30:00']);
        $second = $this->evaluate($this->one, 'passed', '2026-11-28 10:05:00', ['a' => 'pp'], ['started_at' => '2026-11-28 10:00:00']);

        $this->assertSame($first->getKey(), EvaluationComparison::before($second->fresh())?->getKey());
        $this->assertNull(EvaluationComparison::before($first->fresh()->forceFill(['started_at' => '2026-11-28 08:59:59'])));

        $against = $this->getJson('/plexus/api/evaluations/'.$second->getKey())->assertOk()->json('evaluation.against');
        $this->assertSame($first->getKey(), $against['with']['id']);
        $this->assertTrue($against['before']);
        $this->assertSame([['id' => 'a', 'before' => '0/2', 'after' => '2/2']], $against['better']);
    }

    public function test_at_the_same_second_the_one_made_later_is_not_before_the_one_made_earlier(): void
    {
        // The earlier row began at 10:00; one made after it finished within that same second.
        $earlier = $this->evaluate($this->one, 'failed', '2026-11-28 10:00:05', ['a' => 'ff'], ['started_at' => '2026-11-28 10:00:00']);
        $later = $this->evaluate($this->one, 'passed', '2026-11-28 10:00:00', ['a' => 'pp'], ['started_at' => '2026-11-28 10:00:00']);

        $this->assertNull(EvaluationComparison::before($earlier->fresh()));
        $this->assertFalse(EvaluationComparison::between($later->fresh(), $earlier->fresh())['before']);
        $this->assertNull($this->getJson('/plexus/api/evaluations/'.$earlier->getKey())->assertOk()->json('evaluation.against'));
    }

    public function test_a_finish_strictly_before_the_start_is_before_whatever_the_ids(): void
    {
        // An older evaluation imported after this one was made: a higher id, a finish a second before this one began.
        $current = $this->evaluate($this->one, 'passed', '2026-11-28 10:30:00', [], ['started_at' => '2026-11-28 10:00:00']);
        $imported = $this->evaluate($this->one, 'failed', '2026-11-28 09:59:59', [], ['started_at' => '2026-11-28 09:00:00']);

        $this->assertSame($imported->getKey(), EvaluationComparison::before($current->fresh())?->getKey());
        $this->assertTrue(EvaluationComparison::between($imported->fresh(), $current->fresh())['before']);
    }

    public function test_a_comparison_says_whether_the_other_had_finished_when_this_one_began(): void
    {
        $early = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', [], ['started_at' => '2026-11-28 08:00:00']);
        $late = $this->evaluate($this->one, 'passed', '2026-11-28 11:00:00', [], ['started_at' => '2026-11-28 09:00:00']);

        $this->assertTrue(EvaluationComparison::between($early->fresh(), $late->fresh())['before']);
        $this->assertFalse(EvaluationComparison::between($late->fresh(), $early->fresh())['before']);
        $this->assertFalse($this->getJson("/plexus/api/evaluations/{$early->getKey()}/compare/{$late->getKey()}")->assertOk()->json('comparison.before'));
        $this->assertTrue($this->getJson("/plexus/api/evaluations/{$late->getKey()}/compare/{$early->getKey()}")->assertOk()->json('comparison.before'));

        $unfinished = $early->fresh()->forceFill(['finished_at' => null]);
        $this->assertNull(EvaluationComparison::between($unfinished, $late->fresh())['before']);
        $unstarted = $late->fresh()->forceFill(['started_at' => null, 'created_at' => null]);
        $this->assertNull(EvaluationComparison::between($early->fresh(), $unstarted)['before']);
        $made = $late->fresh()->forceFill(['started_at' => null, 'created_at' => '2026-11-28 08:30:00']);
        $this->assertFalse(EvaluationComparison::between($early->fresh(), $made)['before']);
    }

    public function test_the_one_before_is_never_of_another_flow_and_ties_go_to_the_higher_id(): void
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow']['slug'] = 'other';
        $elsewhere = $this->app->make(Plexus::class)->import($file);
        $this->evaluate($elsewhere, 'passed', '2026-11-28 09:30:00');
        $this->evaluate($this->one, 'passed', '2026-11-28 09:00:00');
        $second = $this->evaluate($this->two, 'failed', '2026-11-28 09:00:00');
        $current = $this->evaluate($this->two, 'passed', '2026-11-28 12:00:00', [], ['started_at' => '2026-11-28 10:00:00']);

        $this->assertSame($second->getKey(), EvaluationComparison::before($current->fresh())->getKey());
    }

    public function test_an_evaluation_that_holds_no_start_is_read_from_when_it_was_made(): void
    {
        $before = $this->evaluate($this->one, 'passed', '2020-01-01 00:00:00');
        $this->evaluate($this->one, 'passed', '2030-01-01 00:00:00');
        $held = $this->evaluate($this->one, 'running', null)->fresh();
        $held->started_at = null;

        $this->assertSame($before->getKey(), EvaluationComparison::before($held)?->getKey());
    }

    public function test_the_detail_says_how_many_plays_are_due_only_while_the_case_set_is_the_one_played(): void
    {
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $flow = Flow::where('slug', 'decide')->first();
        $cases = count($this->cases()['cases']);
        $running = $this->evaluate($this->one, 'running', null, [], ['cases_hash' => $flow->cases_hash, 'runs' => 3]);

        $this->assertSame(3 * $cases, $this->getJson('/plexus/api/evaluations/'.$running->getKey())->assertOk()->json('evaluation.due'));

        $changed = $this->evaluate($this->one, 'running', null, [], ['cases_hash' => str_repeat('d', 64)]);
        $this->assertNull($this->getJson('/plexus/api/evaluations/'.$changed->getKey())->assertOk()->json('evaluation.due'));
    }

    /** @return array<string, array{0: string}> */
    public static function unreadableCases(): array
    {
        return [
            'a string' => ['"x"'],
            'no cases' => ['{"runs": 3}'],
            'cases that are an object' => ['{"runs": 3, "cases": {"a": {}}}'],
            'cases that are a string' => ['{"runs": 3, "cases": "x"}'],
            'a number' => ['5'],
        ];
    }

    #[DataProvider('unreadableCases')]
    public function test_due_is_null_when_the_stored_case_set_is_not_a_list(string $stored): void
    {
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $flow = Flow::where('slug', 'decide')->first();
        $hash = $flow->cases_hash;
        $flow->getConnection()->table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => $stored]);
        $running = $this->evaluate($this->one, 'running', null, [], ['cases_hash' => $hash]);

        $this->getJson('/plexus/api/evaluations/'.$running->getKey())->assertOk()->assertJsonPath('evaluation.due', null);
    }

    public function test_due_is_null_when_runs_is_not_a_positive_number_or_a_hash_is_missing(): void
    {
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $flow = Flow::where('slug', 'decide')->first();
        $zero = $this->evaluate($this->one, 'running', null, [], ['cases_hash' => $flow->cases_hash, 'runs' => 0]);
        $this->getJson('/plexus/api/evaluations/'.$zero->getKey())->assertOk()->assertJsonPath('evaluation.due', null);

        $flow->getConnection()->table('plexus_flows')->where('id', $flow->getKey())->update(['cases_hash' => null]);
        $nohash = $this->evaluate($this->one, 'running', null, [], ['cases_hash' => str_repeat('c', 64)]);
        $this->getJson('/plexus/api/evaluations/'.$nohash->getKey())->assertOk()->assertJsonPath('evaluation.due', null);
    }

    public function test_due_is_null_when_there_are_no_cases_at_all(): void
    {
        $running = $this->evaluate($this->one, 'running', null);

        $this->getJson('/plexus/api/evaluations/'.$running->getKey())->assertOk()->assertJsonPath('evaluation.due', null);
    }

    public function test_the_detail_sets_an_ended_evaluation_against_the_one_before_it_and_lists_the_others(): void
    {
        $before = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'ff', 'b' => 'pp']);
        $this->evaluate($this->one, 'error', '2026-11-28 09:30:00');
        $this->evaluate($this->two, 'running', null);
        $current = $this->evaluate($this->two, 'passed', '2026-11-28 12:00:00', ['a' => 'pp', 'b' => 'pp'], ['started_at' => '2026-11-28 10:00:00']);
        $later = $this->evaluate($this->two, 'failed', '2026-11-28 14:00:00', [], ['started_at' => '2026-11-28 13:00:00']);

        $detail = $this->getJson('/plexus/api/evaluations/'.$current->getKey())->assertOk()->json('evaluation');

        $this->assertSame([
            'with' => ['id' => $before->getKey(), 'version' => ['id' => $this->one->getKey(), 'number' => 1], 'status' => 'failed', 'finished_at' => '2026-11-28T09:00:00+00:00', 'overruled' => 0],
            'same_version' => false,
            'same_cases' => true,
            'before' => true,
            'better' => [['id' => 'a', 'before' => '0/2', 'after' => '2/2']],
            'worse' => [],
            'overruled' => 0,
        ], $detail['against']);
        $this->assertSame([
            ['id' => $later->getKey(), 'version' => ['number' => 2], 'status' => 'failed', 'finished_at' => '2026-11-28T14:00:00+00:00'],
            ['id' => $before->getKey(), 'version' => ['number' => 1], 'status' => 'failed', 'finished_at' => '2026-11-28T09:00:00+00:00'],
        ], $detail['others']);
    }

    public function test_others_leave_out_the_evaluation_itself_and_the_ones_not_ended_well(): void
    {
        $a = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00');
        $this->evaluate($this->one, 'error', '2026-11-28 09:30:00');
        $this->evaluate($this->one, 'running', null);
        $b = $this->evaluate($this->two, 'passed', '2026-11-28 10:00:00');

        $others = $this->getJson('/plexus/api/evaluations/'.$a->getKey())->assertOk()->json('evaluation.others');

        $this->assertSame([$b->getKey()], array_column($others, 'id'));
        $this->assertSame(['id', 'version', 'status', 'finished_at'], array_keys($others[0]));
    }

    public function test_others_hold_the_hundred_latest_and_always_the_one_compared_with(): void
    {
        $base = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', [], ['started_at' => '2026-11-28 08:00:00']);
        $current = $this->evaluate($this->two, 'passed', '2026-11-28 10:30:00', [], ['started_at' => '2026-11-28 10:00:00']);
        $later = [];
        for ($i = 0; $i < 101; $i++) {
            $later[] = $this->evaluate($this->two, 'passed', '2026-11-29 '.sprintf('%02d:%02d:00', intdiv($i, 60), $i % 60))->getKey();
        }
        $newest = array_reverse($later);

        $detail = $this->getJson('/plexus/api/evaluations/'.$current->getKey())->assertOk()->json('evaluation');

        $this->assertSame($base->getKey(), $detail['against']['with']['id']);
        $this->assertSame([...array_slice($newest, 0, 100), $base->getKey()], array_column($detail['others'], 'id'));

        // An evaluation with none before it is offered the hundred latest alone.
        $others = $this->getJson('/plexus/api/evaluations/'.$base->getKey())->assertOk()->json('evaluation.others');
        $this->assertSame(array_slice($newest, 0, 100), array_column($others, 'id'));
    }

    public function test_a_stored_finish_that_cannot_be_read_fails_no_page_and_is_never_the_one_before(): void
    {
        $good = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'ff'], ['started_at' => '2026-11-28 08:00:00']);
        $bad = $this->evaluate($this->one, 'failed', '2026-11-28 09:30:00', ['a' => 'pp'], ['started_at' => '2026-11-28 09:10:00']);
        $current = $this->evaluate($this->two, 'passed', '2026-11-28 10:30:00', ['a' => 'pp'], ['started_at' => '2026-11-28 10:00:00']);
        // Below this one's start and above the good one's finish as text, so the database alone would choose it.
        try {
            DB::table('plexus_evaluations')->where('id', $bad->getKey())->update(['finished_at' => '2026-11-28 09:30:00 nonsense']);
        } catch (QueryException) {
            $this->markTestSkipped('This database refuses a date it cannot read, so no row can hold one.');
        }

        $detail = $this->getJson('/plexus/api/evaluations/'.$current->getKey())->assertOk()->json('evaluation');

        $this->assertSame($good->getKey(), $detail['against']['with']['id']);
        $this->assertSame(
            [['id' => $bad->getKey(), 'version' => ['number' => 1], 'status' => 'failed', 'finished_at' => null]],
            array_values(array_filter($detail['others'], fn (array $other) => $other['id'] === $bad->getKey())),
        );

        $chosen = $this->getJson("/plexus/api/evaluations/{$current->getKey()}/compare/{$bad->getKey()}")->assertOk()->json('comparison');
        $this->assertNull($chosen['with']['finished_at']);
        $this->assertNull($chosen['before']);
    }

    public function test_a_running_evaluation_and_a_first_one_have_nothing_to_set_against(): void
    {
        $first = $this->evaluate($this->one, 'passed', '2026-11-28 09:00:00', [], ['started_at' => '2026-11-28 08:00:00']);
        $running = $this->evaluate($this->two, 'running', null, [], ['started_at' => '2026-11-28 10:00:00']);
        $error = $this->evaluate($this->two, 'error', '2026-11-28 10:30:00', [], ['started_at' => '2026-11-28 10:00:00']);

        foreach ([$first, $running, $error] as $evaluation) {
            $detail = $this->getJson('/plexus/api/evaluations/'.$evaluation->getKey())->assertOk()->json('evaluation');
            $this->assertNull($detail['against']);
            $this->assertArrayHasKey('due', $detail);
        }
    }

    /** Overrules the plays of the case, in the order of their runs, at the times given; a null time leaves one as it is. */
    private function overruleAt(Evaluation $evaluation, string $case, ?string ...$at): void
    {
        foreach ($at as $index => $time) {
            if ($time !== null) {
                EvaluationResult::where('evaluation_id', $evaluation->getKey())->where('case_id', $case)->where('run_index', $index + 1)
                    ->update(['result' => 'fail', 'checks_passed' => true, 'overruled_at' => $time, 'overruled_by' => 'ada']);
            }
        }
    }

    public function test_a_comparison_counts_the_plays_overruled_on_each_side_wherever_it_is_answered(): void
    {
        $base = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'ff', 'b' => 'ff']);
        $this->overruleAt($base, 'a', '2026-11-28 10:00:00');
        $current = $this->evaluate($this->two, 'passed', '2026-11-28 12:00:00', ['a' => 'pf', 'b' => 'ff'], ['started_at' => '2026-11-28 10:00:00']);
        $this->overruleAt($current, 'b', '2026-11-29 10:00:00', '2026-11-29 10:00:00');

        $comparison = EvaluationComparison::between($base->fresh(), $current->fresh());
        $this->assertSame(1, $comparison['with']['overruled']);
        $this->assertSame(2, $comparison['overruled']);

        $this->assertSame($comparison, $this->getJson('/plexus/api/evaluations/'.$current->getKey())->assertOk()->json('evaluation.against'));
        $this->assertSame($comparison, $this->getJson("/plexus/api/evaluations/{$current->getKey()}/compare/{$base->getKey()}")->assertOk()->json('comparison'));
    }

    public function test_the_stored_comparison_counts_the_overrules_that_stood_when_it_was_made(): void
    {
        $base = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'ffff']);
        // Standing at noon: overruled before it, and one overruled before it and withdrawn after. Not standing: one
        // overruled after it, and one withdrawn before it.
        $this->overruleAt($base, 'a', '2026-11-28 10:00:00', '2026-11-28 13:00:00');
        $history = fn (string $at, string $withdrawn) => json_encode([['by' => 'bo', 'at' => $at, 'note' => 'Fine.', 'withdrawn_by' => 'ada', 'withdrawn_at' => $withdrawn]]);
        EvaluationResult::where('evaluation_id', $base->getKey())->where('run_index', 3)->update(['overrule_history' => $history('2026-11-28T10:00:00+00:00', '2026-11-28T13:00:00+00:00')]);
        EvaluationResult::where('evaluation_id', $base->getKey())->where('run_index', 4)->update(['overrule_history' => $history('2026-11-28T10:00:00+00:00', '2026-11-28T11:00:00+00:00')]);
        $current = $this->evaluate($this->two, 'passed', '2026-11-28 12:00:00', ['a' => 'pf'], [
            'started_at' => '2026-11-28 10:00:00',
            'compared' => ['with' => $base->getKey(), 'cases_hash' => str_repeat('c', 64), 'better' => [], 'worse' => []],
        ]);
        // Overruled once the comparison was made: not in its numbers.
        $this->overruleAt($current, 'a', null, '2026-11-28 12:30:00');

        $detail = $this->getJson('/plexus/api/evaluations/'.$current->getKey())->assertOk()->json('evaluation');

        $this->assertSame(['with' => 2, 'own' => 0], $detail['compared_overruled']);
        $this->assertSame(1, $detail['overruled']);
    }

    public function test_a_redrawn_comparison_counts_both_sides_as_of_the_moment_it_was_drawn(): void
    {
        // Fails without: the counts are read as of the evaluation's finish, so an overrule that moved the lines is left out.
        $base = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'ff']);
        $this->overruleAt($base, 'a', '2026-11-28 10:00:00');
        $current = $this->evaluate($this->two, 'passed', '2026-11-28 12:00:00', ['a' => 'pf', 'b' => 'ff'], [
            'started_at' => '2026-11-28 10:00:00',
            'compared' => ['with' => $base->getKey(), 'cases_hash' => str_repeat('c', 64), 'drawn_at' => '2026-11-28T13:00:00+00:00', 'better' => [], 'worse' => []],
        ]);
        $this->overruleAt($current, 'a', null, '2026-11-28 12:30:00');
        // Overruled after the lines were drawn again: not in them.
        $this->overruleAt($current, 'b', null, '2026-11-28 14:00:00');

        $detail = $this->getJson('/plexus/api/evaluations/'.$current->getKey())->assertOk()->json('evaluation');

        $this->assertSame(['with' => 1, 'own' => 1], $detail['compared_overruled']);
    }

    public function test_no_stored_comparison_counts_nothing(): void
    {
        $evaluation = $this->evaluate($this->one, 'passed', '2026-11-28 09:00:00');

        $detail = $this->getJson('/plexus/api/evaluations/'.$evaluation->getKey())->assertOk()->json('evaluation');

        $this->assertArrayHasKey('compared_overruled', $detail);
        $this->assertNull($detail['compared_overruled']);
    }

    public function test_the_stored_comparison_is_answered_as_before(): void
    {
        $evaluation = $this->evaluate($this->one, 'passed', '2026-11-28 09:00:00', [], ['compared' => ['against' => 'active', 'better' => [], 'worse' => []]]);

        $this->assertSameStored(['against' => 'active', 'better' => [], 'worse' => []], $this->getJson('/plexus/api/evaluations/'.$evaluation->getKey())->assertOk()->json('evaluation.compared'));
    }

    public function test_the_endpoint_sets_one_evaluation_against_another(): void
    {
        $base = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'ff']);
        $current = $this->evaluate($this->two, 'passed', '2026-11-28 10:00:00', ['a' => 'pp']);

        $response = $this->getJson("/plexus/api/evaluations/{$current->getKey()}/compare/{$base->getKey()}")->assertOk();
        $body = $response->json();

        $this->assertSame(['comparison'], array_keys($body));
        $this->assertSame($base->getKey(), $body['comparison']['with']['id']);
        $this->assertSame([['id' => 'a', 'before' => '0/2', 'after' => '2/2']], $body['comparison']['better']);
        $this->assertSame('plexus.api.evaluations.compare', $this->app['router']->getRoutes()->match(request()->create("/plexus/api/evaluations/{$current->getKey()}/compare/{$base->getKey()}"))->getName());
    }

    public function test_the_endpoint_refuses_what_cannot_be_compared(): void
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow']['slug'] = 'other';
        $elsewhere = $this->evaluate($this->app->make(Plexus::class)->import($file), 'passed', '2026-11-28 09:00:00');
        $passed = $this->evaluate($this->one, 'passed', '2026-11-28 09:00:00');
        $running = $this->evaluate($this->one, 'running', null);
        $error = $this->evaluate($this->one, 'error', '2026-11-28 09:00:00');
        $id = $passed->getKey();

        $this->getJson("/plexus/api/evaluations/{$id}/compare/{$id}")->assertStatus(422)->assertExactJson(['message' => 'Choose another evaluation.']);
        $this->getJson("/plexus/api/evaluations/{$id}/compare/{$elsewhere->getKey()}")->assertStatus(422)->assertExactJson(['message' => 'The two evaluations are of different flows.']);
        $message = 'An evaluation that has not ended as passed or failed cannot be compared.';
        $this->getJson("/plexus/api/evaluations/{$id}/compare/{$running->getKey()}")->assertStatus(422)->assertExactJson(['message' => $message]);
        $this->getJson("/plexus/api/evaluations/{$error->getKey()}/compare/{$id}")->assertStatus(422)->assertExactJson(['message' => $message]);
        foreach (["{$id}/compare/99999", "99999/compare/{$id}", "{$id}/compare/x", "x/compare/{$id}", "{$id}/compare/1.5", "{$id}/compare/-1", "{$id}/compare/".str_repeat('9', 30)] as $path) {
            $this->getJson('/plexus/api/evaluations/'.$path)->assertStatus(404)->assertExactJson(['message' => 'Not found.']);
        }
    }

    public function test_the_endpoint_needs_the_ability_to_view(): void
    {
        $a = $this->evaluate($this->one, 'passed', '2026-11-28 09:00:00');
        $b = $this->evaluate($this->one, 'failed', '2026-11-28 10:00:00');
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson("/plexus/api/evaluations/{$a->getKey()}/compare/{$b->getKey()}")->assertForbidden();
    }

    public function test_reading_writes_nothing(): void
    {
        $other = $this->evaluate($this->one, 'failed', '2026-11-28 09:00:00', ['a' => 'ff']);
        $a = $this->evaluate($this->two, 'passed', '2026-11-28 12:00:00', ['a' => 'pp'], ['started_at' => '2026-11-28 10:00:00']);
        $b = $this->evaluate($this->two, 'running', null);
        $before = $this->rows();

        foreach ([$a, $b] as $evaluation) {
            $this->getJson('/plexus/api/evaluations/'.$evaluation->getKey())->assertOk();
        }
        $this->getJson("/plexus/api/evaluations/{$a->getKey()}/compare/{$other->getKey()}")->assertOk();

        $this->assertEquals($before, $this->rows());
    }

    public function test_the_detail_is_asked_in_a_number_of_queries_that_does_not_grow_with_evaluations_or_results(): void
    {
        // The settings are read once per request; their cost is pinned in OptionsTest.
        app(Options::class)->get('abandoned_minutes');
        $counts = [];
        foreach ([2, 12] as $size) {
            while (Evaluation::count() < $size) {
                $this->evaluate($this->one, 'passed', '2026-11-27 09:00:00', ['a' => 'ppp', 'b' => 'pfp', 'c' => 'ppp'], ['started_at' => '2026-11-27 08:00:00']);
            }
            $ended = $this->evaluate($this->two, 'passed', '2026-11-28 09:00:00', ['a' => 'p', 'b' => 'p'], ['started_at' => '2026-11-28 08:00:00']);
            $counts['ended'][] = $this->queries(fn () => $this->getJson('/plexus/api/evaluations/'.$ended->getKey())->assertOk());
            $running = $this->evaluate($this->two, 'running', null, [], ['started_at' => '2026-11-29 08:00:00']);
            $counts['running'][] = $this->queries(fn () => $this->getJson('/plexus/api/evaluations/'.$running->getKey())->assertOk());
        }

        // The evaluation, its flow, its version and its results; its comparison (the one before with its version,
        // both sets of results, and the plays overruled on each); the chooser (the others with their versions).
        $this->assertSame([11, 11], $counts['ended']);
        // The same without the comparison, and whether it is abandoned: that reads the flows of the running evaluations (the line of each is the longer of the minutes and its worker's timeout).
        $this->assertSame([8, 8], $counts['running']);
    }

    public function test_the_endpoint_is_asked_in_a_fixed_number_of_queries(): void
    {
        $counts = [];
        foreach ([2, 12] as $size) {
            while (Evaluation::count() < $size) {
                $this->evaluate($this->one, 'passed', '2026-11-28 09:00:00', ['a' => 'ppp', 'b' => 'pfp', 'c' => 'ppp', 'd' => 'ppp']);
            }
            $a = Evaluation::orderBy('id')->first();
            $b = Evaluation::orderByDesc('id')->first();
            $counts[] = $this->queries(fn () => $this->getJson("/plexus/api/evaluations/{$b->getKey()}/compare/{$a->getKey()}")->assertOk());
        }

        // The two evaluations, each with its flow and its version, the results of each, and the plays overruled on both.
        $this->assertSame([9, 9], $counts);
    }
}
