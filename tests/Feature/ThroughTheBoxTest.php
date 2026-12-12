<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\SeesResponses;
use NeuroMomentum\Plexus\Tests\Support\ThroughTheBoxOnGemini;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * The six journeys of tests/Support/ThroughTheBox.php with Gemini's HTTP faked: the real gateway, the real Caller and the
 * real worker, and no model. What a journey needs of a model is a reply in Gemini's own shape for each request it
 * expects, so a journey that sends one request more than it should finds no reply and fails. Its live twin,
 * tests/Live/ThroughTheBoxLiveTest.php, plays the same journeys on the real Gemini.
 */
class ThroughTheBoxTest extends TestCase
{
    use SeesResponses;
    use ThroughTheBoxOnGemini;

    private ?ResponseSequence $replies = null;

    private int $made = 0;

    /** How many busy refusals this test queued. */
    private int $busy = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // A made value: nothing leaves the process, and the base test case forbids a request that is not faked.
        config(['ai.providers.gemini.key' => 'test-key-not-real']);
        $this->seeResponses();
    }

    /** Queues the replies behind one sequence for Gemini's host, which a later journey of the same test goes on filling. */
    protected function reach(array $replies): void
    {
        if ($this->replies === null) {
            $this->replies = Http::sequence();
            Http::fake(['generativelanguage.googleapis.com/*' => $this->replies]);
        }

        foreach ($replies as $reply) {
            $this->made++;
            if (isset($reply['busy'])) {
                // A busy Gemini: laravel/ai waits the seconds of Retry-After, when they are ten or fewer, and asks once more.
                $this->busy++;
                $this->replies->push(['error' => ['code' => 503, 'message' => 'The model is overloaded.', 'status' => 'UNAVAILABLE']], 503, ['Retry-After' => '1']);

                continue;
            }
            // A load may ask for a file the skill does not bundle, as the real model once did: its `path` is then an argument.
            $steps = isset($reply['load'])
                ? [['type' => 'function_call', 'id' => 'call_'.$this->made, 'name' => FlowAgent::loader(), 'arguments' => ['name' => $reply['load']] + (isset($reply['path']) ? ['path' => $reply['path']] : [])]]
                : [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $reply['say']]]]];
            $this->replies->push([
                'id' => 'interaction_'.$this->made,
                'status' => 'completed',
                'model' => self::MODEL,
                'steps' => $steps,
                'usage' => ['total_input_tokens' => 20, 'total_output_tokens' => 5],
            ]);
        }
    }

    protected function ended(string $journey, array $runs, bool $passed): void
    {
        if (! $passed) {
            return;
        }

        // Fails without: the journey sending the requests it is expected to: a, b, c, d and f one, e two and then one.
        // A busy refusal queued before the journey is one request more, which the SDK sends again.
        Http::assertSentCount($this->journeyStart + self::REQUESTS[$journey] + $this->busy);
        $bodies = $this->bodiesSince();

        if (in_array($journey, ['a', 'b', 'c', 'd'], true)) {
            $this->assertSame(self::ANSWER, $this->agentStep($runs[0])->output['text']);
            $this->assertSame([self::MODEL, 'gemini'], [$this->agentStep($runs[0])->model, $this->agentStep($runs[0])->provider]);
        }

        if ($journey === 'e') {
            // The exact counts only a fake can promise: the first turn loaded once in two turns, the second loaded nothing in one.
            $this->assertCount(1, $this->loads($this->agentStep($runs[0])));
            $this->assertSame(2, $this->agentStep($runs[0])->output['turns']);
            $this->assertSame([], $this->loads($this->agentStep($runs[1])));
            $this->assertSame(1, $this->agentStep($runs[1])->output['turns']);
            $this->assertSame(['turn 1: 2 answers, 1 loads', 'turn 2: 1 answers, 0 loads'], $this->notes);
            // The first request offers the loader; the last carries the load the first turn made, replayed from the thread.
            $this->assertContains(FlowAgent::loader(), array_column($bodies[0]['tools'] ?? [], 'name'));
            $replayed = json_encode($bodies[2]['input']);
            $this->assertArrayNotHasKey('previous_interaction_id', $bodies[2]);
            $this->assertSame(['function_call', 'function_result'], array_values(array_intersect(array_column($bodies[2]['input'], 'type'), ['function_call', 'function_result'])));
            $this->assertStringContainsString(FlowAgent::loader(), $replayed);
            $this->assertStringContainsString('draft-message', $replayed);
            $this->assertStringContainsString(self::SKILL_TEXT, $bodies[2]['input'][2]['result'][0]['text'] ?? '');
            $this->assertStringContainsString(self::ASK_BOB, $replayed);
        }

        if ($journey === 'f') {
            // The skill's text is in the instructions, and no loader is offered: nothing is left to load.
            $this->assertStringContainsString(self::SKILL_TEXT, $bodies[0]['system_instruction']);
            $this->assertNotContains(FlowAgent::loader(), array_column($bodies[0]['tools'] ?? [], 'name'));
        }
    }

    /**
     * The bodies of the requests the journey in hand sent, as the request carried them.
     *
     * @return list<array>
     */
    private function bodiesSince(): array
    {
        return Http::recorded()
            ->map(fn (array $pair) => json_decode($pair[0]->body(), true))
            ->slice($this->journeyStart)
            ->values()
            ->all();
    }

    public function test_the_six_journeys_send_eight_requests_and_none_may_send_more_than_its_steps_allow(): void
    {
        $this->test_journey_a_a_run_played_from_the_queue();
        $this->test_journey_b_a_scheduled_run();
        $this->test_journey_c_a_hook_call_with_a_token_made_in_the_dashboard();
        $this->test_journey_d_a_run_now_run();
        $this->test_journey_e_a_kept_skill_over_two_turns();
        $this->test_journey_f_a_skill_given_at_once();

        // The live twin is said to expect eight answers, eleven at most, as the owner is told before he pays for it; this fake sends exactly eight.
        Http::assertSentCount(8);
        $this->assertSame(8, array_sum(self::REQUESTS));

        // Eleven at most: each run may ask the model as many times as its agent has steps, and the kept skill plays two runs of three.
        // Fails without: the sum staying at eleven: a journey whose agent is given another step is one the owner was not told of.
        $ceiling = 0;
        foreach ($this->everyRun as $run) {
            $node = collect($run->version->graph['nodes'])->firstWhere('id', 'answer');
            $ceiling += $node['config']['max_steps'] ?? 1;
        }
        $this->assertCount(7, $this->everyRun);
        $this->assertSame(self::CEILING, $ceiling);
        $this->assertLessThanOrEqual(self::CEILING, Http::recorded()->count());
        $this->assertTrue(Http::recorded()->every(fn (array $pair) => $pair[0] instanceof Request && str_contains($pair[0]->url(), 'generativelanguage.googleapis.com')));

        // The two promises the owner pays on, over every request sent: each answer is capped at 512 tokens, and the key
        // travels in a header and nowhere else (never in the address, where a log would keep it).
        // Fails without: max_tokens in flowOf() (no generation_config.max_output_tokens), and the key in a header.
        foreach (Http::recorded() as [$request]) {
            $this->assertSame(512, json_decode($request->body(), true)['generation_config']['max_output_tokens'] ?? null);
            $this->assertSame(['test-key-not-real'], $request->header('x-goog-api-key'));
            $this->assertStringNotContainsString('key=', $request->url());
            $this->assertStringNotContainsString('test-key-not-real', $request->url());
        }
    }

    private ?Version $kept = null;

    private mixed $keptThread = null;

    /**
     * Gemini's two replies of the first turn of journey e in the paid run of 2026-12-11 (a load that asks the skill for a
     * file it does not bundle, then a load by name), and the signed answer it would have given a third step. Run on a flow
     * whose agent is given $maxSteps. The fake replays the calls, not the shape: the real model answered `requires_action`
     * with a thought step, the fake answers `completed` without one.
     */
    private function playTheModelThatAsksForAFile(int $maxSteps): Run
    {
        $this->prepare();
        $this->reach([
            ['load' => 'draft-message', 'path' => 'instructions.md'],
            ['load' => 'draft-message'],
            ['say' => 'Dear Ann, your order has shipped. '.self::SIGNATURE],
        ]);
        $plexus = $this->app->make(Plexus::class);
        $version = $this->flowOf('kept', 'trigger.chat', [
            'instructions' => 'Load the skill draft-message if you have not loaded it yet, then answer in one sentence.',
            'max_steps' => $maxSteps,
            'skills' => ['draft-message'],
        ], skilled: true);

        $this->kept = $version;
        $this->keptThread = $plexus->thread('kept');

        return $this->played($plexus->run('kept', ['text' => self::ASK_ANN], $this->keptThread, $version));
    }

    public function test_a_model_that_asks_the_skill_for_a_file_it_does_not_bundle_spends_a_step_and_with_two_steps_never_gets_the_instructions(): void
    {
        // A pin: what the paid run hit. The loader answers the file asked for with its own sentence, and the second call,
        // by name, is the last step's: it never runs.
        // Fails without: the `blank($call->arguments['path'] ?? null)` clause in LaravelAiCaller::toolCalls() (the first
        // call's result would read `Loaded the skill "draft-message".`).
        $run = $this->playTheModelThatAsksForAFile(2);

        $this->assertSame('done', $run->status, (string) $run->error);
        $step = $this->agentStep($run);
        $this->assertSame('tool_calls', $step->output['finish']);
        $this->assertSame(2, $step->output['turns']);
        $this->assertSame('', $step->output['text']);
        $calls = $step->output['tool_calls'];
        $this->assertCount(2, $calls);
        $this->assertSame(['name' => 'draft-message', 'path' => 'instructions.md'], $calls[0]['arguments']);
        $this->assertSame('File [instructions.md] is not bundled with skill [draft-message].', $calls[0]['result']);
        $this->assertSame(['name' => 'draft-message'], $calls[1]['arguments']);
        $this->assertNull($calls[1]['result']);
        $this->assertSame(2, $this->sent());
    }

    public function test_a_model_that_asks_the_skill_for_a_file_it_does_not_bundle_still_gets_the_instructions_and_signs_with_three_steps(): void
    {
        // Fails without: the `blank($call->arguments['path'] ?? null)` clause in LaravelAiCaller::toolCalls(): the first
        // call's result would read `Loaded the skill "draft-message".`, as if the file had been the skill's instructions.
        $run = $this->playTheModelThatAsksForAFile(3);

        $this->assertSame('done', $run->status, (string) $run->error);
        $step = $this->agentStep($run);
        $this->assertSigned($step->output['text']);
        $this->assertSame(3, $step->output['turns']);
        $this->assertSame(3, $this->sent());
        $calls = $step->output['tool_calls'];
        $this->assertCount(2, $calls);
        $this->assertSame(['name' => 'draft-message', 'path' => 'instructions.md'], $calls[0]['arguments']);
        $this->assertSame('File [instructions.md] is not bundled with skill [draft-message].', $calls[0]['result']);
        $this->assertSame(['name' => 'draft-message'], $calls[1]['arguments']);
        $this->assertSame(sprintf(FlowAgent::LOADED, 'draft-message'), $calls[1]['result']);

        // Turn 2, on the same thread: the wasted call is not replayed as a load; the load by name is, once, with its text.
        // A pin: no change of `Loads::of` that I tried fails it (matching by name only still gives one pair, as names are
        // kept once); it holds the paid run's second turn to what the thread replays.
        $this->reach([['say' => 'Dear Bob, your order has shipped too. '.self::SIGNATURE]]);
        $before = $this->sent();
        $second = $this->played($this->app->make(Plexus::class)->run('kept', ['text' => self::ASK_BOB], $this->keptThread, $this->kept));
        $this->assertSame('done', $second->status, (string) $second->error);
        $step = $this->agentStep($second);
        $this->assertSigned($step->output['text']);
        $this->assertSame(1, $step->output['turns']);
        $this->assertSame([], $this->loads($step));
        $this->assertSame(1, $this->sent() - $before);
        $body = $this->bodiesSince()[3];
        $this->assertArrayNotHasKey('previous_interaction_id', $body);
        $this->assertSame(['function_call', 'function_result'], array_values(array_intersect(array_column($body['input'], 'type'), ['function_call', 'function_result'])));
        $this->assertStringContainsString(self::SKILL_TEXT, $body['input'][2]['result'][0]['text'] ?? '');
        $this->assertStringNotContainsString('is not bundled', json_encode($body['input']));
    }

    public function test_a_busy_gemini_whose_refusal_laravel_ai_retries_once_is_two_responses_and_one_answer(): void
    {
        // The SDK waits the seconds of Retry-After through Laravel's Sleep, which is faked here, and asks once more.
        Sleep::fake();
        $this->reach([['busy' => true]]);

        $this->test_journey_a_a_run_played_from_the_queue();

        $this->assertSame(2, $this->responsesCount());
        $this->assertSame(1, $this->answersCount());
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalMilliseconds === 1000, 1);
    }
}
