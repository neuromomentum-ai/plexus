<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\LoopingFlow;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\Support\WithoutHaltsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** What a case takes from a run, as the dashboard reads it. */
class RunCaseEndpointTest extends TestCase
{
    use CallingFlow;
    use LoopingFlow;
    use ReadsStoredJson;
    use RefreshDatabase;
    use WithoutHaltsMigration;

    private Version $version;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('casePlexus', fn (?Authenticatable $user) => true);
        $this->travelTo('2026-12-17 08:00:00');
        $this->version = $this->customerNote();
    }

    /** A run of `customer-note`, stored at this moment: done, asked `Hi.` and answered `Dear Ann.` */
    private function ran(array $columns = []): Run
    {
        return Run::create($columns + [
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->getKey(), 'triggered_by' => 'manual',
            'status' => 'done', 'input' => ['text' => 'Hi.'], 'output' => ['text' => 'Dear Ann.'],
            'started_at' => now(),
        ]);
    }

    private function url(int|string $id, string $slug = 'customer-note'): string
    {
        return "/plexus/api/flows/{$slug}/runs/{$id}/case";
    }

    /** The answer with its objects kept as objects. */
    private function taken(Run $run, string $slug = 'customer-note'): object
    {
        return json_decode($this->getJson($this->url($run->getKey(), $slug))->assertOk()->getContent(), false);
    }

    /** A step of the run, ended as said. */
    private function stepped(Run $run, int $sequence, string $node, ?string $port, ?string $failure = null): void
    {
        $step = $run->openStep($sequence, $node, 'writes');
        $step->update(['port' => $port, 'failure' => $failure, 'finished_at' => now()]);
    }

    /** An approval step of the run, answered so. */
    private function approved(Run $run, int $sequence, string $node, string $answer, ?string $note = null): void
    {
        $step = $run->openStep($sequence, $node, 'approval');
        $step->update(['port' => $answer, 'output' => ['answer' => $answer, 'note' => $note], 'finished_at' => now()]);
    }

    /** A going on of the run from its step $from, the last step then $after. */
    private function wentOn(Run $run, int $from, int $after): void
    {
        Halt::create([
            'run_id' => $run->getKey(), 'flow_id' => $run->flow_id, 'failure' => 'node', 'place' => 'step',
            'from_step' => $from, 'after_step' => $after,
            'halted_at' => now(), 'went_on_at' => now(), 'taken_at' => now(),
        ]);
    }

    // Fails without: the route and RunCaseResource::of(), with the input as the turn and the output without its route.
    public function test_a_done_run_answers_its_input_its_answer_and_which_run_it_is(): void
    {
        $run = $this->ran(['output' => ['text' => 'Dear Ann.', 'route' => ['start'], 'mood' => 'kind']]);

        $taken = $this->taken($run);

        $this->assertEquals(
            (object) [
                'id' => $run->getKey(), 'started_at' => '2026-12-17T08:00:00+00:00', 'version' => 1, 'status' => 'done',
            ],
            $taken->run,
        );
        $this->assertEquals([(object) ['text' => 'Hi.']], $taken->turns);
        $this->assertSame([], $taken->earlier);
        $this->assertEquals((object) ['text' => 'Dear Ann.', 'mood' => 'kind'], $taken->answer);
        $this->assertSame([], $taken->steps);
    }

    // Fails without: Json::stored() reading the input and the output, and Json::objectsAt() for the two empty maps.
    public function test_an_empty_object_stays_an_object(): void
    {
        $taken = $this->taken($this->ran([
            'input' => ['meta' => new \stdClass],
            'output' => ['text' => 'Dear Ann.', 'data' => new \stdClass],
        ]));

        $this->assertEquals(new \stdClass, $taken->turns[0]->meta);
        $this->assertEquals(new \stdClass, $taken->answer->data);
        $this->assertEquals(new \stdClass, $taken->approvals);
        $this->assertEquals(new \stdClass, $taken->subflows);
    }

    // Fails without: `earlier` among the keys an answer is read without.
    public function test_an_output_that_names_a_value_earlier_is_answered_without_it(): void
    {
        $taken = $this->taken($this->ran(['output' => ['text' => 'Dear Ann.', 'earlier' => ['Once.']]]));

        $this->assertEquals((object) ['text' => 'Dear Ann.'], $taken->answer);
    }

    // Fails without: RunCaseResource reading the done runs of the thread before this one, oldest first.
    public function test_a_run_of_a_conversation_answers_the_turns_before_it(): void
    {
        $thread = Thread::create(['flow_id' => $this->version->flow_id, 'thread_key' => 'ann'])->getKey();
        $said = fn (string $word, string $status = 'done') => $this->ran([
            'thread_id' => $thread, 'status' => $status,
            'input' => ['text' => $word], 'output' => ['text' => "{$word}!", 'route' => []],
        ]);
        $said('one');
        $said('no', 'refused');
        $said('broken', 'failed');
        $said('two');
        $third = $said('three');
        $said('four');

        $taken = $this->taken($third);

        $turn = fn (string $word) => (object) ['text' => $word];
        $this->assertEquals([$turn('one'), $turn('two'), $turn('three')], $taken->turns);
        $this->assertEquals([(object) ['text' => 'one!'], (object) ['text' => 'two!']], $taken->earlier);
    }

    // Fails without: an earlier run's id, status, input and output among the columns read of it.
    public function test_an_earlier_turn_that_waited_went_on_and_called_a_flow_gives_all_of_it(): void
    {
        $thread = Thread::create(['flow_id' => $this->version->flow_id, 'thread_key' => 'ann'])->getKey();
        $called = $this->ran();
        $this->approved($called, 1, 'ask', 'no', 'Inside.');
        $earlier = $this->ran(['thread_id' => $thread, 'resumed_at' => now()]);
        $this->approved($earlier, 1, 'ask', 'no');
        $this->approved($earlier, 2, 'ask', 'yes');
        $step = $earlier->openStep(3, 'note', 'subflow');
        $step->update(['port' => 'out', 'output' => ['run' => $called->getKey()], 'finished_at' => now()]);
        $this->wentOn($earlier, 1, 1);
        $run = $this->ran(['thread_id' => $thread]);

        Model::preventAccessingMissingAttributes();
        try {
            $taken = $this->taken($run);
        } finally {
            Model::preventAccessingMissingAttributes(false);
        }

        $this->assertEquals([(object) ['text' => 'Hi.'], (object) ['text' => 'Hi.']], $taken->turns);
        $this->assertEquals([(object) ['text' => 'Dear Ann.']], $taken->earlier);
        $this->assertEquals(
            (object) ['ask' => [(object) ['answer' => 'yes'], (object) ['answer' => 'no', 'note' => 'Inside.']]],
            $taken->approvals,
        );
    }

    // Fails without: the answer given only for a done run, and a turn for a run with no step and no input.
    public function test_a_run_that_is_not_done_answers_no_answer_and_still_its_turn(): void
    {
        foreach (['failed', 'refused', 'queued'] as $status) {
            $taken = $this->taken($this->ran(['status' => $status]));

            $this->assertNull($taken->answer, $status);
            $this->assertEquals([(object) ['text' => 'Hi.']], $taken->turns, $status);
        }
        $this->assertSame([], $taken->steps);

        $bare = $this->ran(['status' => 'queued', 'output' => null]);
        DB::table('plexus_runs')->where('id', $bare->getKey())->update(['input' => 'null']);

        $this->assertEquals([new \stdClass], $this->taken($bare)->turns);
    }

    // Fails without: the empty object in place of a done run's output that is null or no object.
    public function test_a_done_run_with_no_input_or_output_answers_empty_objects(): void
    {
        $thread = Thread::create(['flow_id' => $this->version->flow_id, 'thread_key' => 'erased'])->getKey();
        $erased = $this->ran(['thread_id' => $thread, 'output' => null]);
        $odd = $this->ran(['thread_id' => $thread]);
        DB::table('plexus_runs')->where('id', $odd->getKey())->update(['output' => '"Dear Ann."']);
        $last = $this->ran(['thread_id' => $thread, 'output' => null]);
        DB::table('plexus_runs')->whereIn('id', [$erased->getKey(), $last->getKey()])->update(['input' => 'null']);

        $taken = $this->taken($last);

        $this->assertEquals(new \stdClass, $taken->answer);
        $this->assertEquals([new \stdClass, new \stdClass], $taken->earlier);
        $this->assertEquals(new \stdClass, $taken->turns[2]);
    }

    // Fails without: Halt::standing(), which leaves out the step gone on from and those after it up to that ending.
    public function test_the_steps_are_those_whose_doing_stands(): void
    {
        $run = $this->ran();
        $this->stepped($run, 1, 'summarize', 'error', 'provider');
        $this->stepped($run, 2, 'send', null, 'node');
        $this->stepped($run, 3, 'send', 'out');
        $this->wentOn($run, 2, 2);

        $this->assertEquals([
            (object) ['node_id' => 'summarize', 'port' => 'error', 'failure' => 'provider'],
            (object) ['node_id' => 'send', 'port' => 'out', 'failure' => null],
        ], $this->taken($run)->steps);
    }

    // Fails without: the item and `skipped` of a step, as the run's page says them.
    public function test_a_step_says_its_item_and_that_its_loop_skipped_it(): void
    {
        $run = $this->over(2, $this->looping(['summarize' => self::failsAt(1)], ['item_fails' => 'skip']));

        $item = fn (int $number) => (object) ['loop' => 'each_item', 'number' => $number, 'of' => 2];
        $step = fn (string $node, string $port, array $more = []) => (object) (['node_id' => $node, 'port' => $port, 'failure' => null] + $more);
        $this->assertEquals([
            $step('start', 'out'),
            $step('each_item', 'each', ['item' => $item(1)]),
            (object) ['node_id' => 'summarize', 'port' => 'error', 'failure' => 'node', 'item' => $item(1), 'skipped' => true],
            $step('each_item', 'each', ['item' => $item(2)]),
            $step('summarize', 'out', ['item' => $item(2)]),
            $step('each_item', 'done'),
        ], $this->taken($run, 'looping')->steps);
    }

    // Fails without: the goings on that the items are told from: the step played anew would not say its item.
    public function test_a_step_played_anew_says_the_item_the_run_went_back_to(): void
    {
        $run = $this->over(2, $this->looping(['summarize' => self::failsAt(1)], ['item_fails' => 'skip']));
        $this->wentOn($run, 3, 6);
        $this->stepped($run, 7, 'summarize', 'out');

        $steps = $this->taken($run, 'looping')->steps;

        $this->assertCount(3, $steps);
        $this->assertEquals((object) [
            'node_id' => 'summarize', 'port' => 'out', 'failure' => null,
            'item' => (object) ['loop' => 'each_item', 'number' => 1, 'of' => 2],
        ], $steps[2]);
    }

    // Fails without: RunCaseResource giving RunAnswers::of() the runs it reads the turns from.
    public function test_it_answers_what_was_answered_and_called_in_the_run(): void
    {
        $this->customerNote(does: fn () => throw new \RuntimeException('No pen.'));
        $version = $this->activated('paid-order-thanks', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'ask', 'type' => 'approval', 'config' => ['question' => 'Thank them?', 'show' => 'Thanks.']],
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
            ['id' => 'broke', 'type' => 'output', 'config' => ['text' => 'It failed.']],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'ask'],
            ['from' => 'ask', 'port' => 'yes', 'to' => 'note'],
            ['from' => 'note', 'port' => 'failed', 'to' => 'broke'],
        ]);
        $meta = ['evaluation' => 1];
        $thread = Thread::create(['flow_id' => $version->flow_id, 'thread_key' => 'ann', 'meta' => $meta]);
        $play = fn (string $note) => $this->app->make(Interpreter::class)->run(
            $version, [], $thread, StartedBy::EVALUATION, null,
            answers: new CaseAnswers(['ask' => [['answer' => 'yes', 'note' => $note]]]),
        );
        $play('First.');
        $run = $play('Then.');

        $taken = $this->taken($run, 'paid-order-thanks');

        $yes = fn (string $note) => (object) ['answer' => 'yes', 'note' => $note];
        $this->assertEquals((object) ['ask' => [$yes('First.'), $yes('Then.')]], $taken->approvals);
        $this->assertEquals((object) ['note' => ['failed', 'failed']], $taken->subflows);
    }

    // Fails without: Halt::migrated() asked before the kept states are read or eager loaded.
    public function test_every_step_stands_where_the_kept_states_have_no_table(): void
    {
        $this->withoutHaltsMigration(function () {
            $this->version = $this->customerNote();
            $run = $this->ran();
            $this->stepped($run, 1, 'write', 'out');

            $this->assertCount(1, $this->taken($run)->steps);
        });
    }

    // Fails without: earlier runs, steps and kept states loaded together, by the columns read alone.
    public function test_a_longer_conversation_costs_no_statement_per_turn(): void
    {
        $threads = 0;
        $count = function (int $turns) use (&$threads): int {
            $key = "of-{$turns}-".++$threads;
            $thread = Thread::create(['flow_id' => $this->version->flow_id, 'thread_key' => $key])->getKey();
            for ($turn = 1; $turn <= $turns; $turn++) {
                $run = $this->ran(['thread_id' => $thread]);
                $this->stepped($run, 1, 'write', 'out');
            }

            $statements = $this->statementsOf(fn () => $this->taken($run));
            foreach ($statements as $sql) {
                if (str_contains($sql, 'plexus_runs') && str_contains($sql, 'thread_id')) {
                    $this->assertStringNotContainsString('select *', $sql);
                }
                if (str_contains($sql, 'plexus_halts')) {
                    $this->assertDoesNotMatchRegularExpression('/select \*|context|shown/', $sql);
                }
                if (str_contains($sql, 'plexus_steps')) {
                    $this->assertDoesNotMatchRegularExpression('/select \*|\binput\b/', $sql);
                }
            }

            return count($statements);
        };

        // The first read of a process also asks which tables are there.
        $count(2);

        $this->assertSame($count(2), $count(5));
    }

    // Fails without: NotFound::answer() for a run of another flow, an unknown id and an address that is no id.
    public function test_a_run_that_is_not_there_is_not_found(): void
    {
        $run = $this->ran();
        Flow::create(['slug' => 'other', 'name' => 'Other']);

        $id = $run->getKey();
        foreach ([$this->url($id, 'other'), $this->url($id, 'none'), $this->url(999), $this->url('abc')] as $url) {
            $this->getJson($url)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    // Fails without: plexus.can:casePlexus on the route.
    public function test_reading_it_needs_the_ability_to_change_cases(): void
    {
        $run = $this->ran();
        Gate::define('casePlexus', fn (?Authenticatable $user) => false);

        $this->getJson($this->url($run->getKey()))->assertForbidden();
    }

    // Fails without: `case` in RunResource::can().
    public function test_a_runs_page_says_whether_the_reader_may_save_it_as_a_case(): void
    {
        $url = '/plexus/api/runs/'.$this->ran()->getKey();

        $this->assertTrue($this->getJson($url)->assertOk()->json('can.case'));
        Gate::define('casePlexus', fn (?Authenticatable $user) => false);
        $this->assertFalse($this->getJson($url)->assertOk()->json('can.case'));
    }
}
