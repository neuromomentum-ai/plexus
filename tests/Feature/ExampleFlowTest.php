<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

class ExampleFlowTest extends TestCase
{
    use RefreshDatabase;

    private function file(): string
    {
        return __DIR__.'/../../examples/hello.json';
    }

    private function imported(): void
    {
        $this->artisan('plexus:import', ['file' => $this->file()])->assertExitCode(0);
        $this->artisan('plexus:activate', ['flow' => 'hello', 'version' => 1])->assertExitCode(0);
    }

    // Fails without: examples/hello.json (the quick start imports it from vendor/neuromomentum/plexus/examples).
    public function test_the_example_flow_imports_and_is_activated_at_once()
    {
        $this->imported();

        $this->assertSame(1, Flow::where('slug', 'hello')->first()->activeVersion->number);
    }

    // Fails without: the example's start -> end graph and the fixed text of its output node.
    public function test_the_example_flow_answers_hi_with_its_fixed_text()
    {
        $this->imported();

        $run = $this->app->make(Plexus::class)->run('hello', ['text' => 'Hi']);

        $this->assertSame('done', $run->status);
        $this->assertSame('Hello from Plexus.', $run->output['text']);
        $this->assertSame(['start', 'end'], $run->steps()->pluck('node_id')->all());
        // Getting started says of this run: no tokens or cost, and nothing recorded as given to either step.
        $this->assertNull($run->cost_usd);
        $this->assertSame([null, null], $run->steps()->orderBy('sequence')->get()->map(fn ($step) => $step->input)->all());
        $this->assertSame([0, 0], [(int) $run->steps()->sum('input_tokens'), (int) $run->steps()->sum('output_tokens')]);
    }

    // Fails without: the example's fixed text, which the quick start prints from plexus:run.
    public function test_the_console_runs_the_example_as_the_quick_start_writes_it()
    {
        $this->imported();

        $this->artisan('plexus:run', ['flow' => 'hello', '--input' => 'Hi'])
            ->expectsOutputToContain('Hello from Plexus.')
            ->assertExitCode(0);
    }

    // Fails without: the example holding only nodes that call no model and no knowledge.
    public function test_the_example_calls_no_model()
    {
        $this->artisan('plexus:import', ['file' => $this->file()])->assertExitCode(0);

        $this->assertNull(Flow::where('slug', 'hello')->first()->versions()->where('number', 1)->first()->whyNotActivatable());
    }

    private function gate(): string
    {
        return __DIR__.'/../../examples/decide.json';
    }

    // Fails without: examples/decide.json (the quick start's step 4 imports it from vendor/neuromomentum/plexus/examples).
    public function test_the_gate_example_imports_on_its_own_and_its_activation_is_refused_without_a_key_or_a_call()
    {
        // A caller with no answer: any model call would throw, and none is recorded.
        $caller = new FakeCaller;
        $this->app->instance(Caller::class, $caller);

        $this->artisan('plexus:import', ['file' => $this->gate()])->assertExitCode(0);
        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutputToContain('A version that calls a model needs a passed evaluation.')
            ->assertExitCode(1);

        $this->assertSame([], $caller->specs);
        $flow = Flow::where('slug', 'decide')->first();
        $this->assertNull($flow->active_version_id);
        // Its cases come with it and read as a set, so that with a key `plexus:eval decide 1` has four to play.
        $this->assertCount(4, $flow->caseSet($this->app->make(Registry::class))->cases());
    }

    // Fails without: the example being the worked example's flow and its cases, so the pages and the file stay one flow.
    public function test_the_gate_example_is_the_worked_examples_flow_with_its_cases()
    {
        $example = json_decode(file_get_contents($this->gate()), true);
        $flow = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);

        $this->assertSame($flow['flow'], $example['flow']);
        $this->assertSame($flow['version'], $example['version']);
        $this->assertSame($cases, $example['cases']);
    }
}
