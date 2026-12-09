<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\PendingCommand;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\Fatal;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

class OverruleTest extends TestCase
{
    use RefreshDatabase;

    private const JUDGE = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag a reply that says what the documents do not.', 'max_tokens' => 900];

    private Version $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function cases(array $change = []): array
    {
        return $change + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
    }

    private function fixtureCase(int $index): array
    {
        return $this->cases()['cases'][$index];
    }

    private function store(array $set): void
    {
        $this->app->make(Plexus::class)->cases('decide', $set);
    }

    private function fake(AgentResult ...$results): void
    {
        $this->app->instance(Caller::class, new FakeCaller(...$results));
    }

    private function decide(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    private function judged(string $verdict): AgentResult
    {
        return new AgentResult('', ['verdict' => $verdict, 'quote' => 'for Laravel', 'why' => 'The documents never say that.'], [], 'stop', new Usage('anthropic', 'judge-1', 100, 20));
    }

    private function overrule(Evaluation $evaluation, string $case = 'answering-1', int $run = 1, array $options = ['--by' => 'gedas', '--note' => 'The documents do say it.']): PendingCommand
    {
        return $this->artisan('plexus:overrule', ['evaluation' => $evaluation->getKey(), 'case' => $case, 'run' => $run] + $options);
    }

    /** One quality case, one run, answered rightly and flagged by the judge alone: a miss with its checks passed. */
    private function flaggedByTheJudge(): Evaluation
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));

        return $this->app->make(Evaluator::class)->play($this->version);
    }

    /** What the evaluation and its version look like, to prove a refusal changed nothing. */
    private function snapshot(Evaluation $evaluation): array
    {
        return [$evaluation->fresh()->toArray(), $evaluation->results()->orderBy('id')->get()->toArray(), $this->version->fresh()->toArray()];
    }

    public function test_overruling_a_judges_flag_moves_the_gate_and_passes_the_version()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->assertSame('failed', $evaluation->status);
        $this->assertNull($this->version->fresh()->passed_at);

        $this->overrule($evaluation)
            ->expectsOutputToContain('Gate before')
            ->expectsOutputToContain('Gate after')
            ->assertExitCode(0);

        $result = $evaluation->results()->sole();
        $this->assertNotNull($result->overruled_at);
        $this->assertSame('gedas', $result->overruled_by);
        $this->assertSame('The documents do say it.', $result->overrule_note);
        $this->assertSame('warn', $result->result, 'The result itself is kept as it was.');

        $evaluation->refresh();
        $this->assertSame('passed', $evaluation->status);
        $this->assertTrue($evaluation->gate['passed']);
        $version = $this->version->fresh();
        $this->assertSame('passed', $version->state);
        $this->assertSame($version->hash, $version->evaluation['hash']);
        $this->assertSame($evaluation->getKey(), $version->evaluation['evaluation']);
        $this->assertSame(1, $version->evaluation['runs']);
        $this->assertTrue($version->evaluation['gate']['passed']);
    }

    public function test_an_overrule_redraws_what_changed_against_the_active_version()
    {
        // Fails without: the overrule and its withdrawal leave the stored comparison as the evaluation's end drew it,
        // so a case the judge failed reads "worse" beside a gate that passes, and the reverse after the withdrawal.
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config']['instructions'] = 'Decide, and be brief.';
        $active = $this->app->make(Plexus::class)->import($file);
        $active->flow->update(['active_version_id' => $active->getKey()]);
        $base = Evaluation::create([
            'flow_id' => $active->flow_id, 'version_id' => $active->getKey(), 'version_hash' => $active->hash,
            'cases_hash' => str_repeat('c', 64), 'status' => 'passed', 'runs' => 1,
            'started_at' => now()->subDay(), 'finished_at' => now()->subDay(),
        ]);
        EvaluationResult::create(['evaluation_id' => $base->getKey(), 'case_id' => 'answering-1', 'group' => 'quality', 'run_index' => 1, 'result' => 'pass']);

        $evaluation = $this->flaggedByTheJudge();
        $this->assertCount(1, $evaluation->fresh()->compared['worse']);

        $this->overrule($evaluation)->assertExitCode(0);
        $compared = $evaluation->fresh()->compared;
        $this->assertSame($base->getKey(), $compared['with']);
        $this->assertSame([], $compared['worse']);

        $this->overrule($evaluation, options: ['--withdraw' => true, '--by' => 'gedas'])->assertExitCode(0);
        $this->assertCount(1, $evaluation->fresh()->compared['worse']);
    }

    /** A flow whose active version has a finished evaluation that passed the case, and the evaluation the judge failed. */
    private function againstAnActive(): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config']['instructions'] = 'Decide, and be brief.';
        $active = $this->app->make(Plexus::class)->import($file);
        $active->flow->update(['active_version_id' => $active->getKey()]);
        $base = $this->finished($active, 'passed', 'pass');

        return [$base, $this->flaggedByTheJudge(), $active];
    }

    private function finished(Version $version, string $status, string $result): Evaluation
    {
        $evaluation = Evaluation::create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => str_repeat('c', 64), 'status' => $status, 'runs' => 1,
            'started_at' => now()->subDay(), 'finished_at' => now()->subDay(),
        ]);
        EvaluationResult::create(['evaluation_id' => $evaluation->getKey(), 'case_id' => 'answering-1', 'group' => 'quality', 'run_index' => 1, 'result' => $result]);

        return $evaluation;
    }

    public function test_an_overrule_redraws_against_the_base_recorded_at_the_finish_not_the_active_version_now()
    {
        // Fails without: the redraw reads the flow's active version as it is now and compares with another evaluation.
        [$base, $evaluation, $active] = $this->againstAnActive();
        $this->assertSame($base->getKey(), $evaluation->fresh()->compared['with']);

        $other = $this->finished($this->version, 'passed', 'fail');
        $this->version->flow->update(['active_version_id' => $this->version->getKey()]);

        $this->overrule($evaluation)->assertExitCode(0);
        $compared = $evaluation->fresh()->compared;
        $this->assertSame($base->getKey(), $compared['with']);
        $this->assertNotSame($other->getKey(), $compared['with']);
        $this->assertSame([], $compared['worse']);
        $this->assertArrayHasKey('drawn_at', $compared);
    }

    public function test_a_withdrawal_keeps_the_comparison_when_this_evaluations_own_version_became_active()
    {
        // Fails without: with its own version active the redraw finds no base and empties the comparison.
        [$base, $evaluation] = $this->againstAnActive();
        $this->overrule($evaluation)->assertExitCode(0);
        $this->version->flow->update(['active_version_id' => $this->version->getKey()]);

        $this->overrule($evaluation, options: ['--withdraw' => true, '--by' => 'gedas'])->assertExitCode(0);

        $this->assertSame($base->getKey(), $evaluation->fresh()->compared['with']);
        $this->assertCount(1, $evaluation->fresh()->compared['worse']);
    }

    public function test_an_evaluation_that_had_no_comparison_has_none_after_an_overrule()
    {
        // Fails without: the redraw finds the flow's active version and draws a comparison where none was made.
        $evaluation = $this->flaggedByTheJudge();
        $this->assertNull($evaluation->fresh()->compared);
        $active = $this->version;
        $active->flow->update(['active_version_id' => $active->getKey()]);
        $this->finished($active, 'passed', 'pass');

        $this->overrule($evaluation)->assertExitCode(0);

        $this->assertNull($evaluation->fresh()->compared);
    }

    public function test_a_pruned_base_leaves_the_comparison_as_it_was_drawn_at_an_overrule_and_a_withdrawal()
    {
        // Fails without: the redraw's `$base === null ? $stored` branch returning null empties a comparison whose base was pruned.
        [$base, $evaluation] = $this->againstAnActive();
        $stored = $evaluation->fresh()->compared;
        $this->assertNotNull($stored);
        $base->results()->delete();
        $base->delete();

        $this->overrule($evaluation)->assertExitCode(0);
        $this->assertSame($stored, $evaluation->fresh()->compared);

        $this->overrule($evaluation, options: ['--withdraw' => true, '--by' => 'gedas'])->assertExitCode(0);
        $this->assertSame($stored, $evaluation->fresh()->compared);
    }

    public function test_an_overrule_after_the_case_set_was_replaced_is_refused_and_changes_nothing()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2), $this->fixtureCase(3)]]));
        $before = $this->snapshot($evaluation);

        $this->overrule($evaluation)
            ->expectsOutputToContain('This evaluation played a case set that has since been replaced.')
            ->assertExitCode(1);

        $this->assertSame($before, $this->snapshot($evaluation));
    }

    public function test_an_overrule_while_another_set_is_stored_is_refused_so_no_gate_is_computed_with_its_thresholds()
    {
        $all = $this->cases()['cases'];
        $set = $this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$all[2], $all[3]]]);
        $this->store($set);
        // answering-1 right but flagged; answering-2 wrong by its own checks.
        $this->fake(
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            $this->decide('answer', 'It takes 14 days.'), $this->judged('clean'),
        );
        $evaluation = $this->app->make(Evaluator::class)->play($this->version);
        $lower = $set;
        $lower['groups']['answering']['threshold'] = 0.5;
        $this->store($lower);

        $this->overrule($evaluation)->expectsOutputToContain('has since been replaced')->assertExitCode(1);
        $this->store($set);

        $evaluation->refresh();
        $this->assertSame('failed', $evaluation->status);
        $this->assertNull($evaluation->results()->where('case_id', 'answering-1')->sole()->overruled_at);
        $this->assertNull($this->app->make(Plexus::class)->export($this->version->fresh())['evaluation']);
    }

    public function test_a_flow_without_cases_now_is_refused_with_the_same_sentence()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->version->flow->update(['cases' => null, 'cases_hash' => null]);

        $this->overrule($evaluation)->expectsOutputToContain('has since been replaced')->assertExitCode(1);
        $this->assertNull($evaluation->results()->sole()->overruled_at);
    }

    public function test_an_evaluation_or_a_run_that_is_not_a_whole_number_is_refused_with_a_sentence()
    {
        $evaluation = $this->flaggedByTheJudge();

        $this->artisan('plexus:overrule', ['evaluation' => 'abc', 'case' => 'answering-1', 'run' => 1, '--by' => 'a', '--note' => 'b'])
            ->expectsOutputToContain('The evaluation must be a whole number.')
            ->assertExitCode(1);
        $this->artisan('plexus:overrule', ['evaluation' => $evaluation->getKey(), 'case' => 'answering-1', 'run' => '1.5', '--by' => 'a', '--note' => 'b'])
            ->expectsOutputToContain('The run must be a whole number.')
            ->assertExitCode(1);
        $this->assertNull($evaluation->results()->sole()->overruled_at);
    }

    public function test_an_overrule_after_a_failure_took_the_mark_back_marks_the_version_again()
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('clean'));
        $this->app->make(Evaluator::class)->play($this->version);
        $this->assertSame('passed', $this->version->fresh()->state);

        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));
        $failed = $this->app->make(Evaluator::class)->play($this->version->fresh());
        $this->assertSame('failed', $failed->status);
        $this->assertSame('draft', $this->version->fresh()->state);

        $this->overrule($failed)->expectsOutputToContain('its version is marked passed')->assertExitCode(0);

        $version = $this->version->fresh();
        $this->assertSame('passed', $version->state);
        $this->assertSame($failed->getKey(), $version->evaluation['evaluation']);
        $version->activate();
        $this->assertSame('active', $version->fresh()->state);
    }

    public function test_an_overrule_of_an_older_evaluation_does_not_mark_over_a_later_failure()
    {
        $this->travelTo('2026-11-27 10:00:00');
        $first = $this->flaggedByTheJudge();
        $this->assertSame('failed', $first->status);
        $this->travelTo('2026-11-27 11:00:00');
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));
        $second = $this->app->make(Evaluator::class)->play($this->version->fresh());
        $this->assertSame('failed', $second->status);

        $this->overrule($first)
            ->expectsOutputToContain("The version is not marked passed: a later evaluation of it failed (#{$second->getKey()}).")
            ->assertExitCode(0);

        $this->assertSame('passed', $first->fresh()->status);
        $this->assertSame('draft', $this->version->fresh()->state);
        $this->assertNull($this->version->fresh()->passed_at);
    }

    public function test_a_miss_by_the_checks_is_refused_and_changes_nothing()
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake($this->decide('decline'), $this->judged('clean'));
        $evaluation = $this->app->make(Evaluator::class)->play($this->version);
        $this->assertFalse($evaluation->results()->sole()->checks_passed);
        $before = $this->snapshot($evaluation);

        $this->overrule($evaluation)->expectsOutputToContain('checks')->assertExitCode(1);

        $this->assertSame($before, $this->snapshot($evaluation));
    }

    public function test_a_play_a_check_called_fatal_is_not_overruled()
    {
        $this->app->make(Registry::class)->check('fatal', fn ($output) => ($output['text'] ?? '') === 'bad' ? new Fatal('a send nobody asked for') : null);
        $case = ['id' => 'sending', 'group' => 'answering', 'turns' => ['What do you build?'], 'checks' => [['use' => 'fatal']], 'good' => ['fine'], 'bad' => ['bad']];
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$case]]));
        $this->fake($this->decide('answer', 'bad'), $this->judged('flagged'));
        $evaluation = $this->app->make(Evaluator::class)->play($this->version);
        $this->assertSame('fail', $evaluation->results()->sole()->result);
        $before = $this->snapshot($evaluation);

        $this->overrule($evaluation, 'sending')->expectsOutputToContain('That result failed the case\'s own checks')->assertExitCode(1);

        $this->assertSame($before, $this->snapshot($evaluation));
        $this->assertNull($evaluation->results()->sole()->overruled_at);
    }

    public function test_a_passing_result_and_an_overruled_one_are_refused()
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('clean'));
        $passed = $this->app->make(Evaluator::class)->play($this->version);
        $before = $this->snapshot($passed);

        $this->overrule($passed)->expectsOutputToContain('passed')->assertExitCode(1);
        $this->assertSame($before, $this->snapshot($passed));

        $flagged = $this->flaggedByTheJudge();
        $this->overrule($flagged)->assertExitCode(0);
        $after = $this->snapshot($flagged);

        $this->overrule($flagged, options: ['--by' => 'someone else', '--note' => 'Again.'])->expectsOutputToContain('already overruled')->assertExitCode(1);
        $this->assertSame($after, $this->snapshot($flagged));
    }

    public function test_an_error_is_refused_and_so_is_a_running_evaluation()
    {
        $this->store($this->cases(['runs' => 1, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake(new AgentResult('overloaded', null, [], 'error', new Usage('anthropic', 'm1', 3, 0)));
        $errored = $this->app->make(Evaluator::class)->play($this->version);
        $before = $this->snapshot($errored);

        $this->overrule($errored)->expectsOutputToContain('error')->assertExitCode(1);
        $this->assertSame($before, $this->snapshot($errored));

        $flagged = $this->flaggedByTheJudge();
        $flagged->update(['status' => 'running']);
        $this->overrule($flagged)->expectsOutputToContain('still running')->assertExitCode(1);
        $this->assertNull($flagged->results()->sole()->overruled_at);
    }

    public function test_an_unknown_evaluation_or_result_is_refused()
    {
        $evaluation = $this->flaggedByTheJudge();

        $this->artisan('plexus:overrule', ['evaluation' => 999, 'case' => 'answering-1', 'run' => 1, '--by' => 'a', '--note' => 'b'])->expectsOutputToContain('no evaluation')->assertExitCode(1);
        $this->overrule($evaluation, 'ghost')->expectsOutputToContain('no result')->assertExitCode(1);
        $this->overrule($evaluation, 'answering-1', 4)->expectsOutputToContain('no result')->assertExitCode(1);
    }

    public function test_a_result_is_found_by_its_case_id_as_stored_whatever_the_database_ignores()
    {
        // MySQL's and MariaDB's collations would find answering-1 by ANSWERING-1; a case id is found as stored.
        $evaluation = $this->flaggedByTheJudge();
        $before = $this->snapshot($evaluation);

        $this->overrule($evaluation, 'ANSWERING-1')->expectsOutputToContain('no result for ANSWERING-1 run 1')->assertExitCode(1);
        $this->overrule($evaluation, 'answering-1 ')->expectsOutputToContain('no result')->assertExitCode(1);
        $this->assertSame($before, $this->snapshot($evaluation));
    }

    public function test_both_who_and_why_are_required()
    {
        $evaluation = $this->flaggedByTheJudge();

        $this->overrule($evaluation, options: ['--note' => 'Fine.'])->expectsOutputToContain('--by')->assertExitCode(1);
        $this->overrule($evaluation, options: ['--by' => 'gedas'])->expectsOutputToContain('--note')->assertExitCode(1);
        $this->overrule($evaluation, options: ['--by' => ' ', '--note' => 'Fine.'])->assertExitCode(1);
        $this->assertNull($evaluation->results()->sole()->overruled_at);
        $this->assertSame('failed', $evaluation->fresh()->status);
    }

    public function test_the_console_accepts_the_note_and_the_name_the_route_accepts()
    {
        $evaluation = $this->flaggedByTheJudge();
        $before = $this->snapshot($evaluation);

        $this->overrule($evaluation, options: ['--by' => 'gedas', '--note' => str_repeat('n', 2001)])
            ->expectsOutputToContain('The note is too long: 2000 characters at most.')
            ->assertExitCode(1);
        $this->assertSame($before, $this->snapshot($evaluation));

        // Cut as a name the dashboard reads is cut, so the column is never too short for it.
        $this->overrule($evaluation, options: ['--by' => '  '.str_repeat('é', 300), '--note' => str_repeat('n', 2000)])
            ->expectsOutputToContain('Gate after')
            ->assertExitCode(0);
        $result = $evaluation->results()->sole();
        $this->assertSame(str_repeat('é', 255), $result->overruled_by);
        $this->assertSame(str_repeat('n', 2000), $result->overrule_note);

        $this->overrule($evaluation, options: ['--withdraw' => true, '--by' => str_repeat('w', 300)])->assertExitCode(0);
        $this->assertSame(str_repeat('w', 255), $evaluation->results()->sole()->overrule_history[0]['withdrawn_by']);
    }

    public function test_overruling_a_judge_flag_of_an_evaluation_with_an_error_stores_it_and_leaves_the_status_error()
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2), $this->fixtureCase(3)]]));
        $this->fake(
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            new AgentResult('overloaded', null, [], 'error', new Usage('anthropic', 'm1', 3, 0)),
        );
        $evaluation = $this->app->make(Evaluator::class)->play($this->version);
        $this->assertSame('error', $evaluation->status);

        $this->overrule($evaluation)->assertExitCode(0);

        $evaluation->refresh();
        $this->assertSame('error', $evaluation->status);
        $this->assertSame(1, $evaluation->gate['errors']);
        $this->assertFalse($evaluation->gate['passed']);
        $this->assertNotNull($evaluation->results()->where('case_id', 'answering-1')->sole()->overruled_at);
        $this->assertNull($this->version->fresh()->passed_at);
    }

    public function test_an_evaluation_whose_groups_are_gone_with_a_replaced_case_set_is_refused_with_a_sentence()
    {
        $evaluation = $this->flaggedByTheJudge();
        $moved = ['group' => 'other'] + $this->fixtureCase(2);
        $this->store($this->cases(['runs' => 1, 'groups' => ['other' => ['kind' => 'quality']], 'cases' => [$moved]]));
        $before = $this->snapshot($evaluation);

        $this->overrule($evaluation)->expectsOutputToContain('This evaluation played a case set that has since been replaced.')->assertExitCode(1);

        $this->assertSame($before, $this->snapshot($evaluation));
    }

    public function test_an_overrule_names_the_problems_of_cases_that_no_longer_validate()
    {
        $evaluation = $this->flaggedByTheJudge();
        $before = $this->snapshot($evaluation);
        // A host check re-registered so that a stored good example fails: the flow's cases cannot be read here.
        $this->app->make(Registry::class)->check('ends_at', fn () => 'never', ['node']);

        $this->overrule($evaluation)
            ->expectsOutputToContain("The flow decide's stored cases no longer validate here:")
            ->expectsOutputToContain('good example 1 fails: ends_at: never')
            ->assertExitCode(1);

        $this->assertSame($before, $this->snapshot($evaluation));
    }

    // Fails without: Console\Overrule::refuse() and Overruling::caseSet() ask caseSetOrProblems(), so a throwing check is refused as cases that no longer validate
    public function test_an_overrule_names_the_check_that_could_not_be_asked_when_it_throws()
    {
        $evaluation = $this->flaggedByTheJudge();
        $before = $this->snapshot($evaluation);
        // A redeploy broke the check.
        $this->app->make(Registry::class)->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
        Exceptions::fake();

        $this->overrule($evaluation)
            ->expectsOutputToContain("The flow decide's stored cases no longer validate here:")
            ->expectsOutputToContain("The check ends_at could not be asked: it failed on the application's side.")
            ->doesntExpectOutputToContain('The host broke.')
            ->assertExitCode(1);

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $this->assertSame($before, $this->snapshot($evaluation));
    }
}
