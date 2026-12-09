<?php

namespace NeuroMomentum\Plexus\Tests\Live;

use Illuminate\Support\Facades\Http;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * One real call to Anthropic, made only on the owner's word: excluded from the default suite, and
 * skipped unless ANTHROPIC_API_KEY is in the environment. Run with --group live.
 */
#[Group('live')]
class LaravelAiLiveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! is_string(getenv('ANTHROPIC_API_KEY')) || getenv('ANTHROPIC_API_KEY') === '') {
            $this->markTestSkipped('ANTHROPIC_API_KEY is not set.');
        }

        Http::allowStrayRequests();
    }

    public function test_the_decide_agent_answers_in_its_structure_through_anthropic()
    {
        // The agent of the decide flow, built here and not read from tests/fixtures/decide.json.
        $result = $this->app->make(Caller::class)->call(new AgentSpec(
            provider: 'anthropic',
            model: 'claude-haiku-5-5',
            instructions: 'Decide whether to answer. Answer questions about the trial; decline anything else.',
            messages: [],
            prompt: 'How long is the trial?',
            schema: [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['answer', 'decline']],
                    'lang' => ['type' => 'string'],
                    'text' => ['type' => 'string'],
                ],
                'required' => ['kind', 'lang', 'text'],
            ],
            maxTokens: 300,
        ));

        $this->assertSame('stop', $result->finish, $result->text);
        $this->assertContains($result->structured['kind'] ?? null, ['answer', 'decline']);
        $this->assertIsString($result->structured['text'] ?? null);
        $this->assertGreaterThan(0, $result->usage->input + $result->usage->cacheRead + $result->usage->cacheWrite);
        $this->assertGreaterThan(0, $result->usage->output);
    }
}
