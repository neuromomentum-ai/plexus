<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\AgentCall;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Offers\Answer;
use NeuroMomentum\Plexus\Offers\FlowTool;
use NeuroMomentum\Plexus\Offers\Offer;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\OfferedFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\TestCase;

/** What an outside agent's call of a flow does and is told, and what run_result gives. */
class OffersCallTest extends TestCase
{
    use OfferedFlow;
    use RefreshDatabase;

    /** What an agent is told of a run that is under way. */
    private static function underWay(Run $run, string $status = 'queued'): array
    {
        $id = $run->getKey();

        return [
            "Run {$id} is {$status}. Ask run_result with the number {$id} for what it gave.",
            false, ['run' => $id, 'status' => $status],
        ];
    }

    /** The answer of run_result for a run a call of `news` started and its job has played. */
    private function gave(Closure $does): array
    {
        $this->offered('news', does: $does);
        [, $token] = $this->agentToken();
        $this->callTool('news', ['text' => 'Hi'], $token);
        $this->play($run = Run::sole());

        return $this->callTool('run_result', ['run' => $run->getKey()], $token);
    }

    /** Throws on the first statement $matches holds for, as a database that went away does. */
    private function breaksOn(Closure $matches): void
    {
        Exceptions::fake();
        config(['app.debug' => true]);
        DB::listen(function (QueryExecuted $query) use ($matches) {
            if ($matches(strtolower($query->sql))) {
                throw new \RuntimeException('The host db.internal is down.');
            }
        });
    }

    private function assertTheCauseIsReportedAlone(string $told): void
    {
        $this->assertStringNotContainsString('db.internal', $told);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host db.internal is down.');
    }

    // Fails without: the asking for a run as an outside agent's, the token's name on it and the note of whose it is.
    public function test_a_call_starts_a_queued_run_and_says_its_number_where_it_does_not_wait(): void
    {
        $flow = $this->offered();
        [$row, $token] = $this->agentToken();

        $told = $this->callTool('news', ['text' => 'Hi'], $token);

        $run = Run::sole();
        $this->assertSame(self::underWay($run), $told);
        $this->assertSame(
            [$flow->getKey(), 'mcp', 'agent:desk-agent', ['text' => 'Hi']],
            [(int) $run->flow_id, $run->triggered_by, $run->caller, $run->input],
        );
        $call = AgentCall::query()->sole();
        $this->assertSame([$row->getKey(), $run->getKey()], [(int) $call->token_id, (int) $call->run_id]);
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: the text a done run returned as the answer, with nothing structured where it holds no more.
    public function test_run_result_gives_the_text_of_a_done_run(): void
    {
        $said = $this->gave(fn () => new Outcome('out', ['text' => 'Three stories.', 'fixed' => true]));

        $this->assertSame(['Three stories.', false, null], $said);
    }

    // Fails without: an output that holds more given as structured content, less the keys the run writes itself.
    public function test_run_result_gives_an_output_that_holds_more_as_structured_content(): void
    {
        $output = ['text' => 'Three stories.', 'count' => 3, 'by' => ['feed' => ['hn', 'lwn']]];

        [$text, $error, $structured] = $this->gave(fn () => new Outcome('out', $output));

        $this->assertSame(['Three stories.', false], [$text, $error]);
        $this->assertSameStored($output, $structured);
    }

    // Fails without: an output that is a list given as its text alone, where MCP lets structured content be an object.
    public function test_run_result_gives_an_output_that_is_a_list_as_its_text_alone(): void
    {
        [$text, $error, $structured] = $this->gave(fn () => new Outcome('out', ['hn', 'lwn']));

        $this->assertStringContainsString('"lwn"', $text);
        $this->assertSame([false, null], [$error, $structured]);
    }

    // Fails without: an ending in the flow's own words given to the agent as an error.
    public function test_a_run_a_step_of_the_flow_ended_answers_with_its_words(): void
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow'] = ['slug' => 'refusing', 'name' => 'Refusing'];
        $file['version']['graph'] = ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'ends', 'type' => 'fail', 'config' => ['message' => 'No news on a Sunday.']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ends']]];
        $this->offered();
        $version = $this->app->make(Plexus::class)->import($file);
        $settings = ['tool' => $this->offer('refusing')];
        $version->flow->update(['settings' => $settings, 'active_version_id' => $version->getKey()]);
        [, $token] = $this->agentToken();
        $this->callTool('refusing', ['text' => 'Hi'], $token);
        $this->play($run = Run::sole());

        $this->assertSame(
            ['No news on a Sunday.', true, null],
            $this->callTool('run_result', ['run' => $run->getKey()], $token),
        );
    }

    // Fails without: the failure said in Plexus's words where the run's error holds an exception's own message.
    public function test_a_run_an_exception_ended_answers_with_no_word_of_the_exception(): void
    {
        $said = $this->gave(fn () => throw new \RuntimeException('The host db.internal is down.'));

        $this->assertSame(['The run failed: an error in a node.', true, null], $said);
        $this->assertStringContainsString('db.internal', Run::sole()->error);
    }

    // Fails without: what the run wrote into its output left out of the text too, not of the structured content alone.
    public function test_an_output_with_no_text_is_told_without_what_the_run_wrote_into_it(): void
    {
        [$text, $error, $structured] = $this->gave(fn () => new Outcome('out', ['count' => 3, 'by' => []]));

        $this->assertFalse($error);
        $this->assertSameStored(['count' => 3, 'by' => []], json_decode($text, true));
        $this->assertSameStored(['count' => 3, 'by' => []], $structured);
    }

    // Fails without: a called run's error in the output told as the run's own would be, at any depth of it.
    public function test_the_error_of_a_called_run_in_the_output_is_told_as_a_runs_own(): void
    {
        $this->offered();
        [, $token] = $this->agentToken();
        $this->callTool('news', ['text' => 'Hi'], $token);
        $run = Run::sole();
        $told = [
            ['node', 'RuntimeException: The host db.internal is down.', 'The run failed: an error in a node.'],
            ['odd', 'The host db.internal is down.', 'The run failed.'],
            [null, 'The host db.internal is down.', 'The run failed.'],
            ['stopped', 'The run was stopped by ona@example.com.', 'The run was stopped.'],
            ['ended', 'No news on a Sunday.', 'No news on a Sunday.'],
            ['budget', 'Come back tomorrow.', 'Come back tomorrow.'],
        ];
        $own = ['ended_at' => 'call', 'route' => [['node' => 'call', 'port' => 'failed']]];

        foreach ($told as [$failure, $error, $said]) {
            $ended = fn (string $error) => ['run' => 7, 'failure' => $failure, 'error' => $error];
            foreach ([
                [$ended($error), $ended($said)],
                [['run' => 6, 'output' => $ended($error) + $own], ['run' => 6, 'output' => $ended($said)]],
            ] as [$output, $expected]) {
                $run->update(['status' => 'done', 'output' => $output + $own]);

                [$text, $isError, $structured] = $this->callTool('run_result', ['run' => $run->getKey()], $token);

                $this->assertFalse($isError);
                $this->assertSameStored($expected, json_decode($text, true));
                $this->assertSameStored($expected, $structured);
            }
        }
    }

    // Fails without: a real sub-flow whose `failed` leads nowhere ending the caller done, with the cause kept back.
    public function test_a_called_run_an_exception_ended_is_told_with_no_word_of_the_exception(): void
    {
        $this->offered('inner', does: fn () => throw new \RuntimeException('The host db.internal is down.'));
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'call', 'type' => 'subflow', 'config' => ['flow' => 'inner']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'call']]], $this->app->make(Registry::class));
        $outer = Flow::create(['slug' => 'outer', 'name' => 'Outer', 'settings' => ['tool' => $this->offer('outer')]]);
        Version::draft($outer, $graph)->activate();
        [, $token] = $this->agentToken();
        $this->callTool('outer', ['text' => 'Hi'], $token);
        $this->play($run = Run::sole());

        [$text, $error, $structured] = $this->callTool('run_result', ['run' => $run->getKey()], $token);

        $this->assertSame(['done', false], [$run->fresh()->status, $error]);
        $this->assertStringContainsString('db.internal', $run->fresh()->output['error']);
        $this->assertStringNotContainsString('db.internal', $text);
        $this->assertSame('The run failed: an error in a node.', $structured['error']);
    }

    // Fails without: each kind of a failure told in its words, and no person named to an agent.
    public function test_a_failed_run_is_told_by_its_kind(): void
    {
        $this->offered();
        [, $token] = $this->agentToken();
        $this->callTool('news', ['text' => 'Hi'], $token);
        $run = Run::sole();
        $told = [
            ['limit', 'The run took more than 9 steps.', 'The run took more than 9 steps.'],
            ['limit', null, 'The run failed: a limit of steps or time.'],
            ['stopped', 'The run was stopped by ona@example.com.', 'The run was stopped.'],
            ['odd', 'The host db.internal is down.', 'The run failed.'],
            [null, 'The host db.internal is down.', 'The run failed.'],
        ];

        foreach ($told as [$failure, $error, $said]) {
            $run->update(['status' => 'failed', 'failure' => $failure, 'error' => $error]);

            $this->assertSame([$said, true, null], $this->callTool('run_result', ['run' => $run->getKey()], $token));
        }
    }

    // Fails without: a run refused as its job was taken answered with the words of the refusal.
    public function test_a_stored_run_the_fences_refused_answers_with_the_refusals_sentence(): void
    {
        $this->offered();
        [, $token] = $this->agentToken();
        $this->callTool('news', ['text' => 'Hi'], $token);
        $run = Run::sole();
        $run->update(['status' => 'refused', 'failure' => 'rate', 'output' => ['text' => 'Come back tomorrow.']]);

        $this->assertSame(
            ['Come back tomorrow.', true, null],
            $this->callTool('run_result', ['run' => $run->getKey()], $token),
        );
    }

    // Fails without: the wait for the run, its row read afresh after each pause, with no transaction held meanwhile.
    public function test_a_call_waits_for_its_run_and_answers_as_soon_as_it_ends(): void
    {
        config(['plexus.mcp.wait' => 50]);
        Sleep::fake();
        $this->offered();
        [, $token] = $this->agentToken();
        $before = DB::transactionLevel();
        $levels = [];
        Sleep::whenFakingSleep(function () use (&$levels) {
            $levels[] = DB::transactionLevel();
            if (count($levels) === 3) {
                $this->play(Run::sole());
            }
        });

        $this->assertSame(['Three stories.', false, null], $this->callTool('news', ['text' => 'Hi'], $token));
        $this->assertSame([$before, $before, $before], $levels);
        Sleep::assertSlept(fn ($pause) => (int) $pause->totalMilliseconds === 250, 3);
    }

    // Fails without: an end of the wait, for a call and for run_result alike.
    public function test_a_wait_ends_after_the_configured_seconds(): void
    {
        config(['plexus.mcp.wait' => 2]);
        Sleep::fake();
        $this->offered();
        [, $token] = $this->agentToken();

        $told = $this->callTool('news', ['text' => 'Hi'], $token);
        $run = Run::sole();

        $this->assertSame(self::underWay($run), $told);
        Sleep::assertSleptTimes(8);
        $run->update(['status' => 'waiting']);
        $again = $this->callTool('run_result', ['run' => $run->getKey()], $token);
        $this->assertSame(self::underWay($run, 'waiting'), $again);
        Sleep::assertSleptTimes(16);
    }

    // Fails without: the token looked for once more after the wait, for a call and for run_result alike.
    public function test_a_token_deleted_during_the_wait_is_told_nothing_of_the_run(): void
    {
        config(['plexus.mcp.wait' => 50]);
        Sleep::fake();
        $this->offered();
        [$row, $token] = $this->agentToken();
        Sleep::whenFakingSleep(function () use (&$row) {
            $this->app->make(Tokens::class)->delete($row->getKey());
            $this->play(Run::query()->latest('id')->first());
        });

        $this->assertSame(['Unauthenticated.', true, null], $this->callTool('news', ['text' => 'Hi'], $token));

        config(['plexus.mcp.wait' => 0]);
        [$row, $token] = $this->agentToken();
        $id = $this->callTool('news', ['text' => 'Hi'], $token)[2]['run'];
        config(['plexus.mcp.wait' => 50]);
        $this->assertSame(['Unauthenticated.', true, null], $this->callTool('run_result', ['run' => $id], $token));
    }

    // Fails without: the status asked alone while a run is waited for, whose row may hold a long output.
    public function test_a_wait_reads_no_more_of_a_run_under_way_than_its_status(): void
    {
        $this->offered();
        [, $token] = $this->agentToken();
        $this->callTool('news', ['text' => 'Hi'], $token);
        config(['plexus.mcp.wait' => 2]);
        Sleep::fake();
        $reads = [];
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            if (preg_match('/^select (\S+).* from \Splexus_runs\S /', strtolower($query->sql), $asked) === 1) {
                $reads[] = trim($asked[1], '`"');
            }
        });

        $this->callTool('run_result', ['run' => Run::sole()->getKey()], $token);

        $this->assertSame(['*' => 2, 'status' => 9], array_count_values($reads));
    }

    // Fails without: each refusal said to the agent in its own sentence, with no run stored.
    public function test_what_starts_no_run_is_said_in_its_sentence(): void
    {
        Exceptions::fake();
        $trigger = ['config' => ['input' => [['name' => 'topic', 'type' => 'string', 'required' => true]]]];
        $flow = $this->offered('news', $trigger);
        [, $token] = $this->agentToken();
        $told = fn (array $arguments) => $this->callTool('news', $arguments, $token);

        $this->assertSame(['The input does not fit what the flow takes. topic is required', true, null], $told([]));

        config(['plexus.queue.connection' => 'sync']);
        $this->assertSame(
            ["Nothing was started: this host's queue would play the run inside the request.", true, null],
            $told(['topic' => 'space']),
        );
        config(['plexus.queue.connection' => 'database']);
        $this->assertSame(0, Run::count());

        $limit = [['name' => 'each', 'max' => 1, 'per_hours' => 1, 'by' => 'caller']];
        $flow->update(['settings' => $flow->settings + ['limits' => $limit]]);
        $told(['topic' => 'space']);
        $this->assertSame(
            ['Too many runs of this flow were asked for. Try again later.', true, null],
            $told(['topic' => 'space']),
        );
        $this->assertSame([1, 1], [Run::count(), AgentCall::count()]);
        Exceptions::assertNothingReported();
    }

    // Fails without: the tokens' own runs kept apart by the token's row, where two tokens had one name.
    public function test_run_result_gives_a_token_only_the_runs_it_started(): void
    {
        $this->offered();
        [$first, $token] = $this->agentToken('desk-agent');
        [, $other] = $this->agentToken('other');
        $this->callTool('news', ['text' => 'Hi'], $token);
        $this->play($run = Run::sole());
        $id = $run->getKey();
        $none = fn (int $number) => ["No run {$number} was started with this token.", true, null];

        $this->assertSame($none($id), $this->callTool('run_result', ['run' => $id], $other));
        $this->assertSame($none($id + 1), $this->callTool('run_result', ['run' => $id + 1], $token));
        $this->assertSame(['Three stories.', false, null], $this->callTool('run_result', ['run' => $id], $token));

        $this->app->make(Tokens::class)->delete($first->getKey());
        [, $again] = $this->agentToken('desk-agent');
        $this->assertSame($none($id), $this->callTool('run_result', ['run' => $id], $again));
    }

    // Fails without: a number asked for in the words an input's field is, where none is given.
    public function test_run_result_asks_for_a_whole_number(): void
    {
        [, $token] = $this->agentToken();
        $told = fn (array $arguments) => $this->callTool('run_result', $arguments, $token);

        $this->assertSame(['run is required', true, null], $told([]));
        $this->assertSame(['run must be a whole number', true, null], $told(['run' => 'x']));
    }

    // Fails without: a number past PHP's integers taken as one no run has, and said as it was given.
    public function test_a_number_past_the_integers_is_no_runs(): void
    {
        [, $token] = $this->agentToken();
        $numbers = ['9223372036854775808', '-9223372036854777856', '100000000000000000000'];

        foreach ($numbers as $number) {
            $call = '{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"run_result","arguments":{"run":'
                .$number.'}}}';

            $said = $this->sent($call, $token)->json('result.content.0.text');

            $this->assertSame("No run {$number} was started with this token.", $said);
        }
    }

    // Fails without: the tools of a call built for the token that makes it.
    public function test_a_flow_outside_the_tokens_list_cannot_be_called_by_its_name(): void
    {
        $news = $this->offered('news');
        $this->offered('weather');
        [, $token] = $this->agentToken('one', [$news]);

        $call = ['name' => 'weather', 'arguments' => (object) ['text' => 'Hi']];
        $this->mcp('tools/call', $call, $token)->assertStatus(400);

        $this->assertSame(0, Run::count());
    }

    // Fails without: each relation loaded by name, on a host that forbids a lazy loading and an unread column.
    public function test_a_host_with_strict_models_lists_and_calls_the_tools(): void
    {
        $this->offered('weather');
        $this->offered();
        [, $token] = $this->agentToken();
        Exceptions::fake();
        Model::shouldBeStrict();

        try {
            $this->assertCount(3, $this->mcp('tools/list', [], $token)->assertOk()->json('result.tools'));
            $this->assertSame('queued', $this->callTool('news', ['text' => 'Hi'], $token)[2]['status']);
            $id = Run::sole()->getKey();
            $this->assertSame('queued', $this->callTool('run_result', ['run' => $id], $token)[2]['status']);
        } finally {
            Model::shouldBeStrict(false);
        }
        Exceptions::assertNothingReported();
    }

    // Fails without: the source's name written over the caller's, for a flow that starts at a record.
    public function test_the_name_of_a_record_is_plexuss_to_write(): void
    {
        $this->app->make(Plexus::class)->record('orders', Order::class, ['id', 'total']);
        $this->offered('news', ['type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => ['created']]]);
        [, $token] = $this->agentToken();

        $this->callTool('news', ['record' => 'invoices', 'event' => 'created', 'fields' => ['id' => 5]], $token);

        $this->assertSameStored(
            ['record' => 'orders', 'event' => 'created', 'fields' => ['id' => 5]],
            Run::sole()->input,
        );
    }

    // Fails without: the arguments checked by what the tool declares, for a start whose fields no version checks.
    public function test_arguments_of_another_type_than_the_tool_declares_start_no_run(): void
    {
        $this->app->make(Plexus::class)->mailbox('support');
        $this->offered('news', ['type' => 'trigger.mail', 'config' => ['mailbox' => 'support']]);
        $this->offered('talk', ['type' => 'trigger.chat']);
        [, $token] = $this->agentToken();
        $misfit = fn (string $why) => ['The input does not fit what the flow takes. '.$why, true, null];

        $told = $this->callTool('news', ['fields' => 'x'], $token);
        $this->assertSame($misfit('fields must be a group of fields'), $told);
        $this->assertSame($misfit('text is required'), $this->callTool('talk', [], $token));
        $this->assertSame(0, Run::count());
    }

    // Fails without: the flow read again before a run of it is asked for.
    public function test_a_flow_no_longer_offered_or_with_no_active_version_is_not_called(): void
    {
        $changes = ['offer' => ['settings' => []], 'version' => ['active_version_id' => null]];
        [$token] = $this->agentToken();

        foreach ($changes as $what => $change) {
            $flow = $this->offered("news_{$what}");
            $tool = new FlowTool($flow, Offer::of($flow), $token);
            Flow::query()->findOrFail($flow->getKey())->update($change);

            $answer = $tool->handle(new Request(['text' => 'Hi']));

            $this->assertInstanceOf(Response::class, $answer, $what);
            $this->assertTrue($answer->isError());
            $this->assertSame('The flow is not offered now.', (string) $answer->content());
        }
        $this->assertSame(0, Run::count());
    }

    // Fails without: a failed asking told in the fixed sentence, on a host that shows its exceptions too.
    public function test_a_failure_to_ask_for_the_run_says_nothing_of_its_cause(): void
    {
        $this->offered();
        [, $token] = $this->agentToken();
        $this->breaksOn(fn (string $sql) => str_starts_with($sql, 'insert') && str_contains($sql, 'plexus_runs'));

        $told = $this->callTool('news', ['text' => 'Hi'], $token);

        $this->assertSame(['The run could not be asked for.', true, null], $told);
        $this->assertTheCauseIsReportedAlone($told[0]);
    }

    // Fails without: a run that has started told of, though the note of whose it is could not be written.
    public function test_a_run_whose_call_could_not_be_noted_is_told_of_all_the_same(): void
    {
        $this->offered();
        [, $token] = $this->agentToken();
        $this->breaksOn(fn (string $sql) => str_starts_with($sql, 'insert') && str_contains($sql, 'agent_calls'));

        $told = $this->callTool('news', ['text' => 'Hi'], $token);

        $this->assertSame(self::underWay(Run::sole()), $told);
        $this->assertTheCauseIsReportedAlone($told[0]);
    }

    // Fails without: a read that fails during the wait answered with the run as it was last known.
    public function test_a_failure_during_the_wait_tells_of_the_run_as_it_was_last_known(): void
    {
        config(['plexus.mcp.wait' => 50]);
        Sleep::fake();
        $this->offered();
        [, $token] = $this->agentToken();
        Sleep::whenFakingSleep(fn () => $this->breaksOn(fn (string $sql) => str_contains($sql, 'plexus_runs')));

        $told = $this->callTool('news', ['text' => 'Hi'], $token);

        $this->assertStringStartsWith('Run ', $told[0]);
        $this->assertSame([false, 'queued'], [$told[1], $told[2]['status']]);
        $this->assertTheCauseIsReportedAlone($told[0]);
        Sleep::assertSleptTimes(1);
    }

    // Fails without: a failure after the wait told in the fixed sentence, or by the number of a run just started.
    public function test_a_failure_after_the_wait_says_nothing_of_its_cause(): void
    {
        config(['plexus.mcp.wait' => 1]);
        Sleep::fake();
        $this->offered();
        [, $token] = $this->agentToken();
        $broken = false;
        $this->breaksOn(function (string $sql) use (&$broken) {
            return $broken && str_contains($sql, 'plexus_agent_tokens');
        });
        Sleep::whenFakingSleep(function () use (&$broken) {
            $broken = true;
        });

        $told = $this->callTool('news', ['text' => 'Hi'], $token);

        $this->assertSame(self::underWay($run = Run::sole()), $told);
        $broken = false;
        $told = $this->callTool('run_result', ['run' => $run->getKey()], $token);
        $this->assertSame(['The answer could not be read. Try again later.', true, null], $told);
        Exceptions::assertReportedCount(2);
    }

    // Fails without: a failed look for a token's run told in the fixed sentence.
    public function test_a_failure_of_run_result_says_nothing_of_its_cause(): void
    {
        [, $token] = $this->agentToken();
        $this->breaksOn(fn (string $sql) => str_contains($sql, 'token_id'));

        $told = $this->callTool('run_result', ['run' => 1], $token);

        $this->assertSame(['The answer could not be read. Try again later.', true, null], $told);
        $this->assertTheCauseIsReportedAlone($told[0]);
    }
}
