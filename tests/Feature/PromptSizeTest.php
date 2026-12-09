<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PromptSizeTest extends TestCase
{
    use RefreshDatabase;

    private const DOCUMENT = 'We build agent flows for Laravel, and we answer every message within a working day.';

    private const COPY = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => []];

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
    }

    private function fake(AgentResult ...$results): FakeCaller
    {
        $fake = new FakeCaller(...$results);
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    private function answer(string $text = 'ok', array $toolCalls = []): AgentResult
    {
        return new AgentResult($text, null, $toolCalls, 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    /** A run of a trigger, the agent `ask` with the knowledge base `faq` of one document, and an output. */
    private function playWithKnowledge(string $input = 'How long?'): Run
    {
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'Answer.', 'knowledge' => ['faq']]],
                ['id' => 'done', 'type' => 'output', 'config' => ['text' => '{{ nodes.ask.text }}']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask'], ['from' => 'ask', 'port' => 'out', 'to' => 'done']],
        ], $this->registry);
        $knowledge = ['faq' => ['documents' => [['name' => 'A.txt', 'text' => self::DOCUMENT]]]];
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, $knowledge);

        return $this->app->make(Interpreter::class)->run($version, ['text' => $input]);
    }

    /** What the agent of playWithKnowledge() sends for the given input: its instructions with the document, and the prompt. */
    private function knowledgeBytes(string $input = 'How long?'): int
    {
        return strlen("Answer.\n\n=== A.txt ===\n".self::DOCUMENT) + strlen($input);
    }

    /** A flow file of a chat trigger, the agent `answer` on the thread's history and an output, with the skill when asked. */
    private function chatFile(bool $skill = false): array
    {
        $answer = ['instructions' => 'Be brief.'] + ($skill ? ['skills' => ['draft-message'], 'max_steps' => 2] : []);

        return [
            'plexus' => 1,
            'flow' => ['slug' => 'kept', 'name' => 'Kept'],
            'version' => [
                'graph' => ['schema' => 1, 'nodes' => [
                    ['id' => 'start', 'type' => 'trigger.chat'],
                    ['id' => 'answer', 'type' => 'agent', 'config' => $answer],
                    ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'Dear Ann.']],
                ], 'edges' => [
                    ['from' => 'start', 'port' => 'out', 'to' => 'answer'],
                    ['from' => 'answer', 'port' => 'out', 'to' => 'done'],
                ]],
            ] + ($skill ? ['skills' => ['draft-message' => self::COPY]] : []),
        ];
    }

    // Fails without: 'max_prompt_bytes' => 1048576, (config/plexus.php)
    public function test_the_cap_is_one_mebibyte_by_default()
    {
        $this->assertSame(1048576, config('plexus.max_prompt_bytes'));
    }

    // Fails without: throw new AgentFailed("What the model would be sent is ...", null, 'size'); (CallsTheModel::callModel)
    public function test_instructions_with_knowledge_over_the_cap_fail_the_step_and_the_run_with_size_and_call_no_model()
    {
        config(['plexus.max_prompt_bytes' => 50]);
        $fake = $this->fake($this->answer());
        $bytes = $this->knowledgeBytes();

        $run = $this->playWithKnowledge();

        $this->assertSame([], $fake->specs, 'The model was not called.');
        $this->assertSame(['failed', 'size'], [$run->status, $run->failure]);
        $sentence = "What the model would be sent is {$bytes} bytes, more than plexus.max_prompt_bytes (50) allows.";
        $this->assertSame(AgentFailed::class.': '.$sentence, $run->error);
        $this->assertNull($run->cost_usd);

        $step = $run->steps()->where('node_id', 'ask')->sole();
        $this->assertSame(['size', AgentFailed::class.': '.$sentence], [$step->failure, $step->error]);
        $this->assertSame([null, null, 0, 0, 0, 0, null], [
            $step->provider, $step->model, $step->input_tokens, $step->output_tokens,
            $step->cache_read_tokens, $step->cache_write_tokens, $step->cost_usd,
        ]);
    }

    // Fails without: throw new AgentFailed("What the model would be sent is ...", null, 'size'); (the call one byte over)
    public function test_at_the_cap_the_model_is_called_and_one_byte_over_it_is_not()
    {
        $bytes = $this->knowledgeBytes();
        $fake = $this->fake($this->answer());

        config(['plexus.max_prompt_bytes' => $bytes]);
        $this->assertSame('done', $this->playWithKnowledge()->status);
        $this->assertCount(1, $fake->specs);

        config(['plexus.max_prompt_bytes' => $bytes - 1]);
        $this->assertSame('size', $this->playWithKnowledge()->failure);
        $this->assertCount(1, $fake->specs, 'One byte over, the model was not called.');
    }

    // Fails without: $cap !== null && (CallsTheModel::callModel)
    public function test_with_the_cap_null_a_call_larger_than_the_default_is_made()
    {
        config(['plexus.max_prompt_bytes' => null]);
        $fake = $this->fake($this->answer());
        $input = str_repeat('a', 1048577);

        $run = $this->playWithKnowledge($input);

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertCount(1, $fake->specs);
        $this->assertSame($input, $fake->specs[0]->prompt);
    }

    public static function notACap(): array
    {
        return ['false' => [false], 'an empty string' => [''], 'zero' => [0], 'a negative number' => [-5], 'a word' => ['abc'], 'a float with a fraction' => [1024.5], 'NAN' => [NAN]];
    }

    // Fails without: return is_int($value) && $value > 0 ? $value : null; (PositiveInt::of, as CallsTheModel::promptCap calls it)
    #[DataProvider('notACap')]
    public function test_a_cap_that_is_not_a_whole_number_above_zero_is_no_cap(mixed $max)
    {
        config(['plexus.max_prompt_bytes' => $max]);
        $fake = $this->fake($this->answer());
        $input = str_repeat('a', 1048577);

        $run = $this->playWithKnowledge($input);

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertCount(1, $fake->specs);
    }

    // Fails without: the whole float a cap may be (PositiveInt::of, as CallsTheModel::promptCap calls it)
    public function test_a_cap_given_as_a_whole_float_is_that_cap()
    {
        config(['plexus.max_prompt_bytes' => 1048576.0]);
        $fake = $this->fake($this->answer());

        $run = $this->playWithKnowledge(str_repeat('a', 1048577));

        $this->assertSame('size', $run->failure);
        $this->assertStringContainsString('more than plexus.max_prompt_bytes (1048576) allows.', $run->error);
        $this->assertSame([], $fake->specs);
    }

    // Fails without: the spaces around digits a cap may have (PositiveInt::of, as CallsTheModel::promptCap calls it)
    public function test_a_cap_given_as_digits_with_spaces_is_that_cap()
    {
        config(['plexus.max_prompt_bytes' => ' 2048 ']);
        $this->fake($this->answer());
        $over = str_repeat('a', 2049 - $this->knowledgeBytes(''));

        $this->assertSame('done', $this->playWithKnowledge(substr($over, 1))->status);
        $run = $this->playWithKnowledge($over);
        $this->assertSame('size', $run->failure);
        $this->assertStringEndsWith('(2048) allows.', $run->error);
    }

    // Fails without: $value = (int) $value; for a string of digits (PositiveInt::of, as CallsTheModel::promptCap calls it)
    public function test_a_cap_given_as_a_string_of_digits_is_that_cap()
    {
        config(['plexus.max_prompt_bytes' => '2048']);
        $fake = $this->fake($this->answer());
        // With the instructions and the document, this prompt makes 2049 bytes; one shorter, 2048.
        $over = str_repeat('a', 2049 - $this->knowledgeBytes(''));

        $this->assertSame('done', $this->playWithKnowledge(substr($over, 1))->status);
        $run = $this->playWithKnowledge($over);
        $this->assertSame('size', $run->failure);
        $this->assertStringEndsWith('What the model would be sent is 2049 bytes, more than plexus.max_prompt_bytes (2048) allows.', $run->error);
        $this->assertCount(1, $fake->specs);
    }

    // Fails without: $bytes += is_scalar($text) ? strlen((string) $text) : 0; (CallsTheModel::promptBytes)
    public function test_the_threads_history_counts()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->chatFile());
        $thread = $plexus->thread('kept');
        $fake = $this->fake($this->answer('Dear Ann.'), $this->answer('Dear Bob.'));
        $plexus->run('kept', ['text' => 'Write to Ann.'], $thread, $version);
        // The instructions, the two messages of the first turn, and the prompt.
        $bytes = strlen('Be brief.') + strlen('Write to Ann.') + strlen('Dear Ann.') + strlen('And to Bob?');

        config(['plexus.max_prompt_bytes' => $bytes - 1]);
        $run = $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version);
        $this->assertSame('size', $run->failure);
        $this->assertStringContainsString("is {$bytes} bytes", $run->error);
        $this->assertCount(1, $fake->specs);

        config(['plexus.max_prompt_bytes' => $bytes]);
        $this->assertSame('done', $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version)->status);
        $this->assertCount(2, $fake->specs);
    }

    // Fails without: $bytes += strlen($load['text']); (CallsTheModel::promptBytes)
    public function test_a_skill_loaded_on_an_earlier_turn_counts_as_the_agent_sends_it_again()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->chatFile(skill: true));
        $thread = $plexus->thread('kept');
        $load = ['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".'];
        $fake = $this->fake($this->answer('Dear Ann.', [$load]), $this->answer('Dear Bob.'));
        $plexus->run('kept', ['text' => 'Write to Ann.'], $thread, $version);
        // The instructions, the two messages of the first turn, the load the second is sent again, and the prompt.
        $sent = FlowAgent::loadText(['name' => 'draft-message'] + self::COPY);
        $this->assertStringContainsString('Write it short and kind.', $sent);
        $bytes = strlen('Be brief.') + strlen('Write to Ann.') + strlen('Dear Ann.') + strlen($sent) + strlen('And to Bob?');

        config(['plexus.max_prompt_bytes' => $bytes - 1]);
        $run = $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version);
        $this->assertSame('size', $run->failure);
        $this->assertStringContainsString("is {$bytes} bytes", $run->error);
        $this->assertCount(1, $fake->specs);

        config(['plexus.max_prompt_bytes' => $bytes]);
        $this->assertSame('done', $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version)->status);
        $this->assertCount(2, $fake->specs);
        $this->assertSame(['draft-message'], $fake->specs[1]->messages[1]['loaded']);
    }

    // Fails without: && ! $message instanceof \ArrayAccess, in if (! is_array($message) ...) { (CallsTheModel::promptBytes)
    public function test_a_message_a_history_builder_gives_as_an_array_object_counts_as_the_array_would_with_its_loads()
    {
        $this->registry->history('objects', fn () => [
            new \ArrayObject(['role' => 'user', 'text' => 'Write to Ann.']),
            new \ArrayObject(['role' => 'assistant', 'text' => 'Dear Ann.', 'loaded' => ['draft-message']]),
        ]);
        $file = $this->chatFile(skill: true);
        $file['version']['graph']['nodes'][1]['config']['history'] = 'objects';
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($file);
        $thread = $plexus->thread('kept');
        $fake = $this->fake($this->answer('Dear Bob.'));
        // The instructions, the two messages, the load the second is sent again, and the prompt.
        $sent = FlowAgent::loadText(['name' => 'draft-message'] + self::COPY);
        $bytes = strlen('Be brief.') + strlen('Write to Ann.') + strlen('Dear Ann.') + strlen($sent) + strlen('And to Bob?');

        config(['plexus.max_prompt_bytes' => $bytes - 1]);
        $run = $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version);
        $this->assertSame('size', $run->failure);
        $this->assertStringContainsString("is {$bytes} bytes", $run->error);
        $this->assertCount(0, $fake->specs);

        config(['plexus.max_prompt_bytes' => $bytes]);
        $this->assertSame('done', $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version)->status);
        $this->assertCount(1, $fake->specs);
    }

    public static function malformed(): array
    {
        return [
            'neither an array nor ArrayAccess' => [(object) ['role' => 'user', 'text' => 'Hi.']],
            'with no text' => [['role' => 'user']],
            'with a text that is not a string' => [['role' => 'user', 'text' => ['Hi.']]],
            'with no role' => [['text' => 'Hi.']],
        ];
    }

    // Fails without: if (! is_array($message) && ! $message instanceof \ArrayAccess) {, ?? '', is_scalar($text) ? and ($message['role'] ?? null), one for each case (CallsTheModel::promptBytes)
    #[DataProvider('malformed')]
    public function test_a_message_the_caller_cannot_send_fails_the_call_as_it_does_with_no_cap(mixed $message)
    {
        // The container's own caller, the real one, which turns what the SDK throws into an error finish.
        $this->registry->history('odd', fn () => [$message]);
        $file = $this->chatFile();
        $file['version']['graph']['nodes'][1]['config']['history'] = 'odd';
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($file);
        $thread = $plexus->thread('kept');

        config(['plexus.max_prompt_bytes' => null]);
        $uncapped = $plexus->run('kept', ['text' => 'Write to Ann.'], $thread, $version);
        config(['plexus.max_prompt_bytes' => 1048576]);
        $capped = $plexus->run('kept', ['text' => 'Write to Ann.'], $thread, $version);

        $this->assertSame(['failed', 'provider'], [$uncapped->status, $uncapped->failure], (string) $uncapped->error);
        $this->assertSame([$uncapped->failure, $uncapped->error], [$capped->failure, $capped->error]);
    }

    // Fails without: throw new AgentFailed("What the model would be sent is ...", null, 'size'); (the judge's call)
    public function test_a_judge_over_the_cap_fails_with_size_and_is_not_called()
    {
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'write', 'type' => 'agent', 'config' => ['instructions' => 'Answer.']],
                ['id' => 'check', 'type' => 'judge', 'config' => ['rubric' => 'The reply is short.', 'knowledge' => ['faq']]],
                ['id' => 'done', 'type' => 'output', 'config' => ['text' => '{{ nodes.write.text }}']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'write'],
                ['from' => 'write', 'port' => 'out', 'to' => 'check'],
                ['from' => 'check', 'port' => 'pass', 'to' => 'done'],
                ['from' => 'check', 'port' => 'fail', 'to' => 'done'],
            ],
        ], $this->registry);
        $knowledge = ['faq' => ['documents' => [['name' => 'A.txt', 'text' => str_repeat('A long document. ', 20)]]]];
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, $knowledge);
        config(['plexus.max_prompt_bytes' => 200]);
        $fake = $this->fake($this->answer('Short.'), new AgentResult('', ['verdict' => 'pass', 'reason' => 'short'], [], 'stop', new Usage('anthropic', 'm1', 7, 3)));

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'How long?'], null, 'chat');

        $this->assertCount(1, $fake->specs, 'The agent was called, the judge was not.');
        $this->assertSame(['failed', 'size'], [$run->status, $run->failure]);
        $this->assertSame('size', $run->steps()->where('node_id', 'check')->sole()->failure);
    }

    // Fails without: throw new AgentFailed("What the model would be sent is ...", null, 'size'); (the classifier's call)
    public function test_a_classify_node_over_the_cap_fails_its_step_and_the_run_with_size_and_is_not_called()
    {
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'sort', 'type' => 'classify', 'config' => [
                    'classes' => ['language' => ['labels' => ['en' => 'English.', 'other' => 'Any other language.']]],
                    'route' => 'language',
                ]],
                ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'Sorted.']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'sort'],
                ['from' => 'sort', 'port' => 'en', 'to' => 'done'],
                ['from' => 'sort', 'port' => 'other', 'to' => 'done'],
            ],
        ], $this->registry);
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph);
        config(['plexus.max_prompt_bytes' => 10]);
        $fake = $this->fake(new AgentResult('', ['language' => 'en', 'reason' => 'English words'], [], 'stop', new Usage('anthropic', 'm1', 7, 3)));

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'Hello']);

        $this->assertSame([], $fake->specs, 'The classifier was not called.');
        $this->assertSame(['failed', 'size'], [$run->status, $run->failure]);
        $step = $run->steps()->where('node_id', 'sort')->sole();
        $this->assertSame('size', $step->failure);
        $this->assertStringStartsWith(AgentFailed::class.': What the model would be sent is ', $step->error);
        $this->assertSame([null, 0, 0, null], [$step->model, $step->input_tokens, $step->output_tokens, $step->cost_usd]);
    }
}
