<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Responses\Data\ToolCall as ModelsCall;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\ToolLimit;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\LoopingFlow;
use NeuroMomentum\Plexus\Tests\Support\OneCase;
use NeuroMomentum\Plexus\Tests\Support\ToolFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\Support\WithoutToolTablesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\LimitedTool;
use NeuroMomentum\Plexus\Tools\ToolCalls;
use NeuroMomentum\Plexus\Tools\ToolLimits;

class LimitedToolTest extends TestCase
{
    use LoopingFlow;
    use OneCase;
    use RefreshDatabase;
    use ToolFlow;
    use WaitingFlow;
    use WithoutToolTablesMigration;

    private const PAST_TWO = 'The tool send may be called at most 2 times in a run, and this run has called it 2 times. '
        .'The page Tools sets the limit.';

    private const UNREAD = 'The limits of the tool send could not be read, so it was not called. The error is in the application\'s log.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.providers.anthropic.key' => null]);
        $this->sends();
    }

    /** An agent step that may call `send`, its model answering with $calls calls of it and then a text. */
    private function agentStep(int $calls): array
    {
        $asked = fn (int $n) => new ModelsCall("call_{$n}", 'send_message', ['to' => "No. {$n}"]);
        FlowAgent::fake([...array_map($asked, range(1, $calls)), 'Done.']);

        return ['agent', [
            'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'instructions' => 'Write to them.',
            'prompt' => '{{ input.text }}', 'tools' => ['send'], 'max_steps' => $calls + 1,
        ]];
    }

    // Fails without: the call past the limit answered with a sentence, so that the agent goes on
    public function test_an_agents_call_past_the_limit_is_not_made_and_the_agent_goes_on(): void
    {
        $this->limit(['most_calls' => 2]);

        $run = $this->playTools($this->toolFlow(['write' => $this->agentStep(3)]));

        $this->assertSame(['done', 'Done.'], [$run->status, $run->output['text']]);
        $this->assertSame([['to' => 'No. 1'], ['to' => 'No. 2']], $this->sent);
        $this->assertSame([[null, false], [null, false], ['limit', false]], $this->written());
        $told = 'Not called: this tool may be called at most 2 times in a run, and the limit is reached. Go on without it.';
        $calls = $run->steps()->where('node_id', 'write')->sole()->output['tool_calls'];
        $this->assertSame($told, end($calls)['result']);
        $first = ToolCall::query()->orderBy('id')->firstOrFail();
        $this->assertSame([['to' => 'No. 1'], 'Sent.', 1], [$first->arguments, $first->result, $first->position]);
    }

    // Fails without: CallRefused, whose sentence alone is the step's error and which no other try follows
    public function test_a_tool_step_past_the_limit_fails_with_the_sentence_and_is_not_tried_again(): void
    {
        $this->limit(['most_calls' => 2]);
        $again = self::sendStep(['try_again' => 2]);

        $run = $this->playTools($this->toolFlow(['one' => $again, 'two' => $again, 'three' => $again]));

        $this->assertSame(['failed', self::PAST_TWO], [$run->status, $run->error]);
        $this->assertSame(self::PAST_TWO, $run->steps()->where('node_id', 'three')->sole()->error);
        $this->assertCount(2, $this->sent);
        $last = ToolCall::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['limit', null, null], [$last->refused, $last->arguments, $last->result]);
    }

    // Fails without: the sentence in the singular, and the error port open to a call refused for the limit
    public function test_a_tool_step_past_a_limit_of_one_leaves_by_its_error_port(): void
    {
        $this->limit(['most_calls' => 1]);
        $says = fn (array $config, RunContext $context) => new Outcome('out', ['text' => $context->get('nodes.two.error')]);
        $this->app->make(Registry::class)->node(new ClosureNode('says', $says));
        $steps = [
            'one' => self::sendStep(),
            'two' => self::sendStep(['on_failure' => 'error']),
            'after' => ['says'],
        ];

        $run = $this->playTools($this->toolFlow($steps, more: [['from' => 'two', 'port' => 'error', 'to' => 'after']]));

        $sentence = 'The tool send may be called at most 1 time in a run, and this run has called it. The page Tools sets the limit.';
        $this->assertSame(['done', $sentence], [$run->status, $run->output['text']]);
    }

    // Fails without: calls that failed counted, as another try of the step makes them
    public function test_another_try_of_a_step_counts_its_calls(): void
    {
        $this->limit(['most_calls' => 2]);
        $this->sends(fn () => throw new \RuntimeException('No line.'));

        $run = $this->playTools($this->toolFlow(['one' => self::sendStep(['try_again' => 3])]));

        $this->assertSame(['failed', self::PAST_TWO], [$run->status, $run->error]);
        $this->assertSame([[null, true], [null, true], ['limit', false]], $this->written());
    }

    // Fails without: the count of the run, over each visit of a step in a loop
    public function test_the_items_of_a_loop_share_the_limit(): void
    {
        $this->limit(['most_calls' => 2]);
        $sends = function (array $config, RunContext $context): Outcome {
            $this->send($context);

            return self::tells($config, $context);
        };

        $run = $this->over(3, $this->looping(['tell' => $sends]));

        $this->assertSame(['failed', self::PAST_TWO, 2], [$run->status, $run->error, count($this->sent)]);
    }

    // Fails without: the count of the whole run, which a run that goes on after its failure takes with it
    public function test_a_run_that_goes_on_keeps_its_count_and_reads_the_limit_anew(): void
    {
        $this->limit(['most_calls' => 1]);
        $run = $this->playTools($this->toolFlow(['one' => self::sendStep(), 'two' => self::sendStep(), 'three' => self::sendStep()]));
        $this->assertSame('failed', $run->status);

        $this->limit(['most_calls' => 2]);
        $this->app->forgetInstance(ToolCalls::class);
        $halt = Halt::query()->where('run_id', $run->getKey())->firstOrFail();
        $run->update(['status' => 'running']);
        $this->app->make(Interpreter::class)->goOn($run, $halt, null, null, false);

        $this->assertSame(['failed', self::PAST_TWO], [$run->fresh()->status, $run->fresh()->error]);
        $this->assertCount(2, $this->sent);
    }

    // Fails without: the open step told to the calls when a run goes on after its wait
    public function test_a_node_that_went_on_after_its_wait_calls_for_its_own_step(): void
    {
        $this->waits();
        $this->app->make(Registry::class)->node(new class(fn ($context) => $this->send($context)) extends WaitingNode
        {
            public function __construct(private readonly \Closure $does) {}

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                ($this->does)($context);

                return parent::resume($config, $context, $answer);
            }
        });
        $run = $this->app->make(Plexus::class)->run('waits', ['text' => 'hi']);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);

        $this->app->make(Interpreter::class)->resume($this->claimedByHand($wait), $wait);

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame($run->steps()->where('node_id', 'pause')->value('id'), ToolCall::query()->sole()->step_id);
    }

    // Fails without: the text given in the tool's place while an evaluation plays, unless the tool is called in them
    public function test_an_evaluation_gives_the_text_set_in_the_place_of_a_tool_that_is_not_called_in_it(): void
    {
        $this->limit(['evaluated' => false, 'instead' => 'Not really sent.', 'call_usd' => 0.5]);
        $version = $this->toolFlow(['one' => self::sendStep()]);
        $this->only('messages', $this->endingAt('one'));
        $play = function () use ($version): Run {
            $this->app->make(Evaluator::class)->play($version->fresh());

            return Run::query()->latest('id')->firstOrFail();
        };

        $this->assertSame('Not really sent.', $play()->output['result']);
        $this->assertSame([[], [['evaluation', false]]], [$this->sent, $this->written()]);
        // The result stands in the tool step alone.
        $this->assertSame([null, null], [ToolCall::query()->sole()->result, ToolCall::query()->sole()->call_usd]);

        $this->limit(['evaluated' => true]);
        $this->assertSame('Sent.', $play()->output['result']);
        // Outside an evaluation the tool is called whatever is set.
        $this->limit(['evaluated' => false]);
        $this->assertSame('Sent.', $this->playTools($version)->output['result']);
    }

    /** From here the read of the limits throws, before a statement is sent: the table is there and cannot be read. */
    private function limitsCannotBeRead(): void
    {
        ToolLimit::query()->getConnection()->beforeExecuting(function (string $query): void {
            if (preg_match('/^select .* from [`"]plexus_tool_limits[`"]/i', $query) === 1) {
                throw new \RuntimeException('The limits are away.');
            }
        });
        $this->app->forgetInstance(ToolLimits::class);
    }

    // Fails without: the schema asked again where it answered no; a schema that could not be asked reads as "no table", and the tool would act
    public function test_a_tool_is_not_called_either_when_the_schema_cannot_say_whether_the_limits_are_there(): void
    {
        $this->limit(['most_calls' => 5]);
        Exceptions::fake();
        // Nothing remembers the table, and every statement that names it throws: the question of the schema too.
        Cache::forget('plexus:tool-limits-table');
        $this->app->forgetInstance(ToolLimit::MIGRATED);
        ToolLimit::query()->getConnection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'plexus_tool_limits')) {
                throw new \RuntimeException('The database is away.');
            }
        });
        $this->app->forgetInstance(ToolLimits::class);

        $run = $this->playTools($this->toolFlow(['one' => self::sendStep()]));

        $this->assertSame(['failed', self::UNREAD], [$run->status, $run->error]);
        $this->assertSame([[], [['unread', false]]], [$this->sent, $this->written()]);
    }

    // Fails without: the call refused while the limits cannot be read; the tool would act with no cap and no price
    public function test_a_tool_step_whose_limits_cannot_be_read_calls_nothing_and_fails_with_the_sentence(): void
    {
        $this->limit(['most_calls' => 5]);
        Exceptions::fake();
        $this->limitsCannotBeRead();

        $run = $this->playTools($this->toolFlow(['one' => self::sendStep(['try_again' => 2])]));

        $this->assertSame(['failed', self::UNREAD], [$run->status, $run->error]);
        $this->assertSame([], $this->sent);
        $this->assertSame([['unread', false]], $this->written());
        Exceptions::assertReported(fn (\RuntimeException $unread) => $unread->getMessage() === 'The limits are away.');
        // The call that was not made counts toward no limit.
        $this->assertSame(0, $this->app->make(ToolCalls::class)->made($run->steps()->where('node_id', 'one')->sole(), 'send'));
    }

    // Fails without: the agent told that the tool was not called, as it is told of a call past the limit
    public function test_an_agents_call_of_a_tool_whose_limits_cannot_be_read_is_not_made_and_the_agent_goes_on(): void
    {
        $this->limitsCannotBeRead();

        $run = $this->playTools($this->toolFlow(['write' => $this->agentStep(1)]));

        $this->assertSame(['done', 'Done.'], [$run->status, $run->output['text']]);
        $this->assertSame([], $this->sent);
        $this->assertSame([['unread', false]], $this->written());
        $calls = $run->steps()->where('node_id', 'write')->sole()->output['tool_calls'];
        $this->assertSame('Not called: the limits of this tool could not be read. Go on without it.', end($calls)['result']);
    }

    // Fails without: the refusal of a call whose limits are unread; a tool kept out of evaluations would be called in one
    public function test_an_evaluation_calls_no_tool_whose_limits_cannot_be_read(): void
    {
        $this->limit(['evaluated' => false, 'instead' => 'Not really sent.']);
        $version = $this->toolFlow(['one' => self::sendStep()]);
        $this->only('messages', $this->endingAt('one'));
        $this->limitsCannotBeRead();

        $this->app->make(Evaluator::class)->play($version->fresh());

        $run = Run::query()->latest('id')->firstOrFail();
        $this->assertSame(['failed', self::UNREAD], [$run->status, $run->error]);
        $this->assertSame([[], [['unread', false]]], [$this->sent, $this->written()]);
    }

    // Fails without: a row with its price for a tool that threw, and the tool's own error thrown on
    public function test_a_tool_that_throws_is_written_down_as_failed_with_its_price(): void
    {
        $this->limit(['call_usd' => 0.002]);
        $this->sends(fn () => throw new \RuntimeException('No line.'));

        $run = $this->playTools($this->toolFlow(['one' => self::sendStep()]));

        $this->assertSame('RuntimeException: No line.', $run->error);
        $call = ToolCall::query()->sole();
        $this->assertSame([true, '0.002000', null], [$call->failed, $call->call_usd, $call->refused]);
        $this->assertNotNull($call->duration_ms);
    }

    // Fails without: the wrapper handing on all the SDK asks a tool for
    public function test_the_wrapper_is_the_tool_to_whoever_asks_it(): void
    {
        $plain = new LookupTool;
        $strict = new #[Strict] class extends LookupTool {};
        $asking = new class extends LookupTool implements Approvable
        {
            use InteractsWithApprovals;
        };
        $both = new #[Strict] class extends LookupTool implements Approvable
        {
            use InteractsWithApprovals;
        };
        $nameless = new class implements Tool
        {
            public function description(): string
            {
                return 'Nothing.';
            }

            public function handle(Request $request): string
            {
                return '';
            }

            public function schema(JsonSchema $schema): array
            {
                return [];
            }
        };
        $types = new JsonSchemaTypeFactory;
        $seen = [];
        $this->app->make(Registry::class)->node(new ClosureNode('looks', function () use ($plain, $strict, $asking, $both, $nameless, $types, &$seen) {
            foreach ([$plain, $strict, $asking, $both, $nameless] as $tool) {
                $around = LimitedTool::around('lookup', $tool, true);
                $this->assertInstanceOf(LimitedTool::class, $around);
                $this->assertSame($tool, $around->inner());
                $this->assertSame(ToolNameResolver::resolve($tool), ToolNameResolver::resolve($around));
                $this->assertSame((string) $tool->description(), (string) $around->description());
                $this->assertEquals($tool->schema($types), $around->schema($types));
                $seen[] = [Strict::isAppliedTo($around), $around instanceof Approvable];
                if ($around instanceof Approvable) {
                    $this->assertSame($around, $around->requireApproval('Ask first.'));
                    $this->assertSame('Ask first.', $around->shouldRequestApproval(new Request([]))?->reason);
                    $this->assertSame($around, $around->withoutApproval());
                    $this->assertNull($around->shouldRequestApproval(new Request([])));
                }
            }

            return new Outcome('out', []);
        }));

        $this->assertNull($this->playTools($this->toolFlow(['one' => ['looks']]))->error);

        $this->assertSame([[false, false], [true, false], [false, true], [true, true], [false, false]], $seen);
        $this->assertSame($plain, LimitedTool::around('lookup', $plain, true));
    }

    // Fails without: a called run's calls counted to the called run, and its caller's step found again after it
    public function test_a_tool_that_plays_another_run_is_written_down_for_its_own_step(): void
    {
        $inner = $this->toolFlow(['inside' => self::sendStep()], 'inner');
        $this->app->make(Registry::class)->tool('asks', fn () => new class(fn () => $this->playTools($inner)) extends LookupTool
        {
            public function __construct(private readonly \Closure $plays) {}

            public function handle(Request $request): string
            {
                ($this->plays)();

                return 'Asked.';
            }
        });

        $run = $this->playTools($this->toolFlow(['one' => ['tool', ['tool' => 'asks', 'arguments' => ['q' => 'x']]], 'two' => self::sendStep()]));

        $calls = ToolCall::query()->orderBy('id')->get()->map(fn (ToolCall $call) => [$call->tool, $call->run_id === $run->getKey()]);
        $this->assertSame([['send', false], ['asks', true], ['send', true]], $calls->all());
        $this->assertNull($this->app->make(Playing::class)->run());
    }

    // Fails without: every path of a call open to a database without the tables
    public function test_with_no_tables_a_tool_step_and_an_agent_call_the_tool_as_before(): void
    {
        $steps = ['one' => self::sendStep(), 'write' => $this->agentStep(1)];

        $status = $this->withoutToolTablesMigration(fn () => $this->playTools($this->toolFlow($steps))->status);

        $this->assertSame(['done', 2], [$status, count($this->sent)]);
    }
}
