<?php

namespace NeuroMomentum\Plexus\Tests\Live;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Tests\Support\SeesResponses;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * One real request to Gemini, made by the controller once and only on the owner's word: excluded from the default
 * suite, and skipped unless GEMINI_API_KEY is in the environment. Run with --group live.
 *
 * It asks whether Gemini takes a replayed skill load: a call of the loader that the model never made, carrying no
 * thought signature, and its answer, as every later turn of a thread with a kept skill sends them. The history is built
 * here and the agent has one step, so an answer that calls a tool ends the test and no second request is made. The
 * answer is capped at 1024 tokens, so the run costs at most about 1,500 tokens. laravel/ai's sentence for a busy
 * provider hides the status and Google's words, so the test writes every response's status and body to the error stream.
 */
#[Group('live')]
class GeminiReplayTest extends TestCase
{
    use SeesResponses;

    /**
     * Read on 2026-12-08 from https://ai.google.dev/gemini-api/docs/models/gemini-3.5-flash-lite (stable, thinking and
     * function calling supported, $0.30 and $2.50 per million tokens). The cheaper `gemini-3.1-flash-lite` answered
     * three requests that day with a 503, "currently experiencing high demand", so the owner chose this one.
     */
    private const MODEL = 'gemini-3.5-flash-lite';

    protected function setUp(): void
    {
        parent::setUp();

        $key = getenv('GEMINI_API_KEY');
        if (! is_string($key) || $key === '') {
            $this->markTestSkipped('GEMINI_API_KEY is not set.');
        }

        // Given to the SDK here, in memory, for this test only.
        config(['ai.providers.gemini.key' => $key]);
        Http::allowStrayRequests();
        $this->seeResponses();

        // A refusal's words must reach the reader whole. A response body carries nothing of the request's headers, where the key travels.
        RequestException::truncateAt(4000);
    }

    protected function tearDown(): void
    {
        // The class has no reader for the old limit: truncate() puts back the default, 120. Safe after a skipped setUp too.
        RequestException::truncate();

        parent::tearDown();
    }

    public function test_gemini_takes_a_replayed_load_with_no_thought_signature_in_one_request()
    {
        $result = $this->app->make(Caller::class)->call(new AgentSpec(
            provider: 'gemini',
            model: self::MODEL,
            instructions: 'Be brief.',
            messages: [
                ['role' => 'user', 'text' => 'Write to Ann that her order has shipped.'],
                ['role' => 'assistant', 'text' => 'Dear Ann, your order has shipped.', 'loaded' => ['draft-message']],
            ],
            prompt: 'Now one sentence to Bob, the same news.',
            maxSteps: 1,
            maxTokens: 1024,
            skills: [['name' => 'draft-message', 'description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.']],
        ));

        try {
            // A refusal is an error finish whose text is Gemini's own words: they are this assertion's message.
            $this->assertNotSame('error', $result->finish, $result->text.PHP_EOL.$this->responsesSeen());
            $this->assertSame(1, $result->turns, $result->text.PHP_EOL.$this->responsesSeen());
            $this->assertGreaterThan(0, $result->usage->input + $result->usage->cacheRead);
            // Ended normally, called a tool (the one step is not followed by a second request), or ran out of its 1024 tokens.
            $this->assertContains($result->finish, ['stop', 'tool_calls', 'length'], $result->text);
        } finally {
            // The evidence of the one run, for the owner to read, whether it passed or failed.
            fwrite(STDERR, PHP_EOL.'Gemini ('.self::MODEL.') finished '.$result->finish.': '.$result->text.PHP_EOL.$this->responsesSeen().PHP_EOL);
        }
    }
}
