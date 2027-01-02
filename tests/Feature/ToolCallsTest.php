<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\ToolLimit;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Tests\Support\WithoutToolTablesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\ToolCalls;
use NeuroMomentum\Plexus\Tools\ToolLimits;

class ToolCallsTest extends TestCase
{
    use RefreshDatabase;
    use WithoutToolTablesMigration;

    private const NONE = ['most_calls' => null, 'call_usd' => null, 'evaluated' => true, 'instead' => null];

    private ?Version $version = null;

    private function openedRun(): Run
    {
        $file = (string) file_get_contents(__DIR__.'/../fixtures/decide.json');
        $this->version ??= $this->app->make(Plexus::class)->import(json_decode($file, true));

        return Run::query()->create([
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->getKey(), 'triggered_by' => 'manual',
            'status' => 'running', 'input' => [], 'started_at' => now(),
        ]);
    }

    private function calls(): ToolCalls
    {
        return $this->app->make(ToolCalls::class);
    }

    // Fails without: a row's own values by the name, and the same answer as with no row where there is no table
    public function test_the_limits_of_a_tool_are_its_rows_or_none(): void
    {
        ToolLimit::query()->create([
            'tool' => 'send', 'most_calls' => 2, 'call_usd' => 0.002, 'evaluated' => false, 'instead' => 'Sent.',
            'via' => 'code',
        ]);

        $limits = $this->app->make(ToolLimits::class);
        $set = ['most_calls' => 2, 'call_usd' => 0.002, 'evaluated' => false, 'instead' => 'Sent.'];
        $this->assertSame([$set, self::NONE], [$limits->of('send'), $limits->of('Send')]);
        $this->assertSame(['send'], array_keys($limits->all()));

        $without = $this->withoutToolTablesMigration(fn () => (new ToolLimits)->of('send'));

        $this->assertSame(self::NONE, $without);
    }

    // Fails without: a count over the run, which leaves out what was refused for the limit and what other runs called
    public function test_the_calls_made_are_counted_over_the_whole_run(): void
    {
        [$run, $other] = [$this->openedRun(), $this->openedRun()];
        [$first, $second] = [$run->openStep(1, 'a', 'agent'), $run->openStep(2, 'b', 'agent')];
        $this->calls()->add($first, 'send', []);
        $this->calls()->add($first, 'look', []);
        $this->calls()->add($second, 'send', ['refused' => ToolCall::EVALUATION]);
        $this->calls()->add($second, 'send', ['refused' => ToolCall::LIMIT]);
        $this->calls()->add($other->openStep(1, 'a', 'agent'), 'send', []);

        $this->assertSame(2, $this->calls()->made($second, 'send'));
        // Another job begins with nothing in memory.
        $this->app->forgetInstance(ToolCalls::class);
        $this->assertSame(2, $this->calls()->made($second, 'send'));
        $this->calls()->add($second, 'look', []);
        $this->assertSame([1, 2, 3], $second->toolCalls()->pluck('position')->all());
    }

    // Fails without: a price handed out once, since a step's spending may be asked for twice
    public function test_the_price_of_a_steps_calls_is_handed_out_once(): void
    {
        $step = $this->openedRun()->openStep(1, 'a', 'agent');
        $this->calls()->add($step, 'send', ['call_usd' => 0.002]);
        $this->calls()->add($step, 'send', ['call_usd' => 0.003]);

        $this->assertSame([0.005, null], [$this->calls()->settle($step), $this->calls()->settle($step)]);
    }

    // Fails without: the open step held by its run, so that a called run has its own and the caller's comes back
    public function test_the_step_being_played_is_that_of_the_innermost_run(): void
    {
        [$calling, $called] = [$this->openedRun(), $this->openedRun()];
        [$outer, $inner] = [$calling->openStep(1, 'a', 'subflow'), $called->openStep(1, 'b', 'agent')];
        $playing = $this->app->make(Playing::class);
        $open = fn () => $this->calls()->step()?->getKey();

        $seen = $playing->during($calling, function () use ($playing, $calling, $called, $outer, $inner, $open) {
            $this->calls()->opened($calling, $outer);
            $within = $playing->during($called, function () use ($called, $inner, $open) {
                $before = $open();
                $this->calls()->opened($called, $inner);

                return [$before, $open()];
            });

            return [...$within, $open()];
        });

        $this->assertSame([null, $inner->getKey(), $outer->getKey(), null], [...$seen, $open()]);
    }

    // Fails without: a write that is reported and not thrown, since the tool has acted by then
    public function test_a_call_that_cannot_be_written_down_is_reported_and_still_counted(): void
    {
        Exceptions::fake();
        ToolCall::creating(fn () => throw new \RuntimeException('No room.'));
        $step = $this->openedRun()->openStep(1, 'a', 'agent');

        $this->calls()->add($step, 'send', ['call_usd' => 0.002]);

        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'No room.');
        $this->assertSame([1, 0.002], [$this->calls()->made($step, 'send'), $this->calls()->settle($step)]);
    }

    // Fails without: texts a database takes, and an answer cut where it is long
    public function test_what_is_written_down_is_clean_and_a_long_answer_is_cut(): void
    {
        $step = $this->openedRun()->openStep(1, 'a', 'agent');

        $this->calls()->add($step, 'send', [
            'arguments' => ['to' => "A\0n\xFF", 'deep' => ['x' => "b\0"]],
            'result' => str_repeat('ž', Lengths::TOOL_RESULT + 1),
        ]);

        $row = ToolCall::query()->sole();
        $this->assertSame(['to' => 'An?', 'deep' => ['x' => 'b']], $row->arguments);
        $this->assertSame(str_repeat('ž', Lengths::TOOL_RESULT), $row->result);
    }

    // Fails without: the calls still counted and priced where their table is not there
    public function test_with_no_table_a_call_is_counted_and_priced_in_memory(): void
    {
        $seen = $this->withoutToolTablesMigration(function () {
            $step = new Step(['run_id' => 1]);
            $step->setAttribute('id', 1);
            $this->calls()->add($step, 'send', ['call_usd' => 0.002]);

            return [$this->calls()->made($step, 'send'), $this->calls()->settle($step)];
        });

        $this->assertSame([1, 0.002], $seen);
    }
}
