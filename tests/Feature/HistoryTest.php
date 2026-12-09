<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\History;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class HistoryTest extends TestCase
{
    use RefreshDatabase;

    private Version $version;

    private Thread $thread;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->thread = Thread::create(['flow_id' => $this->version->flow_id]);
    }

    private function run_(?Thread $thread = null): Run
    {
        return Run::create([
            'flow_id' => $this->version->flow_id,
            'version_id' => $this->version->getKey(),
            'thread_id' => ($thread ?? $this->thread)->getKey(),
            'triggered_by' => 'chat',
            'status' => 'done',
            'input' => [],
            'started_at' => now(),
        ]);
    }

    /** A step of the run, of the node and type, whose output holds these calls or is this value as it is. */
    private function step(Run $run, array $output, string $node = 'answer', string $type = 'agent'): Step
    {
        return $run->steps()->create([
            'sequence' => $run->steps()->count() + 1, 'node_id' => $node, 'type' => $type, 'output' => $output, 'started_at' => now(),
        ]);
    }

    private static function load(string $name, ?string $result = null): array
    {
        return ['name' => FlowAgent::loader(), 'arguments' => ['name' => $name], 'result' => $result ?? "Loaded the skill \"{$name}\"."];
    }

    private function turn(Run $run, string $user = 'Hi.', string $assistant = 'Hello.'): void
    {
        $this->thread->messages()->create(['run_id' => $run->getKey(), 'role' => 'user', 'text' => $user]);
        $this->thread->messages()->create(['run_id' => $run->getKey(), 'role' => 'assistant', 'text' => $assistant]);
    }

    /** The context of a node asking, in a version that holds these skills (raw, as the database does). */
    private function asking(?string $nodeId, mixed $skills = ['draft-message' => ['description' => 'd', 'instructions' => 'i', 'tools' => []]]): RunContext
    {
        $version = new Version;
        $version->setRawAttributes(['skills' => $skills === null ? null : json_encode($skills)]);
        $context = new RunContext(['text' => 'hi']);
        $context->version = $version;
        $context->nodeId = $nodeId;

        return $context;
    }

    /** Two remembered turns, the first of which loaded draft-message in the node answer. */
    private function twoTurns(): Run
    {
        $first = $this->run_();
        $this->step($first, ['text' => 'Hello.', 'tool_calls' => [self::load('draft-message')]]);
        $this->turn($first);
        $this->turn($this->run_(), 'Again.', 'Hello again.');

        return $first;
    }

    private function stepQueries(callable $read): int
    {
        $connection = Thread::query()->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $read();
        $count = count(array_filter($connection->getQueryLog(), fn (array $query) => str_contains($query['query'], 'plexus_steps')));
        $connection->disableQueryLog();

        return $count;
    }

    public function test_an_assistant_message_of_a_run_that_loaded_a_skill_says_so()
    {
        $first = $this->twoTurns();

        $messages = History::thread($this->thread, $this->asking('answer'));

        $this->assertSame(['user', 'assistant', 'user', 'assistant'], array_column($messages, 'role'));
        $this->assertSame(['draft-message'], $messages[1]['loaded']);
        foreach ([0, 2, 3] as $at) {
            $this->assertSame(['role', 'text'], array_keys($messages[$at]));
        }
        $this->assertSame([$first->getKey() => ['draft-message']], History::loaded($this->thread, $this->asking('answer')));
    }

    public function test_without_a_node_a_skill_to_give_or_a_context_the_messages_are_as_they_were_and_no_step_is_read()
    {
        $this->twoTurns();
        $plain = [['role' => 'user', 'text' => 'Hi.'], ['role' => 'assistant', 'text' => 'Hello.'], ['role' => 'user', 'text' => 'Again.'], ['role' => 'assistant', 'text' => 'Hello again.']];

        foreach ([null, $this->asking(null), $this->asking('answer', []), $this->asking('answer', null)] as $context) {
            $queries = $this->stepQueries(function () use ($context, $plain) {
                $this->assertSame($plain, History::thread($this->thread, $context));
                $this->assertSame([], $context === null ? [] : History::loaded($this->thread, $context));
            });
            $this->assertSame(0, $queries);
        }
    }

    public function test_it_reads_the_steps_in_one_query()
    {
        $this->twoTurns();

        $this->assertSame(1, $this->stepQueries(fn () => History::thread($this->thread, $this->asking('answer'))));
    }

    public function test_another_node_or_a_step_that_is_not_an_agents_gives_nothing()
    {
        $this->twoTurns();
        $this->assertSame([], History::loaded($this->thread, $this->asking('other')));

        $thread = Thread::create(['flow_id' => $this->version->flow_id]);
        $run = $this->run_($thread);
        $this->step($run, ['tool_calls' => [self::load('draft-message')]], 'answer', 'tool');
        $this->assertSame([], History::loaded($thread, $this->asking('answer')));
    }

    public function test_what_is_stored_oddly_or_did_not_load_gives_nothing_and_nothing_throws()
    {
        $failed = $this->run_();
        $this->step($failed, ['tool_calls' => [self::load('draft-message', 'Skill [draft-message] does not exist.')]]);
        $this->turn($failed);
        foreach ([null, 'text', ['tool_calls' => 'a call']] as $output) {
            $run = $this->run_();
            Step::query()->insert(['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'answer', 'type' => 'agent', 'output' => json_encode($output), 'started_at' => now()]);
            $this->turn($run);
        }
        // A message of no run.
        $this->thread->messages()->create(['run_id' => null, 'role' => 'assistant', 'text' => 'Lost.']);

        $messages = History::thread($this->thread, $this->asking('answer'));

        $this->assertCount(9, $messages);
        foreach ($messages as $message) {
            $this->assertSame(['role', 'text'], array_keys($message));
        }
        $this->assertSame([], History::loaded($this->thread, $this->asking('answer')));
    }

    public function test_a_node_visited_twice_in_a_run_names_each_skill_once_in_the_order_first_loaded()
    {
        $run = $this->run_();
        $this->step($run, ['tool_calls' => [self::load('a'), self::load('b')]]);
        $this->step($run, ['tool_calls' => [self::load('a')]], 'check', 'judge');
        $this->step($run, ['tool_calls' => [self::load('a'), self::load('c')]]);
        $this->turn($run);

        $context = $this->asking('answer', ['a' => [], 'b' => [], 'c' => []]);

        $this->assertSame([$run->getKey() => ['a', 'b', 'c']], History::loaded($this->thread, $context));
    }

    public function test_a_run_of_another_thread_is_not_given()
    {
        $this->twoTurns();
        $other = Thread::create(['flow_id' => $this->version->flow_id]);
        $run = $this->run_($other);
        $this->step($run, ['tool_calls' => [self::load('old-pricing')]]);

        $this->assertSame(['draft-message'], array_values(History::loaded($this->thread, $this->asking('answer')))[0]);
        $this->assertCount(1, History::loaded($this->thread, $this->asking('answer')));
    }

    public function test_a_message_never_gains_an_empty_loaded()
    {
        $run = $this->run_();
        $this->step($run, ['text' => 'No load.', 'tool_calls' => []]);
        $this->turn($run);

        $messages = History::thread($this->thread, $this->asking('answer'));

        $this->assertSame(['role', 'text'], array_keys($messages[1]));
    }
}
