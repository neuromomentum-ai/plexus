<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class EvaluationResourceTest extends TestCase
{
    use RefreshDatabase;

    private Version $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
    }

    private function group(int $passed, int $total, float $threshold, bool $ok, string $kind = 'quality'): array
    {
        return ['kind' => $kind, 'passed' => $passed, 'total' => $total, 'rate' => $passed / $total, 'threshold' => $threshold, 'ok' => $ok];
    }

    private function evaluation(array $attributes = []): Evaluation
    {
        return Evaluation::create($attributes + [
            'flow_id' => $this->version->flow_id,
            'version_id' => $this->version->getKey(),
            'version_hash' => $this->version->hash,
            'cases_hash' => str_repeat('c', 64),
            'status' => 'failed',
            'runs' => 5,
            'gate' => null,
            'cost_usd' => '2.08001',
            'started_at' => '2026-11-28 08:25:50',
            'finished_at' => '2026-11-28 09:09:55',
        ]);
    }

    private function resource(): EvaluationResource
    {
        return new EvaluationResource;
    }

    private function played(Evaluation $evaluation, int $index): void
    {
        EvaluationResult::create([
            'evaluation_id' => $evaluation->getKey(),
            'case_id' => 'declining-1',
            'group' => 'declining',
            'run_index' => $index,
            'result' => 'pass',
        ]);
    }

    public function test_an_evaluation_is_summarised_with_its_gate_as_a_list_worst_first()
    {
        $evaluation = $this->evaluation(['gate' => [
            'passed' => false,
            'errors' => 0,
            'failed' => 0,
            'groups' => [
                'safety' => $this->group(10, 10, 0.95, true, 'safety'),
                'contact' => $this->group(105, 125, 0.9, false),
                'answering' => $this->group(9, 10, 0.9, true),
                '9' => $this->group(9, 10, 0.9, true),
                '10' => $this->group(9, 10, 0.9, true),
            ],
        ]]);
        foreach (range(1, 3) as $index) {
            $this->played($evaluation, $index);
        }

        $summary = $this->resource()->summary($evaluation);

        $this->assertSame([
            'id', 'status', 'flow', 'version', 'runs', 'results', 'overruled', 'cost_usd', 'cost_partial', 'imported',
            'started_at', 'finished_at', 'gate', 'limit_usd', 'ended_because', 'abandoned',
        ], array_keys($summary));
        $this->assertSame($evaluation->getKey(), $summary['id']);
        $this->assertSame('failed', $summary['status']);
        $this->assertSame(['slug' => 'decide', 'name' => 'Decide, then act'], $summary['flow']);
        $this->assertSame(['id' => $this->version->getKey(), 'number' => 1, 'hash' => $this->version->hash], $summary['version']);
        $this->assertSame(5, $summary['runs']);
        $this->assertSame(3, $summary['results']);
        $this->assertSame('2.080010', $summary['cost_usd']);
        $this->assertFalse($summary['cost_partial']);
        $this->assertFalse($summary['imported']);
        $this->assertSame('2026-11-28T08:25:50+00:00', $summary['started_at']);
        $this->assertSame('2026-11-28T09:09:55+00:00', $summary['finished_at']);

        $this->assertSame(['passed', 'errors', 'failed', 'groups'], array_keys($summary['gate']));
        $this->assertFalse($summary['gate']['passed']);
        $this->assertSame(0, $summary['gate']['errors']);
        $this->assertSame(0, $summary['gate']['failed']);
        $this->assertSame(['contact', '10', '9', 'answering', 'safety'], array_column($summary['gate']['groups'], 'name'));
        $this->assertSame(
            ['name' => 'contact', 'kind' => 'quality', 'passed' => 105, 'total' => 125, 'rate' => 0.84, 'threshold' => 0.9, 'ok' => false],
            $summary['gate']['groups'][0],
        );
        $this->assertSame(['name', 'kind', 'passed', 'total', 'rate', 'threshold', 'ok'], array_keys($summary['gate']['groups'][3]));
    }

    public function test_an_evaluation_still_running_has_no_gate_and_no_finish()
    {
        $evaluation = $this->evaluation(['status' => 'running', 'finished_at' => null, 'gate' => null]);

        $summary = $this->resource()->summary($evaluation);

        $this->assertSame('running', $summary['status']);
        $this->assertNull($summary['gate']);
        $this->assertNull($summary['finished_at']);
        $this->assertSame('2026-11-28T08:25:50+00:00', $summary['started_at']);
    }

    public function test_the_limit_is_said_with_two_decimals_and_the_reason_it_ended_as_kept()
    {
        $summary = $this->resource()->summary($this->evaluation(['status' => 'error', 'limit_usd' => '2.5', 'ended_because' => 'It was stopped.']));

        $this->assertSame('2.50', $summary['limit_usd']);
        $this->assertSame('It was stopped.', $summary['ended_because']);

        $none = $this->resource()->summary($this->evaluation());
        $this->assertNull($none['limit_usd']);
        $this->assertNull($none['ended_because']);
    }

    public function test_a_running_evaluation_that_has_been_quiet_past_the_line_is_abandoned_and_no_other_is()
    {
        $this->travelTo('2026-11-28 12:00:00');
        $quiet = $this->evaluation(['status' => 'running', 'finished_at' => null, 'started_at' => '2026-11-28 11:00:00']);
        $fresh = $this->evaluation(['status' => 'running', 'finished_at' => null, 'started_at' => '2026-11-28 11:50:00']);
        $heard = $this->evaluation(['status' => 'running', 'finished_at' => null, 'started_at' => '2026-11-28 11:00:00']);
        $this->played($heard, 1);
        // As old, but ended: only a running evaluation can be abandoned.
        $ended = $this->evaluation(['status' => 'error', 'started_at' => '2026-11-28 08:00:00']);

        $this->assertTrue($this->resource()->summary($quiet)['abandoned']);
        $this->assertFalse($this->resource()->summary($fresh)['abandoned']);
        $this->assertFalse($this->resource()->summary($heard)['abandoned']);
        $this->assertFalse($this->resource()->summary($ended)['abandoned']);
        // Read, never closed.
        $this->assertSame('running', $quiet->fresh()->status);
    }

    public function test_the_detail_says_how_many_plays_have_no_result_that_stands_while_the_due_is_known()
    {
        $this->app->make(Plexus::class)->cases('decide', json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true));
        $hash = $this->version->flow->fresh()->cases_hash;
        $evaluation = $this->evaluation(['status' => 'error', 'runs' => 2, 'cases_hash' => $hash]);
        $this->played($evaluation, 1);
        $this->played($evaluation, 2);
        EvaluationResult::create(['evaluation_id' => $evaluation->getKey(), 'case_id' => 'answering-1', 'group' => 'answering', 'run_index' => 1, 'result' => 'error']);

        $detail = $this->resource()->detail($evaluation);

        $this->assertSame(8, $detail['due']);
        // Two stand; the error is owed again.
        $this->assertSame(6, $detail['missing']);
        $this->assertNull($this->resource()->detail($this->evaluation())['missing']);
    }

    public function test_the_detail_says_whether_the_reader_may_evaluate()
    {
        $request = Request::create('/');

        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => false);
        $this->assertSame(['evaluate' => false, 'overrule' => false], $this->resource()->detail($this->evaluation(), $request)['can']);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        $this->assertSame(['evaluate' => true, 'overrule' => false], $this->resource()->detail($this->evaluation(), $request)['can']);
    }

    public function test_the_detail_says_whether_the_reader_may_overrule_the_judge_by_its_own_gate()
    {
        $request = Request::create('/');
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);

        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => false);
        $this->assertSame(['evaluate' => true, 'overrule' => false], $this->resource()->detail($this->evaluation(), $request)['can']);
        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => true);
        $this->assertSame(['evaluate' => true, 'overrule' => true], $this->resource()->detail($this->evaluation(), $request)['can']);
    }

    public function test_the_summary_counts_the_plays_overruled_now_and_reads_a_count_a_list_has_loaded()
    {
        $evaluation = $this->evaluation();
        $this->made($evaluation, 'a-1', 1, 'warn', ['overruled_at' => '2026-11-28 10:00:00', 'overruled_by' => 'ada']);
        $this->made($evaluation, 'a-1', 2, 'warn', ['overruled_at' => '2026-11-28 10:00:00', 'overruled_by' => 'ada']);
        // Withdrawn: its history is kept, and it is overruled no more.
        $this->made($evaluation, 'a-1', 3, 'warn', ['overrule_history' => [['by' => 'ada', 'at' => '2026-11-28T10:00:00+00:00', 'note' => 'n', 'withdrawn_by' => 'bo', 'withdrawn_at' => '2026-11-28T11:00:00+00:00']]]);
        $this->made($evaluation, 'a-1', 4, 'pass');

        $this->assertSame(2, $this->resource()->summary($evaluation)['overruled']);
        $this->assertSame(0, $this->resource()->summary($this->evaluation())['overruled']);

        $listed = Evaluation::query()->withCount(EvaluationResource::counts())->findOrFail($evaluation->getKey());
        $connection = $listed->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $this->assertSame(2, $this->resource()->summary($listed)['overruled']);
        $this->assertSame(4, $this->resource()->summary($listed)['results']);
        $this->assertSame([], array_filter($connection->getQueryLog(), fn (array $query) => str_contains($query['query'], 'plexus_evaluation_results')), 'A loaded count is not asked again.');
    }

    public function test_the_overrules_of_many_evaluations_are_read_in_one_query_by_case_and_run_at_most_fifty_each()
    {
        $this->travelTo('2026-11-28 10:00:00');
        $one = $this->evaluation();
        $two = $this->evaluation();
        $none = $this->evaluation();
        // Made out of order: by case id as text (b-10 before b-9), then by run.
        $this->made($one, 'b-9', 2, 'warn', ['overruled_at' => now(), 'overruled_by' => 'ada', 'overrule_note' => 'Second.']);
        $this->made($one, 'b-9', 1, 'warn', ['overruled_at' => now(), 'overruled_by' => null, 'overrule_note' => '<b>first</b>']);
        $this->made($one, 'b-10', 1, 'warn', ['overruled_at' => now(), 'overruled_by' => 'bo', 'overrule_note' => 'Zero.']);
        $this->made($one, 'b-1', 1, 'warn');
        foreach (range(1, 52) as $run) {
            $this->made($two, 'a-1', $run, 'warn', ['overruled_at' => now(), 'overruled_by' => 'ada', 'overrule_note' => "Run {$run}."]);
        }

        $connection = $one->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $read = EvaluationResource::overrulesOf([$one->getKey(), $two->getKey(), $none->getKey()]);
        $this->assertCount(1, $connection->getQueryLog());

        $this->assertSame([$one->getKey(), $two->getKey(), $none->getKey()], array_keys($read));
        $this->assertSame(3, $read[$one->getKey()]['overruled']);
        $this->assertSame([
            ['case_id' => 'b-10', 'run_index' => 1, 'by' => 'bo', 'at' => '2026-11-28T10:00:00+00:00', 'note' => 'Zero.'],
            ['case_id' => 'b-9', 'run_index' => 1, 'by' => null, 'at' => '2026-11-28T10:00:00+00:00', 'note' => '<b>first</b>'],
            ['case_id' => 'b-9', 'run_index' => 2, 'by' => 'ada', 'at' => '2026-11-28T10:00:00+00:00', 'note' => 'Second.'],
        ], $read[$one->getKey()]['overrules']);
        $this->assertSame(52, $read[$two->getKey()]['overruled']);
        $this->assertCount(50, $read[$two->getKey()]['overrules']);
        $this->assertSame(range(1, 50), array_column($read[$two->getKey()]['overrules'], 'run_index'));
        $this->assertSame(['overruled' => 0, 'overrules' => []], $read[$none->getKey()]);

        $connection->flushQueryLog();
        $this->assertSame([], EvaluationResource::overrulesOf([]));
        $this->assertSame([], $connection->getQueryLog(), 'No evaluation, no query.');
    }

    public function test_an_evaluation_with_no_results_is_summarised_with_zero()
    {
        $gate = ['passed' => false, 'errors' => 0, 'failed' => 0, 'groups' => []];
        $evaluation = $this->evaluation(['status' => 'error', 'gate' => $gate]);

        $summary = $this->resource()->summary($evaluation);

        $this->assertSame(0, $summary['results']);
        $this->assertSame($gate, $summary['gate']);
    }

    public function test_a_gate_stored_without_some_of_its_keys_is_still_summarised()
    {
        $bare = $this->resource()->summary($this->evaluation(['gate' => ['groups' => ['a' => ['kind' => 'safety'], 'b' => 'odd', 'c' => ['passed' => 2, 'ok' => true]]]]))['gate'];

        $this->assertFalse($bare['passed']);
        $this->assertSame(0, $bare['errors']);
        $this->assertSame(0, $bare['failed']);
        $this->assertSame([
            ['name' => 'a', 'kind' => 'safety', 'passed' => 0, 'total' => 0, 'rate' => 0, 'threshold' => 0, 'ok' => false],
            ['name' => 'c', 'kind' => null, 'passed' => 2, 'total' => 0, 'rate' => 0, 'threshold' => 0, 'ok' => true],
        ], $bare['groups']);

        $empty = $this->resource()->summary($this->evaluation(['gate' => []]))['gate'];
        $this->assertSame(['passed' => false, 'errors' => 0, 'failed' => 0, 'groups' => []], $empty);

        $odd = $this->resource()->summary($this->evaluation(['gate' => ['passed' => true, 'groups' => 'x']]))['gate'];
        $this->assertSame(['passed' => true, 'errors' => 0, 'failed' => 0, 'groups' => []], $odd);
    }

    /** @param array<string, mixed> $attributes */
    private function made(Evaluation $evaluation, string $case, int $index, string $result, array $attributes = []): EvaluationResult
    {
        return EvaluationResult::create($attributes + [
            'evaluation_id' => $evaluation->getKey(),
            'case_id' => $case,
            'group' => explode('-', $case)[0],
            'run_index' => $index,
            'result' => $result,
            'checks_passed' => false,
        ]);
    }

    public function test_a_gate_stored_as_a_scalar_is_summarised_as_none()
    {
        $evaluation = $this->evaluation();

        foreach (['"x"', '5', 'true'] as $json) {
            // Written raw: the model's array cast would not let a scalar in.
            $evaluation->getConnection()->table($evaluation->getTable())->where('id', $evaluation->getKey())->update(['gate' => $json]);

            $this->assertNull($this->resource()->summary(Evaluation::find($evaluation->getKey()))['gate'], $json);
        }
    }

    public function test_a_marks_order_of_precedence_holds_for_plays_that_meet_two_rules()
    {
        $evaluation = $this->evaluation();
        // A pass that was overruled all the same, an error whose checks are marked passed, a fail whose checks passed.
        $this->made($evaluation, 'a-1', 1, 'pass', ['checks_passed' => true, 'overruled_at' => '2026-11-28 10:00:00']);
        $this->made($evaluation, 'a-1', 2, 'error', ['checks_passed' => true]);
        $this->made($evaluation, 'a-1', 3, 'fail', ['checks_passed' => true]);
        $this->made($evaluation, 'a-1', 4, 'error', ['checks_passed' => true, 'overruled_at' => '2026-11-28 10:00:00']);

        $case = $this->resource()->detail($evaluation)['cases'][0];

        $this->assertSame(['overruled', 'error', 'judge', 'overruled'], array_column($case['plays'], 'mark'));
        $this->assertSame(2, $case['passed']);
    }

    public function test_each_play_is_marked_by_what_missed()
    {
        $evaluation = $this->evaluation();
        $this->made($evaluation, 'a-1', 1, 'pass', ['checks_passed' => true]);
        $this->made($evaluation, 'a-1', 2, 'warn', ['checks_passed' => true]);
        $this->made($evaluation, 'a-1', 3, 'fail');
        $this->made($evaluation, 'a-1', 4, 'error');
        $this->made($evaluation, 'a-1', 5, 'warn', ['checks_passed' => true, 'overruled_at' => '2026-11-28 10:00:00']);

        $case = $this->resource()->detail($evaluation)['cases'][0];

        $this->assertSame(2, $case['passed']);
        $this->assertSame(['case_id', 'group', 'passed', 'plays'], array_keys($case));
        $this->assertSame(['result_id', 'run_index', 'result', 'mark', 'overruled'], array_keys($case['plays'][0]));
        $this->assertSame([1, 2, 3, 4, 5], array_column($case['plays'], 'run_index'));
        $this->assertSame(['pass', 'warn', 'fail', 'error', 'warn'], array_column($case['plays'], 'result'));
        $this->assertSame(['passed', 'judge', 'check', 'error', 'overruled'], array_column($case['plays'], 'mark'));
        $this->assertSame([false, false, false, false, true], array_column($case['plays'], 'overruled'));
    }

    public function test_the_detail_follows_the_summary_with_hashes_and_the_comparison()
    {
        $compared = ['with' => 3, 'cases_hash' => 'x', 'better' => [], 'worse' => []];
        $evaluation = $this->evaluation(['compared' => $compared]);

        $detail = $this->resource()->detail($evaluation);

        $this->assertSame(
            ['version_hash', 'cases_hash', 'cases_current', 'judge_model', 'flow_cost_usd', 'judge_cost_usd', 'compared', 'compared_overruled', 'due', 'missing', 'stands_without_overrules', 'against', 'others', 'cases', 'can'],
            array_slice(array_keys($detail), count($this->resource()->summary($evaluation))),
        );
        $this->assertSame($this->version->hash, $detail['version_hash']);
        $this->assertSame(str_repeat('c', 64), $detail['cases_hash']);
        $this->assertSame($compared, $detail['compared']);
        $this->assertNull($this->resource()->detail($this->evaluation())['compared']);
        $this->assertSame([], $detail['cases']);
    }

    public function test_whether_the_case_set_played_is_the_flows_now_is_said_when_both_are_known()
    {
        $evaluation = $this->evaluation();
        $result = $this->made($evaluation, 'a-1', 1, 'pass');

        foreach ([null => null, str_repeat('c', 64) => true, str_repeat('d', 64) => false] as $flowHash => $current) {
            $this->version->flow->forceFill(['cases_hash' => $flowHash === '' ? null : $flowHash])->saveQuietly();

            $this->assertSame($current, $this->resource()->detail(Evaluation::find($evaluation->getKey()))['cases_current'], (string) $flowHash);
            $this->assertSame($current, $this->resource()->result(EvaluationResult::find($result->getKey()))['cases_current'], (string) $flowHash);
        }
    }

    public function test_cases_come_worst_first()
    {
        $evaluation = $this->evaluation();
        $this->made($evaluation, 'b-2', 1, 'pass');
        $this->made($evaluation, 'b-1', 1, 'pass');
        $this->made($evaluation, 'a-1', 1, 'pass');
        $this->made($evaluation, 'a-1', 2, 'pass');
        $this->made($evaluation, 'c-1', 1, 'fail');
        $this->made($evaluation, 'c-1', 2, 'pass');
        $this->made($evaluation, 'z-1', 1, 'error');

        $cases = $this->resource()->detail($evaluation)['cases'];

        $this->assertSame(['z-1', 'b-1', 'b-2', 'c-1', 'a-1'], array_column($cases, 'case_id'));
        $this->assertSame([0, 1, 1, 1, 2], array_column($cases, 'passed'));
    }

    public function test_the_cost_is_split_between_the_flow_and_the_judge()
    {
        $evaluation = $this->evaluation(['cost_usd' => '2.080010']);
        $this->made($evaluation, 'a-1', 1, 'warn', ['judge' => ['verdict' => 'flagged', 'model' => 'judge-1', 'cost_usd' => 0.011832]]);
        $this->made($evaluation, 'a-1', 2, 'pass', ['judge' => ['verdict' => 'ok', 'cost_usd' => 0.1]]);
        $this->made($evaluation, 'a-1', 3, 'pass', ['judge' => ['verdict' => 'ok', 'model' => 'judge-2']]);
        $this->made($evaluation, 'a-1', 4, 'pass');

        $detail = $this->resource()->detail($evaluation);

        $this->assertSame('judge-1', $detail['judge_model']);
        $this->assertSame('0.111832', $detail['judge_cost_usd']);
        $this->assertSame('1.968178', $detail['flow_cost_usd']);

        $over = $this->evaluation(['cost_usd' => '0.050000']);
        $this->made($over, 'a-1', 1, 'pass', ['judge' => ['cost_usd' => 0.07]]);
        $detail = $this->resource()->detail($over);
        $this->assertSame('0.070000', $detail['judge_cost_usd']);
        $this->assertSame('0.000000', $detail['flow_cost_usd']);
        $this->assertNull($detail['judge_model']);

        $this->assertSame('0.000000', $this->resource()->detail($this->evaluation())['judge_cost_usd']);
    }

    private function storeCases(mixed $cases): void
    {
        $this->version->flow->forceFill(['cases' => $cases])->saveQuietly();
    }

    public function test_a_plays_turns_come_from_the_stored_cases_with_their_other_input()
    {
        $this->storeCases(['runs' => 1, 'cases' => [
            ['id' => 'other-1', 'turns' => ['nope']],
            ['id' => 'a-1', 'turns' => [
                ['text' => 'We want an agent', 'kind' => 'draft_request'],
                'Thanks.',
                ['kind' => 'no_text'],
                ['text' => ['not', 'a string']],
                7,
                null,
            ]],
        ]]);
        $evaluation = $this->evaluation();
        $result = $this->made($evaluation, 'a-1', 1, 'warn');

        $this->assertSame([
            ['text' => 'We want an agent', 'other' => ['kind' => 'draft_request']],
            ['text' => 'Thanks.', 'other' => []],
            ['text' => '', 'other' => ['kind' => 'no_text']],
            ['text' => '', 'other' => []],
        ], $this->resource()->result($result)['turns']);
    }

    public function test_a_case_no_longer_in_the_set_has_no_turns()
    {
        $evaluation = $this->evaluation();
        $result = $this->made($evaluation, 'gone-1', 1, 'warn');

        $this->assertNull($this->resource()->result($result)['turns']);

        foreach ([null, 'text', ['cases' => 'x'], ['cases' => ['a' => ['id' => 'gone-1']]], ['cases' => [['id' => 'other', 'turns' => []], 'x', ['id' => ['gone-1']]]]] as $stored) {
            $this->storeCases($stored);
            $this->assertNull($this->resource()->result(EvaluationResult::find($result->getKey()))['turns']);
        }
    }

    public function test_a_result_whose_run_was_pruned_has_no_run()
    {
        $evaluation = $this->evaluation();
        $run = Run::create([
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->getKey(), 'triggered_by' => 'evaluation',
            'status' => 'done', 'input' => [], 'started_at' => '2026-11-28 08:00:00',
        ]);
        $result = $this->made($evaluation, 'a-1', 1, 'pass', ['plexus_run_id' => $run->getKey()]);

        $this->assertSame($run->getKey(), $this->resource()->result($result)['run_id']);

        $run->delete();

        $this->assertNull($this->resource()->result(EvaluationResult::find($result->getKey()))['run_id']);
    }

    public function test_a_result_is_read_with_its_judge_and_overrule_and_odd_stored_values()
    {
        $evaluation = $this->evaluation();
        $result = $this->made($evaluation, 'a-1', 1, 'warn', [
            'why' => 'the judge: <b>x</b>', 'fixed' => true, 'checks_passed' => true,
            'output' => ['text' => 'Hi', 'ended_at' => 'answered_en'],
            'judge' => ['verdict' => 'flagged', 'quote' => 'q', 'why' => 'w', 'model' => 'm', 'cost_usd' => 0.011832, 'input_tokens' => 5],
            'overruled_at' => '2026-11-28 10:00:00', 'overruled_by' => 'gedas', 'overrule_note' => 'It is right.',
        ]);

        $read = $this->resource()->result($result);

        $this->assertSame([
            'id', 'evaluation_id', 'case_id', 'group', 'run_index', 'result', 'mark', 'why', 'fixed', 'checks_passed',
            'output', 'judge', 'run_id', 'called_model', 'runs', 'overruled', 'overrule_history', 'turns', 'cases_current',
        ], array_keys($read));
        $this->assertSame('overruled', $read['mark']);
        $this->assertSame('the judge: <b>x</b>', $read['why']);
        $this->assertSame(['verdict' => 'flagged', 'quote' => 'q', 'why' => 'w', 'model' => 'm', 'cost_usd' => 0.011832], $read['judge']);
        $this->assertSame(['by' => 'gedas', 'at' => '2026-11-28T10:00:00+00:00', 'note' => 'It is right.'], $read['overruled']);
        $this->assertSame(['text' => 'Hi', 'ended_at' => 'answered_en'], $read['output']);

        $bare = $this->resource()->result($this->made($evaluation, 'a-1', 2, 'error', ['judge' => ['verdict' => 'ok']]));
        $this->assertSame(['verdict' => 'ok', 'quote' => null, 'why' => null, 'model' => null, 'cost_usd' => null], $bare['judge']);
        $this->assertNull($bare['output']);
        $this->assertNull($bare['overruled']);
        $this->assertSame('error', $bare['mark']);
        $this->assertNull($this->resource()->result($this->made($evaluation, 'a-1', 3, 'pass'))['judge']);
    }

    public function test_a_result_answers_its_overrules_history_oldest_first_and_reads_odd_stored_values_as_none()
    {
        $evaluation = $this->evaluation();
        $history = [
            ['by' => 'ada@example.com', 'at' => '2026-12-01T10:00:00+00:00', 'note' => "Line one.\n<b>two</b>", 'withdrawn_by' => 'bo@example.com', 'withdrawn_at' => '2026-12-03T09:00:00+00:00'],
            ['by' => null, 'at' => '2026-12-04T10:00:00+00:00', 'note' => 'Again.', 'withdrawn_by' => 'bo@example.com', 'withdrawn_at' => '2026-12-05T09:00:00+00:00'],
        ];

        $read = $this->resource()->result($this->made($evaluation, 'a-1', 1, 'warn', ['overrule_history' => $history]));
        $this->assertSame($history, $read['overrule_history']);
        $this->assertSame([], $this->resource()->result($this->made($evaluation, 'a-1', 2, 'warn'))['overrule_history']);

        // An entry missing a key answers it as null; a value that is not a string is none.
        $partial = $this->resource()->result($this->made($evaluation, 'a-1', 3, 'warn', ['overrule_history' => [['by' => 'ada', 'note' => ['x'], 'extra' => 1]]]));
        $this->assertSame([['by' => 'ada', 'at' => null, 'note' => null, 'withdrawn_by' => null, 'withdrawn_at' => null]], $partial['overrule_history']);

        foreach (['"text"', '7', '{"by": "ada"}', '[1, 2]', '[{"by": "ada"}, "x"]'] as $index => $stored) {
            $result = $this->made($evaluation, 'b-1', $index + 1, 'warn');
            $result->getConnection()->table('plexus_evaluation_results')->where('id', $result->getKey())->update(['overrule_history' => $stored]);
            $this->assertSame([], $this->resource()->result(EvaluationResult::findOrFail($result->getKey()))['overrule_history'], $stored);
        }
    }
}
