<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Tests\Support\SeesResponses;
use NeuroMomentum\Plexus\Tests\Support\ThroughTheBoxOnClaude;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;

/**
 * The six journeys of ThroughTheBox with Anthropic's HTTP faked: each request is held to what claude-haiku-5-5 takes, and
 * each reply begins with a thinking block, as that model's do. ThroughTheBoxClaudeLiveTest plays the same on the real Claude.
 */
class ThroughTheBoxClaudeTest extends TestCase
{
    use SeesResponses;
    use ThroughTheBoxOnClaude;

    private const USAGE = ['input_tokens' => 120, 'output_tokens' => 48];

    private ?ResponseSequence $replies = null;

    /** @var list<array> the content blocks of each reply queued, in order */
    private array $contents = [];

    protected function setUp(): void
    {
        parent::setUp();

        // A made value: nothing leaves the process, and the base test case forbids a request that is not faked.
        config(['ai.providers.anthropic.key' => 'test-key-not-real']);
        $this->seeResponses();
    }

    /** Queues the replies behind one sequence for Anthropic's host; a reply `refuse` is a refusal after those words. */
    protected function reach(array $replies): void
    {
        if ($this->replies === null) {
            $this->replies = Http::sequence();
            Http::fake(['api.anthropic.com/*' => $this->replies]);
        }

        foreach ($replies as $reply) {
            $number = count($this->contents) + 1;
            // The thinking's text is left out by default and its signature is long: longer than what is kept of a response.
            $content = [['type' => 'thinking', 'thinking' => '', 'signature' => str_repeat('Sig'.$number, 1500)]];
            $content[] = isset($reply['load'])
                ? ['type' => 'tool_use', 'id' => 'toolu_'.$number, 'name' => FlowAgent::loader(), 'input' => ['name' => $reply['load']]]
                : ['type' => 'text', 'text' => $reply['say'] ?? $reply['refuse']];
            $this->contents[] = $content;
            $this->replies->push([
                'id' => 'msg_'.$number,
                'type' => 'message',
                'role' => 'assistant',
                'model' => self::MODEL,
                'content' => $content,
                'stop_reason' => isset($reply['load']) ? 'tool_use' : (isset($reply['refuse']) ? 'refusal' : 'end_turn'),
                'stop_sequence' => null,
                'stop_details' => isset($reply['refuse']) ? ['type' => 'refusal', 'category' => 'general_harms', 'explanation' => null] : null,
                'usage' => self::USAGE + [
                    'cache_creation_input_tokens' => 0,
                    'cache_read_input_tokens' => 0,
                    'output_tokens_details' => ['thinking_tokens' => 30],
                    'service_tier' => 'standard',
                ],
            ]);
        }
    }

    protected function ended(string $journey, array $runs, bool $passed): void
    {
        if (! $passed) {
            return;
        }

        $requests = Http::recorded()->map(fn (array $pair) => $pair[0])->values()->all();
        $this->assertCount(self::REQUESTS[$journey], $requests);
        foreach ($requests as $request) {
            $this->assertTaken($request, loader: $journey === 'e');
        }

        foreach ($runs as $run) {
            $step = $this->agentStep($run);
            $this->assertSame([self::MODEL, 'anthropic'], [$step->model, $step->provider]);
            $turns = $step->output['turns'];
            $this->assertSame([self::USAGE['input_tokens'] * $turns, self::USAGE['output_tokens'] * $turns], [$step->input_tokens, $step->output_tokens]);
        }

        if ($journey === 'e') {
            $this->assertSame(['turn 1: 2 answers, 1 loads', 'turn 2: 1 answers, 0 loads'], $this->notes);
            $this->assertKeptSkill($requests);
        }
        if ($journey === 'f') {
            $this->assertStringContainsString(self::SKILL_TEXT, $this->sentBody($requests[0])['system'][0]['text']);
        }
    }

    /** The body as it was sent: data() gives the objects it was built from. */
    private function sentBody(Request $request): array
    {
        return json_decode($request->body(), true);
    }

    /**
     * A request holds what the model takes and nothing it refuses: no temperature, top_p or top_k, no thinking budget and
     * no forced tool. The key travels in its header alone.
     */
    private function assertTaken(Request $request, bool $loader): void
    {
        $this->assertSame('https://api.anthropic.com/v1/messages', $request->url());
        $this->assertSame(['test-key-not-real'], $request->header('x-api-key'));
        $this->assertStringNotContainsString('test-key-not-real', $request->body());

        $body = $this->sentBody($request);
        $this->assertEqualsCanonicalizing(
            ['model', 'messages', 'max_tokens', 'system', 'output_config', ...($loader ? ['tools', 'tool_choice'] : [])],
            array_keys($body),
        );
        $this->assertSame([self::MODEL, 4096, ['effort' => 'low']], [$body['model'], $body['max_tokens'], $body['output_config']]);
        // The model refuses a conversation that ends with an assistant's message.
        $this->assertSame('user', end($body['messages'])['role']);
        if ($loader) {
            $this->assertSame(['type' => 'auto'], $body['tool_choice']);
            $this->assertSame([FlowAgent::loader()], array_column($body['tools'], 'name'));
        }
    }

    /**
     * The three requests of the kept skill: the load is asked for, its result goes back behind the reply as it came,
     * and the second turn replays the load with no thinking of the first.
     *
     * @param  list<Request>  $requests
     */
    private function assertKeptSkill(array $requests): void
    {
        [$first, $second, $third] = array_map($this->sentBody(...), $requests);

        // The signature of a thinking block holds only while all that was sent before it is sent again unchanged.
        $this->assertSame([$first['system'], $first['tools'], $first['messages'][0]], [$second['system'], $second['tools'], $second['messages'][0]]);
        $this->assertSame(['role' => 'assistant', 'content' => $this->contents[0]], $second['messages'][1]);
        $this->assertCount(3, $second['messages']);
        [$result] = $second['messages'][2]['content'];
        $this->assertSame(['tool_result', 'toolu_1'], [$result['type'], $result['tool_use_id']]);
        $this->assertStringContainsString(self::SKILL_TEXT, $result['content']);

        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], array_column($third['messages'], 'role'));
        [$call] = $third['messages'][1]['content'];
        $this->assertSame(['tool_use', FlowAgent::loader(), ['name' => 'draft-message']], [$call['type'], $call['name'], $call['input']]);
        [$result] = $third['messages'][2]['content'];
        $this->assertSame(['tool_result', $call['id']], [$result['type'], $result['tool_use_id']]);
        $this->assertStringContainsString(self::SKILL_TEXT, $result['content']);
        $this->assertSame([['type' => 'text', 'text' => self::ASK_BOB]], $third['messages'][4]['content']);
        $this->assertStringNotContainsString('"thinking"', $requests[2]->body());
    }

    // Fails without: the finish read in assertAnswered() (a refusal that holds words passes for an answer), and the
    // signature shortened in SeesResponses (the stop reason and the usage, which follow it, are cut off the evidence).
    public function test_a_refusal_in_words_fails_the_journey_and_its_evidence_says_why_without_the_key(): void
    {
        // Skips here where the database cannot play a journey: PHPUnit's skip is an AssertionFailedError, as caught below.
        $this->prepare();
        $this->reach([['refuse' => 'I will not write that.']]);

        $failure = null;
        try {
            $this->test_journey_a_a_run_played_from_the_queue();
        } catch (AssertionFailedError $failure) {
        }

        $this->assertStringContainsString('The model did not end its answer by itself: I will not write that.', (string) $failure?->getMessage());
        $evidence = $this->evidence('a', $this->played, false);
        $this->assertStringContainsString('Journey a, a run played from the queue ('.self::MODEL.'): failed', $evidence);
        $this->assertStringContainsString('finish content_filter, turns 1, tokens in 120 out 48', $evidence);
        $this->assertStringContainsString('"stop_reason":"refusal"', $evidence);
        $this->assertStringContainsString('"output_tokens":48', $evidence);
        $this->assertStringNotContainsString('test-key-not-real', $evidence);
    }
}
