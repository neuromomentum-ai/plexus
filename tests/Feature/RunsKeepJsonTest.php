<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\History;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * What a chat turn writes keeps its shape: an empty object a run, a step or a thread holds is stored as {}, a whole float
 * keeps its fraction, and what a host or a model owns is stored as it was given (a list nested in it stays []). Decoding
 * is untouched, so every reader sees an empty object as [].
 */
class RunsKeepJsonTest extends TestCase
{
    use ReadsStoredJson;
    use RefreshDatabase;

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        $this->registry->tool('quiet', fn () => new class implements Tool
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
        $this->registry->node(new ClosureNode('emits', fn ($config, $context) => new Outcome('out', [
            'score' => 2.0,
            'tool_calls' => [['name' => 'lookup', 'arguments' => [], 'result' => null]],
        ])));
    }

    /** A step's column of a run, as stored. */
    private function step(Run $run, string $node, string $column): mixed
    {
        $id = Step::where('run_id', $run->getKey())->where('node_id', $node)->value('id');
        $this->assertNotNull($id, "The run has no step {$node}.");

        return $this->stored('plexus_steps', $id, $column);
    }

    private function flow(): Flow
    {
        return Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']);
    }

    /** @param  list<array>  $nodes  @param  list<array>  $edges */
    private function version(array $nodes, array $edges, ?Flow $flow = null): Version
    {
        return Version::draft($flow ?? $this->flow(), Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $this->registry));
    }

    /** A trigger, then a condition on input.n (equals 1) with the ports one and else, each ending at an output. */
    private function routing(?Flow $flow = null): Version
    {
        return $this->version([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'route', 'type' => 'condition', 'config' => ['cases' => [['port' => 'one', 'path' => 'input.n', 'equals' => 1]]]],
            ['id' => 'matched', 'type' => 'output', 'config' => ['text' => 'one']],
            ['id' => 'other', 'type' => 'output', 'config' => ['text' => 'else']],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'route'],
            ['from' => 'route', 'port' => 'one', 'to' => 'matched'],
            ['from' => 'route', 'port' => 'else', 'to' => 'other'],
        ], $flow);
    }

    /** A trigger and an agent that ends the run. */
    private function asking(): Version
    {
        return $this->version([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'help', 'type' => 'agent', 'config' => ['instructions' => 'Help.']],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'help']]);
    }

    /** A trigger, a tool that takes no arguments, and an output. */
    private function calling(): Version
    {
        return $this->version([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'call', 'type' => 'tool', 'config' => ['tool' => 'quiet']],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'done']],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'call'], ['from' => 'call', 'port' => 'out', 'to' => 'end']]);
    }

    private function play(Version $version, array $input, ?Thread $thread = null): Run
    {
        return $this->app->make(Interpreter::class)->run($version, $input, $thread);
    }

    private function answered(?array $structured, array $toolCalls, string $text = 'Done.'): void
    {
        $this->app->instance(Caller::class, new FakeCaller(new AgentResult($text, $structured, $toolCalls, 'stop', new Usage('anthropic', 'm1', 10, 5))));
    }

    /** The turn of test 3: a model's answer with a structure and two tool calls, on a thread. */
    private function playedAnswer(): Run
    {
        $version = $this->asking();
        $thread = Thread::create(['flow_id' => $version->flow_id]);
        $this->answered(['score' => 1.0, 'count' => 2], [
            ['name' => 'lookup', 'arguments' => [], 'result' => 'a'],
            ['name' => 'pay', 'arguments' => ['amount' => 10.0, 'tags' => []], 'result' => null],
        ]);

        return $this->play($version, ['text' => 'Hi'], $thread);
    }

    private function assertToolCallsKept(mixed $calls): void
    {
        $this->assertCount(2, $calls);
        $this->assertInstanceOf(\stdClass::class, $calls[0]->arguments);
        $this->assertSame(10.0, $calls[1]->arguments->amount);
        $this->assertSame([], $calls[1]->arguments->tags);
    }

    private function assertAnswerKept(\stdClass $output): void
    {
        $this->assertToolCallsKept($output->tool_calls);
        $this->assertSame(1.0, $output->structured->score);
        $this->assertSame(2, $output->structured->count);
    }

    public function test_an_empty_input_and_a_conditions_output_are_stored_as_objects()
    {
        $run = $this->play($this->routing(), []);

        $this->assertSame('done', $run->status);
        $this->assertInstanceOf(\stdClass::class, $this->stored('plexus_runs', $run->getKey(), 'input'));
        $this->assertInstanceOf(\stdClass::class, $this->step($run, 'start', 'output'));
        $this->assertInstanceOf(\stdClass::class, $this->step($run, 'route', 'output'));

        $fresh = $run->fresh();
        $this->assertSame([], $fresh->input);
        $this->assertSame([], $fresh->steps->firstWhere('node_id', 'start')->output);
        $this->assertSame([], $fresh->steps->firstWhere('node_id', 'route')->output);
    }

    public function test_a_whole_float_given_to_a_run_is_kept_in_the_run_and_in_its_steps()
    {
        $version = $this->routing();
        $run = $this->play($version, ['n' => 1.0, 'm' => 1, 'list' => []]);

        $input = $this->stored('plexus_runs', $run->getKey(), 'input');
        $this->assertSame(1.0, $input->n);
        $this->assertSame(1, $input->m);
        $this->assertSame([], $input->list);
        $trigger = $this->step($run, 'start', 'output');
        $this->assertSame(1.0, $trigger->n);
        $this->assertSame(1, $trigger->m);
        $this->assertSame([], $trigger->list);
        $values = (array) $this->step($run, 'route', 'input')->values;
        $this->assertSame(1.0, $values['input.n']);
        $this->assertSame(1.0, $run->fresh()->input['n']);
        $this->assertSame(1, $run->fresh()->input['m']);

        // A host's shape: strings, booleans and a list that is often empty. A list nested in an input is declared nowhere.
        $given = ['text' => 'x', 'kind' => 'ask', 'ready' => [], 'dropped' => true, 'sent' => false];
        $hosts = $this->play($this->version([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => '{{ input.text }}', 'data' => ['kind' => '{{ input.kind }}']]],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'end']]), $given);

        $this->assertSame('done', $hosts->status);
        $stored = $this->stored('plexus_runs', $hosts->getKey(), 'input');
        $this->assertSame([], $stored->ready);
        $this->assertTrue($stored->dropped);
        $this->assertFalse($stored->sent);
        $this->assertSameStored($given, $hosts->fresh()->input);
        $output = $this->stored('plexus_runs', $hosts->getKey(), 'output');
        $this->assertInstanceOf(\stdClass::class, $output);
        $this->assertSame('x', $output->text);
        $this->assertSame('ask', $output->kind);

        // The same row as an earlier release wrote it: a nested empty list and the booleans are stored alike by both.
        $this->assertSame([], $this->writeAsEarlier('plexus_runs', $hosts->getKey(), ['input']), 'The host shape holds nothing an earlier release wrote differently.');
        $this->assertSameStored($given, $hosts->fresh()->input);
        $this->assertSame([], $this->stored('plexus_runs', $hosts->getKey(), 'input')->ready);
        $this->assertSame([], $this->writeAsEarlier('plexus_runs', $hosts->getKey(), ['output']));
        $this->assertSame('ask', $hosts->fresh()->output['kind']);
        $this->assertSame('x', $hosts->fresh()->output['text']);
    }

    public function test_a_models_answer_is_kept_in_the_step_the_run_and_the_message()
    {
        $run = $this->playedAnswer();

        $this->assertSame('done', $run->status);
        $this->assertAnswerKept($this->step($run, 'help', 'output'));
        $this->assertAnswerKept($this->stored('plexus_runs', $run->getKey(), 'output'));
        $message = Message::where('role', 'assistant')->sole();
        $this->assertToolCallsKept($this->stored('plexus_messages', $message->getKey(), 'tool_calls'));
        $this->assertSame([], $message->fresh()->tool_calls[0]['arguments']);
        $this->assertSame(10.0, $message->fresh()->tool_calls[1]['arguments']['amount']);

        // What the agent was given on the first turn of a thread: a prompt and its history, which is a list nested in
        // the input and declared nowhere, so an empty one stays [].
        $given = $this->step($run, 'help', 'input');
        $this->assertInstanceOf(\stdClass::class, $given);
        $this->assertSame('Hi', $given->prompt);
        $this->assertTrue(is_array($given->messages));
        $this->assertSame([], $given->messages);

        // An answer with no tool call and no structure: what the node writes today is an empty list and a null.
        $version = $this->asking();
        $thread = Thread::create(['flow_id' => $version->flow_id]);
        $this->answered(null, []);
        $plain = $this->play($version, ['text' => 'Hi'], $thread);

        $output = $this->step($plain, 'help', 'output');
        $this->assertSame([], $output->tool_calls);
        $this->assertNull($output->structured);
        $this->assertSame([], $this->stored('plexus_runs', $plain->getKey(), 'output')->tool_calls);
        $this->assertNull($this->stored('plexus_runs', $plain->getKey(), 'output')->structured);
        $this->assertSame([], $this->stored('plexus_messages', Message::where('run_id', $plain->getKey())->where('role', 'assistant')->value('id'), 'tool_calls'));
    }

    public function test_a_tool_steps_empty_arguments_are_stored_as_an_object()
    {
        $run = $this->play($this->calling(), ['text' => 'Hi']);

        $this->assertSame('done', $run->status);
        $input = $this->step($run, 'call', 'input');
        $this->assertInstanceOf(\stdClass::class, $input);
        $this->assertSame(['arguments'], array_keys((array) $input));
        $this->assertInstanceOf(\stdClass::class, $input->arguments);
        $this->assertSame([], (array) $input->arguments);
        $this->assertSame([], Step::where('run_id', $run->getKey())->where('node_id', 'call')->first()->input['arguments']);
    }

    public function test_a_thread_and_an_entry_keep_what_a_host_wrote()
    {
        $flow = $this->flow();
        $empty = Thread::create(['flow_id' => $flow->getKey(), 'meta' => []]);
        $this->assertInstanceOf(\stdClass::class, $this->stored('plexus_threads', $empty->getKey(), 'meta'));
        $this->assertSame([], $empty->fresh()->meta);

        $thread = Thread::create(['flow_id' => $flow->getKey(), 'thread_key' => 'k', 'meta' => ['evaluation' => 7, 'weight' => 2.0]]);
        $meta = $this->stored('plexus_threads', $thread->getKey(), 'meta');
        $this->assertSame(7, $meta->evaluation);
        $this->assertSame(2.0, $meta->weight);

        $entry = ThreadEntry::create(['thread_id' => $thread->getKey(), 'kind' => 'note', 'data' => ['run' => 5, 'score' => 2.0, 'inner' => []]]);
        $data = $this->stored('plexus_thread_entries', $entry->getKey(), 'data');
        $this->assertSame(5, $data->run);
        $this->assertSame(2.0, $data->score);
        $this->assertSame([], $data->inner);
        $this->assertTrue(is_int($entry->fresh()->data['run']));
        $this->assertTrue(is_float($entry->fresh()->data['score']));

        $bare = $this->app->make(Plexus::class)->entry($thread, 'note');
        $this->assertNull($this->raw('plexus_thread_entries', $bare->getKey(), 'data'));

        // A host that writes an empty data: stored as an empty object, read back as [].
        $written = ThreadEntry::create(['thread_id' => $thread->getKey(), 'kind' => 'note', 'data' => []]);
        $this->assertInstanceOf(\stdClass::class, $this->stored('plexus_thread_entries', $written->getKey(), 'data'));
        $this->assertSame([], $written->fresh()->data);
    }

    public function test_a_queued_run_plays_the_input_as_it_was_given_as_a_direct_run_does()
    {
        Queue::fake();
        $flow = $this->flow();
        $version = $this->routing($flow);
        $flow->update(['active_version_id' => $version->getKey()]);
        $plexus = $this->app->make(Plexus::class);
        $port = fn (Run $run) => $run->fresh()->output['route'][1]['port'];
        $queued = function (array $input) use ($plexus, $flow) {
            $run = $plexus->queue($flow->slug, $input);
            $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);

            return $run;
        };

        $directFloat = $this->play($version, ['n' => 1.0]);
        $directInt = $this->play($version, ['n' => 1]);
        $queuedFloat = $queued(['n' => 1.0]);
        $queuedInt = $queued(['n' => 1]);

        $this->assertSame('else', $port($directFloat));
        $this->assertSame('else', $port($queuedFloat), 'A queued run reads back the float it was given, as a direct run has it.');
        $this->assertSame('one', $port($directInt));
        $this->assertSame('one', $port($queuedInt));
        $this->assertSame(1.0, $this->stored('plexus_runs', $queuedFloat->getKey(), 'input')->n);
        $this->assertSame(1, $this->stored('plexus_runs', $queuedInt->getKey(), 'input')->n);

        // The ending a queued run writes through Run::close() keeps its floats and its empty objects.
        $emitting = $this->version([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'emit', 'type' => 'emits'],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'emit']]);
        $emitting->flow->update(['active_version_id' => $emitting->getKey()]);
        $run = $plexus->queue($emitting->flow->slug, ['text' => 'Hi']);
        $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);

        $this->assertSame('done', $run->fresh()->status);
        $output = $this->stored('plexus_runs', $run->getKey(), 'output');
        $this->assertSame(2.0, $output->score);
        $this->assertInstanceOf(\stdClass::class, $output->tool_calls[0]->arguments);

        $closed = $plexus->queue($emitting->flow->slug, []);
        $this->assertTrue($closed->close(['status' => 'done', 'output' => []], 'queued'));
        $this->assertInstanceOf(\stdClass::class, $this->stored('plexus_runs', $closed->getKey(), 'output'));
        $this->assertInstanceOf(\stdClass::class, $this->stored('plexus_runs', $closed->getKey(), 'input'));
        $this->assertSame([], $closed->fresh()->output);
    }

    public function test_a_skills_tools_stay_a_list()
    {
        $skill = Skill::create(['name' => 'draft', 'description' => 'D.', 'instructions' => 'I.', 'tools' => []]);
        $this->assertSame([], json_decode($this->raw('plexus_skills', $skill->getKey(), 'tools'), false));

        $two = Skill::create(['name' => 'refund', 'description' => 'D.', 'instructions' => 'I.', 'tools' => ['lookup', 'refund']]);
        $this->assertSame(['lookup', 'refund'], json_decode($this->raw('plexus_skills', $two->getKey(), 'tools'), false));

        $this->assertSame([], $this->updatesOf($this->statementsOf(fn () => $skill->fresh()->update(['tools' => []])), 'plexus_skills'));
        $this->assertSame([], $this->updatesOf($this->statementsOf(fn () => $two->fresh()->update(['tools' => ['lookup', 'refund']])), 'plexus_skills'));
        // Positive control: the helper counts a real update of the table on this grammar.
        $this->assertCount(1, $this->updatesOf($this->statementsOf(fn () => $two->fresh()->update(['tools' => ['lookup']])), 'plexus_skills'));
    }

    public function test_redacted_steps_keep_the_same_maps()
    {
        config(['plexus.redact_steps' => true]);

        // Only a step's input is redacted; outputs, the run's columns and messages are not, so one output assertion is a repeat of test 3.
        $run = $this->playedAnswer();
        $this->assertSame('done', $run->status);
        $this->assertAnswerKept($this->step($run, 'help', 'output'));
        $this->assertInstanceOf(\stdClass::class, $this->step($run, 'help', 'input'));

        $called = $this->play($this->calling(), ['text' => 'Hi']);
        $this->assertSame('done', $called->status);
        $input = $this->step($called, 'call', 'input');
        $this->assertInstanceOf(\stdClass::class, $input);
        $this->assertInstanceOf(\stdClass::class, $input->arguments);

        $routed = $this->play($this->routing(), ['n' => 1.0]);
        $values = $this->step($routed, 'route', 'input');
        $this->assertInstanceOf(\stdClass::class, $values);
        $this->assertSame(1.0, ((array) $values->values)['input.n']);
    }

    public function test_a_row_of_an_earlier_release_reads_as_it_did_and_is_not_rewritten()
    {
        $run = $this->playedAnswer();
        $thread = Thread::find($run->thread_id);
        $thread->update(['meta' => []]);
        $entry = ThreadEntry::create(['thread_id' => $thread->getKey(), 'kind' => 'note', 'data' => ['run' => 5, 'score' => 2.0]]);
        $message = Message::where('role', 'assistant')->sole();
        $step = Step::where('run_id', $run->getKey())->where('node_id', 'help')->sole();

        $this->assertSame(['output'], $this->writeAsEarlier('plexus_runs', $run->getKey(), ['input', 'output']));
        $this->assertSame(['output'], $this->writeAsEarlier('plexus_steps', $step->getKey(), ['output']));
        $this->assertSame(['tool_calls'], $this->writeAsEarlier('plexus_messages', $message->getKey(), ['tool_calls']));
        $this->assertSame(['data'], $this->writeAsEarlier('plexus_thread_entries', $entry->getKey(), ['data']));
        $this->assertSame(['meta'], $this->writeAsEarlier('plexus_threads', $thread->getKey(), ['meta']));

        $read = Run::find($run->getKey());
        $this->assertSame([], $read->output['tool_calls'][0]['arguments']);
        $this->assertSame(10, $read->output['tool_calls'][1]['arguments']['amount']);
        $this->assertSame(1, $read->output['structured']['score']);
        $this->assertSame(10, $step->fresh()->output['tool_calls'][1]['arguments']['amount']);
        $this->assertSame(10, $message->fresh()->tool_calls[1]['arguments']['amount']);
        $this->assertSame(2, $entry->fresh()->data['score']);
        $this->assertSame([], $thread->fresh()->meta);

        $sent = $this->statementsOf(function () use ($run, $thread, $step, $message, $entry) {
            $this->assertSame([['role' => 'user', 'text' => 'Hi'], ['role' => 'assistant', 'text' => 'Done.']], History::thread($thread));
            foreach ([Run::find($run->getKey()), $step->fresh(), $message->fresh(), $thread->fresh(), $entry->fresh()] as $model) {
                $model->save();
            }
        });
        $this->assertSame([], $this->updatesOf($sent, 'plexus_runs', 'plexus_steps', 'plexus_messages', 'plexus_threads', 'plexus_thread_entries'));
        // Positive control: one real update of each table watched is counted.
        $tables = ['plexus_runs' => Run::find($run->getKey()), 'plexus_steps' => $step->fresh(), 'plexus_messages' => $message->fresh(), 'plexus_threads' => $thread->fresh(), 'plexus_thread_entries' => $entry->fresh()];
        foreach ($tables as $table => $model) {
            $changed = match ($table) {
                'plexus_runs' => ['status' => 'failed'],
                'plexus_steps' => ['port' => 'other'],
                'plexus_messages' => ['text' => 'Changed.'],
                'plexus_threads' => ['thread_key' => 'changed'],
                'plexus_thread_entries' => ['kind' => 'changed'],
            };
            $this->assertCount(1, $this->updatesOf($this->statementsOf(fn () => $model->update($changed)), 'plexus_runs', 'plexus_steps', 'plexus_messages', 'plexus_threads', 'plexus_thread_entries'), $table);
        }
    }

    public function test_the_json_path_filters_of_a_host_find_the_same_runs_over_rows_of_both_forms()
    {
        $version = $this->asking();
        $make = fn (array $input, ?array $output = null) => Run::create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual', 'status' => 'done',
            'input' => $input, 'output' => $output, 'started_at' => now(),
        ]);
        $braces = $make([]);
        $brackets = $make([]);
        $draft = $make(['kind' => 'draft_request']);
        $withheld = $make(['kind' => 'ask'], ['kind' => 'withheld']);

        $this->assertInstanceOf(\stdClass::class, $this->stored('plexus_runs', $braces->getKey(), 'input'));
        $this->assertSame(['input'], $this->writeAsEarlier('plexus_runs', $brackets->getKey(), ['input']));
        $this->assertSame([], $this->stored('plexus_runs', $brackets->getKey(), 'input'));

        $ids = fn ($query) => $query->orderBy('id')->pluck('id')->all();
        $this->assertSame([$braces->getKey(), $brackets->getKey()], $ids(Run::whereNull('input->kind')));
        $this->assertSame([$withheld->getKey()], $ids(Run::where('input->kind', '!=', 'draft_request')));
        $this->assertSame([$withheld->getKey()], $ids(Run::where('output->kind', 'withheld')));
        $this->assertSame([$draft->getKey()], $ids(Run::where('input->kind', 'draft_request')));
    }
}
