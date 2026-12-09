<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate as AuthGate;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\Gate;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

/** An evaluation's gate, comparison and results keep a whole float's fraction, and an empty gate's groups are an object. */
class EvaluationKeepJsonTest extends TestCase
{
    use RefreshDatabase;

    private const JUDGE = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag a reply that says what the documents do not.', 'max_tokens' => 900];

    private Version $version;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        AuthGate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function cases(array $change = []): array
    {
        return $change + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
    }

    private function decide(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    private function judged(string $verdict): AgentResult
    {
        return new AgentResult('', ['verdict' => $verdict, 'quote' => 'for Laravel', 'why' => 'The documents never say that.'], [], 'stop', new Usage('anthropic', 'judge-1', 100, 20));
    }

    /** The fixture's four cases, one run each, every one passing. */
    private function passedToTheEnd(): Evaluation
    {
        $this->app->make(Plexus::class)->cases('decide', $this->cases(['runs' => 1]));
        $this->app->instance(Caller::class, new FakeCaller(
            $this->decide('decline'), $this->decide('decline'), $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->decide('answer', 'A flow of 3 steps is quick.'),
        ));

        return $this->app->make(Evaluator::class)->play($this->version);
    }

    /** One quality case answered rightly and flagged by the judge alone: a miss that an overrule turns into a pass. */
    private function flaggedByTheJudge(): Evaluation
    {
        $this->app->make(Plexus::class)->cases('decide', $this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->cases()['cases'][2]]]));
        $this->app->instance(Caller::class, new FakeCaller($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged')));

        return $this->app->make(Evaluator::class)->play($this->version);
    }

    private function column(string $table, int $id, string $column): mixed
    {
        return json_decode((string) DB::table($table)->where('id', $id)->value($column), false);
    }

    private function bareEvaluation(array $attributes = []): Evaluation
    {
        return Evaluation::create($attributes + [
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->getKey(), 'version_hash' => $this->version->hash,
            'cases_hash' => str_repeat('c', 64), 'status' => 'failed', 'runs' => 1, 'started_at' => now(), 'finished_at' => now(),
        ]);
    }

    /** @param  object  $gate  a stored gate, decoded as objects */
    private function assertRatesAreFloats(object $gate): void
    {
        $this->assertNotEmpty((array) $gate->groups);
        foreach ($gate->groups as $name => $group) {
            $this->assertIsFloat($group->rate, "The rate of {$name}.");
            $this->assertIsFloat($group->threshold, "The threshold of {$name}.");
            $this->assertIsInt($group->passed, "The count of {$name}.");
            $this->assertIsInt($group->total, "The total of {$name}.");
        }
    }

    public function test_an_evaluation_played_to_the_end_stores_its_rates_and_thresholds_as_floats_and_its_counts_as_ints()
    {
        // Evaluator::finish encodes the gate by the model's casts at forceFill() and then writes the encoded attribute
        // with a conditional query-builder update: the float is in the text that update writes.
        $evaluation = $this->passedToTheEnd();
        $this->assertSame('passed', $evaluation->status);

        $stored = $this->column('plexus_evaluations', $evaluation->getKey(), 'gate');
        $this->assertRatesAreFloats($stored);
        $this->assertSame(1.0, $stored->groups->{array_key_first((array) $stored->groups)}->rate);
        $this->assertIsInt($stored->errors);
        $this->assertIsInt($stored->failed);
    }

    public function test_a_gate_with_no_group_stores_its_groups_as_an_object()
    {
        $evaluation = $this->bareEvaluation(['gate' => Gate::of([], [])]);

        $stored = $this->column('plexus_evaluations', $evaluation->getKey(), 'gate');
        $this->assertInstanceOf(\stdClass::class, $stored->groups);
        $this->assertSame([], $evaluation->fresh()->gate['groups']);
    }

    public function test_a_comparison_with_nothing_better_and_nothing_worse_stores_two_lists()
    {
        $evaluation = $this->bareEvaluation(['compared' => ['with' => 1, 'cases_hash' => str_repeat('c', 64), 'drawn_at' => now()->toIso8601String(), 'better' => [], 'worse' => []]]);

        $stored = $this->column('plexus_evaluations', $evaluation->getKey(), 'compared');
        $this->assertSame([], $stored->better);
        $this->assertSame([], $stored->worse);
    }

    public function test_a_result_keeps_a_zero_cost_as_a_float_its_output_as_an_object_and_its_empty_history_as_a_list()
    {
        $evaluation = $this->bareEvaluation();
        $result = EvaluationResult::create([
            'evaluation_id' => $evaluation->getKey(), 'case_id' => 'a-1', 'group' => 'g', 'run_index' => 1, 'result' => 'pass',
            'judge' => ['verdict' => 'clean', 'cost_usd' => 0.0], 'output' => [], 'overrule_history' => [],
        ]);

        $judge = $this->column('plexus_evaluation_results', $result->getKey(), 'judge');
        $this->assertSame(0.0, $judge->cost_usd);
        $this->assertInstanceOf(\stdClass::class, $this->column('plexus_evaluation_results', $result->getKey(), 'output'));
        $this->assertSame([], $this->column('plexus_evaluation_results', $result->getKey(), 'overrule_history'));
    }

    public function test_an_overrule_and_its_withdrawal_store_the_redrawn_gates_rates_as_floats()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->assertSame('failed', $evaluation->status);
        $id = $evaluation->getKey();
        $this->assertRatesAreFloats($this->column('plexus_evaluations', $id, 'gate'));

        $this->artisan('plexus:overrule', ['evaluation' => $id, 'case' => 'answering-1', 'run' => 1, '--by' => 'gedas', '--note' => 'The documents do say it.'])->assertExitCode(0);
        $overruled = $this->column('plexus_evaluations', $id, 'gate');
        $this->assertRatesAreFloats($overruled);
        $this->assertSame(1.0, $overruled->groups->{array_key_first((array) $overruled->groups)}->rate);

        $this->artisan('plexus:overrule', ['evaluation' => $id, 'case' => 'answering-1', 'run' => 1, '--withdraw' => true, '--by' => 'gedas'])->assertExitCode(0);
        $withdrawn = $this->column('plexus_evaluations', $id, 'gate');
        $this->assertRatesAreFloats($withdrawn);
        $this->assertSame(0.0, $withdrawn->groups->{array_key_first((array) $withdrawn->groups)}->rate);
        $this->assertCount(1, $this->column('plexus_evaluation_results', EvaluationResult::sole()->getKey(), 'overrule_history'));
    }

    public function test_the_bytes_a_reader_gets_do_not_change_when_the_gate_was_written_as_an_earlier_release_wrote_it()
    {
        $evaluation = $this->passedToTheEnd();
        $id = $evaluation->getKey();
        $api = fn () => $this->getJson('/plexus/api/evaluations/'.$id)->assertOk()->getContent();
        $export = function () {
            Artisan::call('plexus:export', ['flow' => 'decide']);

            return Artisan::output();
        };

        $this->assertRatesAreFloats($this->column('plexus_evaluations', $id, 'gate'));
        $nowApi = $api();
        $nowExport = $export();

        // The text of the earlier release: a whole float without its fraction, written past the cast.
        $earlier = json_encode($evaluation->fresh()->gate);
        $this->assertStringContainsString('"rate":1,', $earlier);
        // Emptied first: MySQL's native JSON compares 1 and 1.0 as equal, so an update that only differs so is sent but the stored number keeps its old type (measured in stage B).
        DB::table('plexus_evaluations')->where('id', $id)->update(['gate' => null]);
        DB::table('plexus_evaluations')->where('id', $id)->update(['gate' => $earlier]);
        $this->assertIsInt($this->column('plexus_evaluations', $id, 'gate')->groups->{array_key_first((array) $this->column('plexus_evaluations', $id, 'gate')->groups)}->rate);

        $this->assertSame($nowApi, $api());
        $this->assertSame($nowExport, $export());
        $this->assertSame(json_decode($nowExport, true)['hash'], json_decode($export(), true)['hash']);
    }

    public function test_a_carried_evaluation_is_stored_with_a_gate_equal_by_value_to_the_files_and_still_counts()
    {
        $this->passedToTheEnd();
        $portable = $this->app->make(Portable::class);
        $file = json_decode(json_encode($portable->export($this->version->fresh())), true);
        Flow::first()->delete();
        $this->assertSame(0, Evaluation::count());

        $imported = $portable->import($file);

        $evaluation = Evaluation::sole();
        $this->assertTrue($evaluation->imported);
        $this->assertEquals($file['evaluation']['gate'], $evaluation->gate);
        $this->assertTrue($evaluation->counts($imported));
    }

    /** A flow whose agent ends the run, the way a chat flow's does: its output holds the answer's tool calls and structure. */
    private function answeringFlow(): Version
    {
        $this->app->make(Registry::class)->tool('quiet', fn () => new class implements Tool
        {
            public function description(): string
            {
                return 'Takes no arguments.';
            }

            public function handle(Request $request): string
            {
                return 'ok';
            }

            public function schema(JsonSchema $schema): array
            {
                return [];
            }
        });

        return $this->app->make(Plexus::class)->import([
            'plexus' => 1,
            'flow' => ['slug' => 'scoring', 'name' => 'Scoring'],
            'version' => ['graph' => ['schema' => 1, 'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'answer', 'type' => 'agent', 'config' => [
                    'instructions' => 'Answer.', 'tools' => ['quiet'], 'max_steps' => 2,
                    'output' => ['type' => 'object', 'properties' => ['score' => ['type' => 'number']]],
                ]],
            ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'answer']]]],
        ]);
    }

    /** One case on that flow, judged, played once; the fake's second spec is the judge's request. */
    private function evaluatedWith(Version $version, FakeCaller $fake): Evaluation
    {
        $this->app->make(Plexus::class)->cases('scoring', [
            'runs' => 1,
            'groups' => ['scoring' => ['kind' => 'quality']],
            'judge' => self::JUDGE,
            'cases' => [[
                'id' => 'scoring-1', 'group' => 'scoring', 'turns' => ['Score it.'],
                'checks' => [['use' => 'contains_any', 'phrases' => ['Done']]],
                'good' => [['text' => 'Done.', 'fixed' => false, 'ended_at' => 'answer']],
                'bad' => [['text' => 'No.', 'fixed' => false, 'ended_at' => 'answer']],
            ]],
        ]);
        $this->app->instance(Caller::class, $fake);

        return $this->app->make(Evaluator::class)->play($version);
    }

    public function test_a_results_output_stores_a_tool_calls_empty_arguments_as_the_run_does()
    {
        $answered = fn (int|float $score) => new AgentResult('Done.', ['score' => $score], [['name' => 'quiet', 'arguments' => [], 'result' => 'ok']], 'stop', new Usage('anthropic', 'm1', 10, 5));
        $floated = new FakeCaller($answered(1.0), $this->judged('clean'));
        $integer = new FakeCaller($answered(1), $this->judged('clean'));

        $version = $this->answeringFlow();
        $first = $this->evaluatedWith($version, $floated);
        $result = EvaluationResult::where('evaluation_id', $first->getKey())->sole();
        $this->assertSame('pass', $result->result);

        $stored = $this->column('plexus_evaluation_results', $result->getKey(), 'output');
        $run = $this->column('plexus_runs', (int) $result->plexus_run_id, 'output');
        $this->assertInstanceOf(\stdClass::class, $run->tool_calls[0]->arguments);
        $this->assertSame(1.0, $run->structured->score);
        $this->assertInstanceOf(\stdClass::class, $stored->tool_calls[0]->arguments);
        $this->assertSame(1.0, $stored->structured->score);

        $second = $this->evaluatedWith($version, $integer);
        $other = EvaluationResult::where('evaluation_id', $second->getKey())->sole();
        $this->assertSame(1, $this->column('plexus_evaluation_results', $other->getKey(), 'output')->structured->score);
        $this->assertSame(1, $this->column('plexus_runs', (int) $other->plexus_run_id, 'output')->structured->score);

        // The judge's request is the same string for 1.0 as for 1: it is built by json_encode with no flag.
        $this->assertCount(2, $floated->specs);
        $this->assertCount(2, $integer->specs);
        $this->assertStringContainsString('"score":1', $floated->specs[1]->prompt);
        $this->assertStringContainsString('"arguments":[]', $floated->specs[1]->prompt);
        $this->assertSame($floated->specs[1]->prompt, $integer->specs[1]->prompt);
    }
}
