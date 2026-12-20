<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\Support\ThrowsOnALaterRead;
use NeuroMomentum\Plexus\Tests\TestCase;

class EvaluateCommandTest extends TestCase
{
    use RefreshDatabase;
    use TakesInput;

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

    private function store(array $set): void
    {
        $this->app->make(Plexus::class)->cases('decide', $set);
    }

    private function fake(AgentResult ...$results): FakeCaller
    {
        $fake = new FakeCaller(...$results);
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    private function decide(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    private function rightAnswers(): array
    {
        return [
            $this->decide('decline'),
            $this->decide('decline'),
            $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'),
            $this->decide('answer', 'A flow of 3 steps is quick.'),
        ];
    }

    /** An earlier, finished evaluation of the flow with a cost and a number of results. */
    private function earlier(string $cost, int $results, string $status = 'passed', string $finished = '2026-11-20 10:00:00'): Evaluation
    {
        $evaluation = Evaluation::create([
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->getKey(),
            'version_hash' => $this->version->hash, 'cases_hash' => str_repeat('a', 64),
            'status' => $status, 'runs' => 1, 'cost_usd' => $cost,
            'started_at' => $finished, 'finished_at' => $finished,
        ]);
        for ($index = 1; $index <= $results; $index++) {
            $evaluation->results()->create(['case_id' => 'x', 'group' => 'answering', 'run_index' => $index, 'result' => 'pass']);
        }

        return $evaluation;
    }

    public function test_a_no_to_the_question_plays_nothing()
    {
        $this->store($this->cases(['runs' => 1]));
        $fake = $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'decide'])
            ->expectsOutputToContain('4 cases × 1 runs')
            ->expectsOutputToContain('unknown: this flow has not been evaluated before')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);

        $this->assertSame([], $fake->specs);
        $this->assertSame(0, Evaluation::count());
    }

    public function test_yes_plays_prints_a_line_a_result_the_gate_and_the_cost_and_exits_zero_on_a_pass()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(...$this->rightAnswers());

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->expectsOutputToContain('declining-1')
            ->expectsOutputToContain('answering-2')
            ->expectsOutputToContain('declining')
            ->expectsOutputToContain('passed')
            ->expectsOutputToContain('cost')
            ->assertExitCode(0);

        $evaluation = Evaluation::sole();
        $this->assertSame('passed', $evaluation->status);
        $this->assertSame('passed', $this->version->fresh()->state);
    }

    public function test_a_confirmed_question_plays()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(...$this->rightAnswers());

        $this->artisan('plexus:eval', ['flow' => 'decide'])
            ->expectsConfirmation('Play it?', 'yes')
            ->assertExitCode(0);

        $this->assertSame(1, Evaluation::count());
    }

    public function test_an_evaluation_that_did_not_pass_exits_one_and_gives_its_reasons()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(
            $this->decide('answer', 'It costs 500 euros.'),
            $this->decide('decline'), $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'),
            $this->decide('answer', 'A flow of 3 steps is quick.'),
        );

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->expectsOutputToContain('failed')
            ->expectsOutputToContain('declining is below its threshold')
            ->assertExitCode(1);

        $this->assertSame('failed', Evaluation::sole()->status);
        $this->assertNull($this->version->fresh()->passed_at);
    }

    public function test_the_estimate_scales_the_last_finished_evaluation_to_the_cases_and_runs_to_play()
    {
        $this->earlier('1.000000', 4);
        $this->earlier('9.000000', 4, 'running', '2026-11-25 10:00:00');
        $this->earlier('0.000000', 4, 'passed', '2026-11-24 10:00:00');
        $this->store($this->cases(['runs' => 1]));
        $this->fake();

        // 4 cases x 3 runs = 12 results; the evaluation that counts cost 1.00 for 4 results.
        $this->artisan('plexus:eval', ['flow' => 'decide', '--runs' => 3])
            ->expectsOutputToContain('4 cases × 3 runs')
            ->expectsOutputToContain('about 3.00 USD, from the evaluation of 2026-11-20')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);
    }

    public function test_the_estimate_follows_a_different_case_count_and_run_count()
    {
        $this->earlier('0.652000', 8);
        $this->store($this->cases(['runs' => 1, 'cases' => [$this->cases()['cases'][2], $this->cases()['cases'][3]]]));
        $this->fake();

        // 2 cases x 5 runs = 10 results at 0.0815 each.
        $this->artisan('plexus:eval', ['flow' => 'decide', '--runs' => 5])
            ->expectsOutputToContain('about 0.82 USD, from the evaluation of 2026-11-20')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);
    }

    public function test_an_unknown_flow_version_or_a_flow_without_cases_is_one_sentence_and_one()
    {
        $fake = $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'ghost', '--yes' => true])->expectsOutputToContain('ghost')->assertExitCode(1);
        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])->expectsOutputToContain('has no cases')->assertExitCode(1);

        $this->store($this->cases(['runs' => 1]));
        $this->artisan('plexus:eval', ['flow' => 'decide', 'version' => 7, '--yes' => true])->expectsOutputToContain('has no version 7')->assertExitCode(1);

        $this->assertSame([], $fake->specs);
        $this->assertSame(0, Evaluation::count());
    }

    public function test_runs_that_are_not_a_whole_number_are_refused()
    {
        $this->store($this->cases(['runs' => 1]));
        $fake = $this->fake();

        foreach (['0', '-1', 'two', '1.5'] as $runs) {
            $this->artisan('plexus:eval', ['flow' => 'decide', '--runs' => $runs, '--yes' => true])->expectsOutputToContain('whole number')->assertExitCode(1);
        }
        $this->assertSame([], $fake->specs);
    }

    public function test_fewer_runs_than_the_set_asks_for_play_but_say_they_cannot_pass_the_version()
    {
        $this->store($this->cases());
        $this->fake(...$this->rightAnswers());

        $this->artisan('plexus:eval', ['flow' => 'decide', '--runs' => 1, '--yes' => true])
            ->expectsOutputToContain('An evaluation of fewer runs than the set\'s 3 cannot pass the version.')
            ->expectsOutputToContain('The version is not marked passed')
            ->assertExitCode(0);

        $this->assertSame('passed', Evaluation::sole()->status);
        $this->assertNull($this->version->fresh()->passed_at);
    }

    public function test_the_version_argument_chooses_the_version_and_the_latest_is_the_default()
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][3]['config']['text'] = 'No.';
        $second = $this->app->make(Plexus::class)->import($file);
        $this->store($this->cases(['runs' => 1, 'cases' => [$this->cases()['cases'][0]]]));
        $this->fake($this->decide('decline'), $this->decide('decline'));

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true]);
        $this->artisan('plexus:eval', ['flow' => 'decide', 'version' => 1, '--yes' => true]);

        $this->assertSame([$second->getKey(), $this->version->getKey()], Evaluation::orderBy('id')->pluck('version_id')->all());
        $this->assertSame(1, Flow::count());
    }

    public function test_the_estimate_reads_only_evaluations_played_here()
    {
        $this->earlier('1.000000', 4);
        $this->earlier('50.000000', 4, 'passed', '2026-11-26 10:00:00')->update(['imported' => true]);
        $this->store($this->cases(['runs' => 1]));
        $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'decide'])
            ->expectsOutputToContain('about 1.00 USD, from the evaluation of 2026-11-20')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);
    }

    public function test_a_version_whose_host_component_changed_is_one_sentence_and_one()
    {
        $this->store($this->cases(['runs' => 1]));
        $fake = $this->fake(...$this->rightAnswers());
        $this->app->make(Registry::class)->version('node:agent', 'changed-for-this-test');

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->expectsOutputToContain('A component this version uses has changed since it was made')
            ->assertExitCode(1);

        $this->assertSame([], $fake->specs);
        $this->assertSame(0, Evaluation::count());
    }

    public function test_the_command_names_the_problems_of_a_version_whose_graph_no_longer_validates()
    {
        $this->store($this->cases(['runs' => 1]));
        $fake = $this->fake(...$this->rightAnswers());
        // As if the host had stopped registering what the stored graph names; a query, since a version is frozen.
        $graph = $this->version->graph;
        foreach ($graph['nodes'] as &$node) {
            if ($node['id'] === 'decide') {
                $node['config']['tools'] = ['gone'];
            }
            if ($node['id'] === 'route') {
                $node['type'] = 'vanished';
            }
        }
        unset($node);
        Version::query()->whereKey($this->version->getKey())->update(['graph' => json_encode($graph)]);

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->expectsOutput('decide: no tool is registered as "gone"')
            ->expectsOutput('route: unknown type "vanished"')
            ->assertExitCode(1);

        $this->assertSame([], $fake->specs);
        $this->assertSame(0, Evaluation::count());
    }

    private function wrongAnswers(): array
    {
        return [
            $this->decide('answer', 'It costs 500 euros.'),
            $this->decide('decline'),
            $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'),
            $this->decide('answer', 'A flow of 3 steps is quick.'),
        ];
    }

    public function test_a_failure_after_a_pass_says_the_version_is_a_draft_again()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(...$this->rightAnswers(), ...$this->wrongAnswers());
        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])->assertExitCode(0);

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->expectsOutputToContain('The version was passed and is a draft again: its latest evaluation failed.')
            ->assertExitCode(1);
        $this->assertSame('draft', $this->version->fresh()->state);
    }

    public function test_a_failure_of_the_active_version_says_its_latest_evaluation_failed()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(...$this->rightAnswers(), ...$this->wrongAnswers());
        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])->assertExitCode(0);
        $this->version->fresh()->activate();

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->expectsOutputToContain("The active version's latest evaluation failed; it stays active, and once retired it needs a new pass.")
            ->assertExitCode(1);
        $this->assertSame('active', $this->version->fresh()->state);
    }

    public function test_every_model_without_a_price_is_named_before_the_question()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->store($this->cases(['runs' => 1, 'judge' => ['model' => 'judge-1', 'instructions' => 'Flag.']]));
        $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'decide'])
            ->expectsOutputToContain('Not in the estimate: no price for node decide, which names no model.')
            ->expectsOutputToContain('Not in the estimate: no price for judge-1.')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);
    }

    public function test_a_named_model_without_a_price_is_named_once()
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config']['model'] = 'm2';
        $this->app->make(Plexus::class)->import($file);
        $this->store($this->cases(['runs' => 1]));
        $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'decide'])
            ->expectsOutputToContain('Not in the estimate: no price for m2.')
            ->doesntExpectOutputToContain('names no model')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);
    }

    public function test_the_cost_line_says_when_some_calls_had_no_price()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(...$this->rightAnswers());

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->expectsOutputToContain('cost: 0.0000 USD (partial: some calls have no price)')
            ->assertExitCode(0);
    }

    public function test_the_estimate_skips_an_evaluation_whose_cost_is_partial()
    {
        $this->earlier('1.000000', 4);
        $this->earlier('50.000000', 4, 'passed', '2026-11-26 10:00:00')->update(['cost_partial' => true]);
        $this->store($this->cases(['runs' => 1]));
        $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'decide'])
            ->expectsOutputToContain('about 1.00 USD, from the evaluation of 2026-11-20')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);
    }

    public function test_a_comparison_with_an_evaluation_of_another_case_set_says_so()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(...$this->rightAnswers());
        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])->assertExitCode(0);
        $this->version->fresh()->activate();

        $this->store($this->cases(['runs' => 1, 'cases' => [$this->cases()['cases'][2]]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'));
        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->expectsOutputToContain('The evaluation compared with played another case set.')
            ->assertExitCode(0);
    }

    public function test_a_comparison_with_the_same_case_set_says_nothing_of_it()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(...$this->rightAnswers(), ...$this->rightAnswers());
        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])->assertExitCode(0);
        $this->version->fresh()->activate();

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->doesntExpectOutputToContain('played another case set')
            ->assertExitCode(0);
    }

    /** An evaluation of one run whose first result errored: three results stand, one is to be played again. */
    private function errored(): Evaluation
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(new AgentResult('overloaded', null, [], 'error', new Usage('anthropic', 'm1', 3, 0)), ...array_slice($this->rightAnswers(), 1));
        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])->assertExitCode(1);

        $evaluation = Evaluation::sole();
        $this->assertSame('error', $evaluation->status);

        return $evaluation;
    }

    public function test_replay_asks_before_it_spends_and_says_how_many_results()
    {
        $evaluation = $this->errored();
        $this->earlier('1.000000', 4);
        $fake = $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $evaluation->id])
            ->expectsOutput('1 results to replay')
            ->expectsOutputToContain('about 0.25 USD, from the evaluation of 2026-11-20')
            ->expectsOutputToContain('Not in the estimate: no price for node decide, which names no model.')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);
        $this->assertSame([], $fake->specs);
        $this->assertSame('error', $evaluation->fresh()->status);
        $this->assertSame(1, $evaluation->results()->where('result', 'error')->count());

        $fake = $this->fake($this->decide('decline'));
        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $evaluation->id])
            ->expectsConfirmation('Play it?', 'yes')
            ->expectsOutput('declining-1 run 1: pass')
            ->expectsOutputToContain('The evaluation passed.')
            ->assertExitCode(0);
        $this->assertCount(1, $fake->specs);
        $this->assertSame('passed', $evaluation->fresh()->status);
        $this->assertSame('passed', $this->version->fresh()->state);

        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $evaluation->id, '--yes' => true])
            ->expectsOutput('Only an evaluation that ended in an error is replayed; this one is passed.')
            ->assertExitCode(1);
    }

    public function test_replay_refuses_another_flows_evaluation_a_version_and_runs()
    {
        $evaluation = $this->errored();
        Flow::create(['slug' => 'other', 'name' => 'Other']);
        $fake = $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'other', '--replay' => $evaluation->id, '--yes' => true])
            ->expectsOutput("Evaluation {$evaluation->id} is not of the flow other.")
            ->assertExitCode(1);
        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => 999, '--yes' => true])
            ->expectsOutput('Evaluation 999 is not of the flow decide.')
            ->assertExitCode(1);
        $this->artisan('plexus:eval', ['flow' => 'decide', 'version' => 1, '--replay' => $evaluation->id, '--yes' => true])
            ->expectsOutput('--replay takes no version and no --runs: it plays what the evaluation lacks.')
            ->assertExitCode(1);
        $this->artisan('plexus:eval', ['flow' => 'decide', '--runs' => 2, '--replay' => $evaluation->id, '--yes' => true])
            ->expectsOutput('--replay takes no version and no --runs: it plays what the evaluation lacks.')
            ->assertExitCode(1);

        $this->assertSame([], $fake->specs);
        $this->assertSame('error', $evaluation->fresh()->status);
        $this->assertSame(1, $evaluation->results()->where('result', 'error')->count());
    }

    /** A host check re-registered so that a stored good example fails: the flow's cases cannot be read here. */
    private function casesNoLongerValidate(): void
    {
        $this->app->make(Registry::class)->check('ends_at', fn () => 'never', ['node']);
    }

    public function test_the_command_names_the_problems_of_cases_that_no_longer_validate()
    {
        $evaluation = $this->errored();
        $this->casesNoLongerValidate();
        $fake = $this->fake();

        foreach ([['flow' => 'decide', '--yes' => true], ['flow' => 'decide', '--replay' => $evaluation->id, '--yes' => true]] as $arguments) {
            $this->artisan('plexus:eval', $arguments)
                ->expectsOutputToContain("The flow decide's stored cases no longer validate here:")
                ->expectsOutputToContain('good example 1 fails: ends_at: never')
                ->assertExitCode(1);
        }

        $this->assertSame([], $fake->specs, 'Nothing was called.');
        $this->assertSame('error', $evaluation->fresh()->status);
        $this->assertSame(1, Evaluation::count());
    }

    // Fails without: plexus:eval asking InputFields::turnsMisfit() before its estimate
    public function test_the_command_names_the_turns_that_do_not_fit_the_versions_input_and_plays_nothing()
    {
        $set = $this->cases(['runs' => 1]);
        $set['cases'][2]['turns'] = [['text' => 'What do you build?', 'order' => 5]];
        $this->store($set);
        $this->version->flow->update(['active_version_id' => $this->version->getKey()]);
        $this->withInput($this->version->flow, [['name' => 'order', 'type' => 'string']]);
        $fake = $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])
            ->expectsOutputToContain('1 turn does not fit the input version 2 names, so nothing is played:')
            ->expectsOutputToContain('answering-1, turn 1: order must be a text')
            ->doesntExpectOutputToContain('Estimated cost')
            ->assertExitCode(1);

        $this->assertSame([], $fake->specs, 'Nothing was called.');
        $this->assertSame(0, Evaluation::count());
    }

    // A guard, passing at once: plexus:eval reads the stored set at its start, before the question and any play, and
    // lets a check's exception out as it is, as the play does. It breaks
    // if that read is made to tell the throw as cases that do not read, or if anything is played or stored first.
    public function test_a_check_that_throws_as_the_command_reads_the_stored_set_at_its_start_is_let_out_before_anything_is_played()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->app->make(Plexus::class)->check('ends_at', fn () => throw new \RuntimeException('The host broke.'));
        $fake = $this->fake();

        try {
            $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true])->run();
            $this->fail('The exception should have escaped.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The host broke.', $error->getMessage());
        }

        $this->assertSame([], $fake->specs, 'Nothing was called.');
        $this->assertSame(0, Evaluation::count());
    }

    public function test_a_limit_is_refused_unless_it_is_a_number_with_a_point_more_than_nothing()
    {
        $this->store($this->cases(['runs' => 1]));
        $evaluation = $this->errored();
        $fake = $this->fake();

        foreach (['1,5', '0', '0.00', '-1', '2.999', '1e3', '3.', ' 3', ''] as $given) {
            $this->artisan('plexus:eval', ['flow' => 'decide', '--limit' => $given])
                ->expectsOutput('--limit must be a number of USD with a point, more than 0, such as 2.50.')
                ->assertExitCode(1);
            $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $evaluation->id, '--limit' => $given])
                ->expectsOutput('--limit must be a number of USD with a point, more than 0, such as 2.50.')
                ->assertExitCode(1);
        }

        $this->assertSame([], $fake->specs);
        $this->assertSame(1, Evaluation::count());
        $this->assertSame('error', $evaluation->fresh()->status);
    }

    public function test_the_limit_is_said_after_the_estimate_and_only_with_the_option()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->earlier('1.000000', 4);
        $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'decide', '--limit' => '2.50'])
            ->expectsOutputToContain('about 1.00 USD')
            ->expectsOutput('Spending limit: 2.50 USD')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);

        $this->artisan('plexus:eval', ['flow' => 'decide'])
            ->doesntExpectOutputToContain('Spending limit')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);
    }

    public function test_a_whole_number_is_a_limit()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake();

        $this->artisan('plexus:eval', ['flow' => 'decide', '--limit' => '3'])
            ->expectsOutput('Spending limit: 3.00 USD')
            ->expectsConfirmation('Play it?', 'no')
            ->assertExitCode(0);
    }

    public function test_an_evaluation_that_reaches_its_limit_ends_as_an_error_and_says_so_last()
    {
        // Two cents a play.
        config(['plexus.prices' => ['m1' => ['input' => 1000, 'output' => 2000]]]);
        $this->store($this->cases(['runs' => 1]));
        $fake = $this->fake(...$this->rightAnswers());

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true, '--limit' => '0.01'])
            ->expectsOutput('Spending limit: 0.01 USD')
            ->expectsOutput('declining-1 run 1: pass')
            ->expectsOutputToContain('The evaluation error.')
            ->expectsOutput('It reached its spending limit of 0.01 USD after 1 of 4 plays.')
            ->doesntExpectOutputToContain('Nothing to compare')
            ->assertExitCode(1);

        $this->assertCount(1, $fake->specs);
        $evaluation = Evaluation::sole();
        $this->assertSame('error', $evaluation->status);
        $this->assertSame('0.010000', $evaluation->limit_usd);
        $this->assertSame('It reached its spending limit of 0.01 USD after 1 of 4 plays.', $evaluation->ended_because);
        $this->assertNull($evaluation->gate);
    }

    public function test_an_evaluation_within_its_limit_is_reported_as_one_without()
    {
        $this->store($this->cases(['runs' => 1]));
        $this->fake(...$this->rightAnswers());

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true, '--limit' => '2.50'])
            ->expectsOutput('answering-2 run 1: pass')
            ->expectsOutputToContain('The evaluation passed.')
            ->assertExitCode(0);

        $evaluation = Evaluation::sole();
        $this->assertSame('passed', $evaluation->status);
        $this->assertSame('2.500000', $evaluation->limit_usd);
        $this->assertNotNull($evaluation->gate);
    }

    public function test_a_limited_play_ends_without_playing_on_when_the_evaluation_is_stopped_and_reopened_meanwhile()
    {
        $this->store($this->cases(['runs' => 1]));
        // The first play is in flight when someone stops the evaluation and replays it from the browser: the new
        // turn has a player of its own, and this command must not play beside it.
        $fake = new FakeCaller(function () {
            $evaluator = $this->app->make(Evaluator::class);
            $evaluation = Evaluation::sole();
            $this->assertTrue($evaluator->stop($evaluation, 'ada@example.com'));
            $evaluator->reopen($evaluation, '2.50');

            return $this->decide('decline');
        }, ...array_slice($this->rightAnswers(), 1));
        $this->app->instance(Caller::class, $fake);

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true, '--limit' => '2.50'])
            ->expectsOutput('declining-1 run 1: pass')
            ->doesntExpectOutputToContain('declining-2')
            ->expectsOutputToContain('The evaluation running.')
            ->assertExitCode(1);

        $this->assertCount(1, $fake->specs, 'Nothing is asked after the play in flight.');
        $evaluation = Evaluation::sole();
        $this->assertSame(['running', 2], [$evaluation->status, $evaluation->turn]);
        $this->assertNull($evaluation->ended_because);
        $this->assertSame(1, $evaluation->results()->count());
    }

    public function test_a_limited_play_taken_over_elsewhere_says_it_was_reopened_there()
    {
        // Fails without: the report ends at "The evaluation running." and says nothing of why the evaluation is still running.
        $this->store($this->cases(['runs' => 1]));
        $fake = new FakeCaller(function () {
            $evaluator = $this->app->make(Evaluator::class);
            $evaluation = Evaluation::sole();
            $this->assertTrue($evaluator->stop($evaluation, 'ada@example.com'));
            $evaluator->reopen($evaluation, '2.50');

            return $this->decide('decline');
        }, ...array_slice($this->rightAnswers(), 1));
        $this->app->instance(Caller::class, $fake);

        $this->artisan('plexus:eval', ['flow' => 'decide', '--yes' => true, '--limit' => '2.50'])
            ->expectsOutputToContain('The evaluation running.')
            ->expectsOutput('It was reopened elsewhere while this command played: this command played no more of it.')
            ->assertExitCode(1);
    }

    public function test_a_replay_sets_the_limit_it_is_given_and_clears_a_stored_one_otherwise()
    {
        $evaluation = $this->errored();
        $evaluation->update(['limit_usd' => '1.00', 'ended_because' => 'It stopped on an error: x']);

        $this->fake($this->decide('decline'));
        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $evaluation->id, '--yes' => true, '--limit' => '2.50'])
            ->expectsOutput('Spending limit: 2.50 USD')
            ->expectsOutput('declining-1 run 1: pass')
            ->assertExitCode(0);
        $this->assertSame('2.500000', $evaluation->fresh()->limit_usd);
        $this->assertSame('passed', $evaluation->fresh()->status);
    }

    public function test_a_limited_replay_of_a_judged_error_that_reaches_its_limit_prints_no_gate_and_ends_with_the_limit()
    {
        // Two cents a call: the errored evaluation has spent more than a cent already, and was judged to its end.
        config(['plexus.prices' => ['m1' => ['input' => 1000, 'output' => 2000]]]);
        $evaluation = $this->errored();
        $this->assertNotNull($evaluation->gate);
        $fake = $this->fake($this->decide('decline'));

        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $evaluation->id, '--yes' => true, '--limit' => '0.01'])
            ->doesntExpectOutputToContain('The gate')
            ->doesntExpectOutputToContain('group')
            ->expectsOutputToContain('The evaluation error.')
            ->expectsOutput('It reached its spending limit of 0.01 USD after 3 of 4 plays.')
            ->assertExitCode(1);

        $this->assertSame([], $fake->specs);
        $this->assertNull($evaluation->fresh()->gate);
    }

    public function test_a_replay_without_a_limit_clears_a_stored_one()
    {
        $stored = $this->errored();
        $stored->update(['limit_usd' => '1.00']);
        $this->fake($this->decide('decline'));

        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $stored->id, '--yes' => true])
            ->doesntExpectOutputToContain('Spending limit')
            ->assertExitCode(0);
        $this->assertNull($stored->fresh()->limit_usd);
    }

    // Fails without: `replayable($evaluation, true)` and `throw $threw->getPrevious()` in Console\Evaluate::replay: the command prints the host's message and exits 1
    public function test_a_replay_lets_a_checks_exception_out_as_a_new_evaluations_start_does()
    {
        $evaluation = $this->errored();
        $this->app->make(Registry::class)->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The host broke.');

        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $evaluation->id, '--yes' => true]);
    }

    // Guard, passes at once: a replay the evaluator refuses in its own words is still printed, with exit 1
    public function test_a_replay_the_evaluator_refuses_in_its_own_words_still_prints_that_line()
    {
        $evaluation = $this->errored();
        $evaluation->update(['cases_hash' => str_repeat('0', 64)]);

        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $evaluation->id, '--yes' => true])
            ->expectsOutput("The flow's cases have changed since this evaluation: play a new one.")
            ->assertExitCode(1);
    }

    // Fails without: `NotReplayable|ComponentsChanged` as the only exceptions Console\Evaluate::replay() prints: the node type throws when the version's graph is read for the replay, and the command prints the host's message and exits 1
    public function test_a_replay_lets_a_host_node_types_exception_out()
    {
        $evaluation = $this->errored();
        $registry = $this->app->make(Registry::class);
        $registry->node(new ThrowsOnALaterRead($registry->nodeType('condition'), 0));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The host broke.');

        $this->artisan('plexus:eval', ['flow' => 'decide', '--replay' => $evaluation->id, '--yes' => true]);
    }
}
