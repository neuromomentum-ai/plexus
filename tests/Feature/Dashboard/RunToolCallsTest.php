<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Tests\Support\OneCase;
use NeuroMomentum\Plexus\Tests\Support\ToolFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutToolTablesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\ToolCalls;

/** The tools each step of a run called, in the answer of the run's page. */
class RunToolCallsTest extends TestCase
{
    use OneCase;
    use RefreshDatabase;
    use ToolFlow;
    use WithoutToolTablesMigration;

    private const CALL = [
        'name' => 'send', 'arguments' => null, 'result' => null, 'failed' => false, 'refused' => null,
        'cost_usd' => null, 'duration_ms' => null, 'most_calls' => null,
    ];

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
        $this->sends();
    }

    private function openedRun(): Run
    {
        $version = $this->toolFlow(['send' => self::sendStep()], 'flow-'.(Run::query()->count() + 1));

        return Run::query()->create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual',
            'status' => 'failed', 'input' => [], 'started_at' => now(),
        ]);
    }

    private function called(Step $step, array $facts = [], string $tool = 'send'): void
    {
        $this->app->make(ToolCalls::class)->add($step, $tool, $facts);
    }

    /** @return list<?list<array<string, mixed>>> the calls of each step, as the run's page reads them */
    private function read(Run $run): array
    {
        return array_column($this->getJson("/plexus/api/runs/{$run->getKey()}")->assertOk()->json('run.steps'), 'tools');
    }

    // Fails without: each step's calls in the order made, and how many the run had had when one was refused
    public function test_an_agents_calls_are_listed_with_the_count_one_was_refused_at(): void
    {
        $run = $this->openedRun();
        [$first, $agent, $quiet] = [$run->openStep(1, 'send', 'tool'), $run->openStep(2, 'write', 'agent'), $run->openStep(3, 'end', 'output')];
        $this->called($first, ['call_usd' => 0.002, 'duration_ms' => 3]);
        $this->called($agent, ['arguments' => ['to' => 'Ann'], 'result' => 'Sent.', 'call_usd' => 0.002, 'duration_ms' => 12]);
        $this->called($agent, ['arguments' => ['q' => 'x'], 'failed' => true, 'duration_ms' => 1], 'look');
        $this->called($agent, ['arguments' => ['to' => 'Bo'], 'refused' => ToolCall::LIMIT]);
        $this->called($agent, ['arguments' => ['to' => 'Cy'], 'refused' => ToolCall::LIMIT]);

        $this->assertSame([
            [['cost_usd' => '0.002000', 'duration_ms' => 3] + self::CALL],
            [
                ['arguments' => ['to' => 'Ann'], 'result' => 'Sent.', 'cost_usd' => '0.002000', 'duration_ms' => 12] + self::CALL,
                ['name' => 'look', 'arguments' => ['q' => 'x'], 'failed' => true, 'duration_ms' => 1] + self::CALL,
                ['arguments' => ['to' => 'Bo'], 'refused' => 'limit', 'most_calls' => 2] + self::CALL,
                ['arguments' => ['to' => 'Cy'], 'refused' => 'limit', 'most_calls' => 2] + self::CALL,
            ],
            null,
        ], array_map(fn (?array $calls) => $calls === null ? null : array_map(self::inOrder(...), $calls), $this->read($run)));
    }

    /** The call with its keys in the order this file writes them. */
    private static function inOrder(array $call): array
    {
        $changed = array_filter($call, fn (mixed $value, string $key) => $value !== self::CALL[$key], ARRAY_FILTER_USE_BOTH);

        return $changed + self::CALL;
    }

    // Fails without: a call the model asked for on its last turn, which no tool was run for, listed after those that were made
    public function test_a_call_no_turn_was_left_to_run_is_listed_after_the_calls_made(): void
    {
        $run = $this->openedRun();
        $loaded = ['name' => FlowAgent::loader(), 'arguments' => ['name' => 'tone'], 'result' => 'Loaded the skill "tone".'];
        $sent = fn (string $to, ?string $result) => ['name' => 'send_message', 'arguments' => ['to' => $to], 'result' => $result];
        foreach ([[$loaded, $sent('Ann', 'Sent.'), $sent('Bob', null)], [$loaded, $sent('Ann', null)]] as $at => $asked) {
            $step = $run->openStep($at + 1, 'write', 'agent');
            $this->called($step, ['arguments' => ['to' => 'Ann'], 'failed' => $at === 1, 'result' => $at === 1 ? null : 'Sent.', 'duration_ms' => 2]);
            $step->update(['output' => ['text' => '', 'tool_calls' => $asked]]);
        }

        [$first, $second] = $this->read($run);

        $this->assertSame(['send', 'send_message'], array_column($first, 'name'));
        $this->assertSame([2, null], array_column($first, 'duration_ms'));
        $this->assertSame(['to' => 'Bob'], $first[1]['arguments']);
        $this->assertCount(1, $second);
    }

    // Fails without: the list of an agent with no calls written down read from what its step stored, its loads left out
    public function test_a_step_from_before_the_calls_were_kept_lists_what_it_stored(): void
    {
        $run = $this->openedRun();
        $calls = [
            ['name' => FlowAgent::loader(), 'arguments' => ['name' => 'tone'], 'result' => 'Loaded the skill "tone".'],
            ['name' => 'send_message', 'arguments' => ['to' => 'Ann'], 'result' => 'Sent.'],
            'a call', ['name' => 5], ['name' => 'odd', 'arguments' => 'x', 'result' => ['y']],
        ];
        $run->openStep(1, 'write', 'agent')->update(['output' => ['text' => 'Hi', 'tool_calls' => $calls]]);
        $run->openStep(2, 'load', 'agent')->update(['output' => ['tool_calls' => [$calls[0]]]]);
        $run->openStep(3, 'send', 'tool')->update(['output' => ['tool_calls' => $calls]]);
        $listed = [
            ['name' => 'send_message', 'arguments' => ['to' => 'Ann'], 'result' => 'Sent.', 'failed' => false] + self::CALL,
            ['name' => 'odd'] + self::CALL,
        ];

        $this->assertEquals([$listed, null, null], $this->read($run));
        // So does a page read before the migration.
        $this->assertSame($listed[0]['name'], $this->withoutToolTablesMigration(function () use ($calls) {
            $run = $this->openedRun();
            $run->openStep(1, 'write', 'agent')->update(['output' => ['tool_calls' => $calls]]);
            $run->openStep(2, 'send', 'tool');
            $read = $this->read($run);
            $this->assertNull($read[1]);

            return $read[0][0]['name'];
        }));
    }

    // Fails without: a step's calls read from their rows and not from an output it never had
    public function test_a_step_that_failed_after_a_call_lists_it(): void
    {
        $this->sends(fn () => throw new \RuntimeException('Down.'));
        $version = $this->toolFlow(['send' => self::sendStep()]);

        $calls = $this->read($this->playTools($version));

        $this->assertNull($calls[0]);
        $this->assertSame(['send', true, null], [$calls[1][0]['name'], $calls[1][0]['failed'], $calls[1][0]['refused']]);
    }

    // Fails without: a call an evaluation answered told from one that was made
    public function test_a_tool_step_of_an_evaluation_says_the_tool_was_not_called(): void
    {
        $this->limit(['evaluated' => false, 'instead' => 'Not sent.']);
        $version = $this->toolFlow(['send' => self::sendStep()]);
        $this->only('messages', $this->endingAt('send'));
        $this->app->make(Evaluator::class)->play($version);

        $calls = $this->read(Run::query()->sole());

        $this->assertSame(['evaluation', null, null], [$calls[1][0]['refused'], $calls[1][0]['duration_ms'], $calls[1][0]['most_calls']]);
        $this->assertSame([], $this->sent);
    }

    // Fails without: the calls of every step read at once
    public function test_the_calls_of_ten_steps_are_one_query(): void
    {
        $run = $this->openedRun();
        foreach (range(1, 10) as $sequence) {
            $this->called($run->openStep($sequence, "a{$sequence}", 'agent'), ['arguments' => [], 'result' => 'ok']);
        }
        $asked = [];
        DB::listen(function ($query) use (&$asked): void {
            $asked[] = $query->sql;
        });

        $this->assertCount(10, array_filter($this->read($run)));
        $this->assertCount(1, preg_grep('/from .plexus_tool_calls./', $asked));
    }
}
