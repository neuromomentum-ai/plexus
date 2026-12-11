<?php

namespace NeuroMomentum\Plexus\Tests\Live;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Tests\Support\SeesResponses;
use NeuroMomentum\Plexus\Tests\Support\ThroughTheBox;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Six journeys through the package on the real Gemini, run by the controller once and only on the owner's word:
 * excluded from the default suite, and skipped unless GEMINI_API_KEY is in the environment. Run with --group live.
 *
 * It asks whether these work when a real model answers: a run played from the
 * queue, a scheduled run, a hook call with a token made in the dashboard, a "Run now" run, a kept skill over two turns
 * (the model loads the skill, perhaps after a wasted call, and answers, and on the second turn on the same thread still
 * keeps the skill's rule; how many requests each turn took and how often it loaded is written, not asserted: what is
 * asserted is that the first turn took at least two turns of the step and loaded the skill, and that both kept the
 * rule) and a skill given at once. The journeys are those of tests/Support/ThroughTheBox.php, which
 * tests/Feature/ThroughTheBoxTest.php plays with Gemini's HTTP faked. The model is gemini-3.5-flash-lite. The six expect 8 answers, 11 at most, and each answer
 * is capped at 512 tokens. Google's page https://ai.google.dev/gemini-api/docs/thinking (read 2026-12-11) says this model
 * thinks at `minimal` by default and that the cap is a hard cutoff that includes thought tokens, so 512 bounds what is
 * billed and no thinking level is sent. A busy provider's refusal (429, 502, 503, 504, 520, 522 or 524 with a Retry-After
 * of 10 seconds or less) may be retried once by laravel/ai, which is not an answer: the journeys count answers. Each
 * journey writes what the model answered to the error stream, so that the owner can read it whether it passed or
 * failed; never a request, its address or its headers, where the key travels.
 */
#[Group('live')]
class ThroughTheBoxLiveTest extends TestCase
{
    use SeesResponses;
    use ThroughTheBox;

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

    /** The real model answers what it is asked: the replies of the faked twin are not used. */
    protected function reach(array $replies): void {}

    protected function ended(string $journey, array $runs, bool $passed): void
    {
        $lines = ['', 'Journey '.$journey.', '.self::TITLES[$journey].' ('.self::MODEL.'): '.($passed ? 'passed' : 'failed')];

        // Evidence is never allowed to replace the journey's own failure: a fault in writing it is written instead.
        try {
            // A journey that failed before its runs were read still shows the run it left.
            $runs = $runs === [] ? Run::query()->orderBy('id')->get()->all() : $runs;
            foreach ($runs as $run) {
                /** @var Run $run */
                $lines[] = "  run {$run->getKey()}: {$run->status}, by {$run->triggered_by}".($run->error ? ', error: '.$run->error : '');
                foreach ($run->steps()->where('type', 'agent')->orderBy('sequence')->get() as $step) {
                    $output = $step->output ?? [];
                    $lines[] = '    step '.$step->node_id.' finish '.($output['finish'] ?? '?').', turns '.($output['turns'] ?? '?')
                        .', tokens in '.$step->input_tokens.' out '.$step->output_tokens.' cache read '.$step->cache_read_tokens
                        .', model '.$step->model;
                    $lines[] = '      text: '.($output['text'] ?? '');
                    foreach ($output['tool_calls'] ?? [] as $call) {
                        $result = $call['result'] ?? null;
                        $result = $result === null ? 'no result (not run, or failed)' : (mb_strlen($result) > 120 ? mb_substr($result, 0, 120).'…' : $result);
                        $lines[] = '      call '.($call['name'] ?? '?').' '.json_encode($call['arguments'] ?? []).' -> '.$result;
                    }
                }
            }
            foreach ($this->notes as $note) {
                $lines[] = '  '.$note;
            }
            $lines[] = '  responses seen: '.$this->responsesCount().', answers: '.$this->answersCount();
            $lines[] = $this->responsesSeen();
        } catch (\Throwable $e) {
            $lines[] = 'The evidence could not be written whole: '.$e->getMessage();
        }

        fwrite(STDERR, implode(PHP_EOL, $lines).PHP_EOL);
    }
}
