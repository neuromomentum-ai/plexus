<?php

namespace NeuroMomentum\Plexus\Tests\Live;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Ai;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\SeesResponses;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\ReadFeed;
use PHPUnit\Framework\Attributes\Group;

/**
 * One evaluation of examples/news.json on the real Gemini, paid (--group live, skipped without GEMINI_API_KEY): three
 * cases twice, 16 answers expected, 40 at most, and more where a limit of requests a minute has plays paid for again.
 */
#[Group('live')]
class NewsExampleLiveTest extends TestCase
{
    use RefreshDatabase;
    use SeesResponses;

    /** See https://ai.google.dev/gemini-api/docs/models/gemini-3.5-flash-lite. */
    private const MODEL = 'gemini-3.5-flash-lite';

    /** How many times what ended in an error is played again, each after a minute's wait. */
    private const REPLAYS = 2;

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
        $this->answersByDefault();
    }

    protected function tearDown(): void
    {
        // Puts back the default limit, which the class has no reader for. Safe after a skipped setUp too.
        RequestException::truncate();

        parent::tearDown();
    }

    /** Makes Gemini the SDK's default, since the example names no model, gives it its price and keeps its answers. */
    private function answersByDefault(): void
    {
        config([
            'ai.default' => 'gemini',
            'ai.providers.gemini.models.text.default' => self::MODEL,
            // US dollars per million tokens.
            'plexus.prices' => [self::MODEL => ['input' => 0.30, 'output' => 2.50]],
        ]);
        $this->seeResponses();
        RequestException::truncateAt(4000);
    }

    // Fails without: the example's cases passing on a real model.
    public function test_the_news_examples_evaluation_passes_on_the_real_model()
    {
        $this->app->make(Plexus::class)->tool('read_feed', ReadFeed::class, '1');
        $this->artisan('plexus:import', ['file' => __DIR__.'/../../examples/news.json'])->assertExitCode(0);

        // All that can be asserted before anything is spent.
        $flow = Flow::where('slug', 'news')->sole();
        $version = $flow->versions()->sole();
        $this->assertSame([1, null], [$version->number, $flow->active_version_id]);
        $this->assertFalse($version->componentsChanged());
        $set = $flow->caseSet($this->app->make(Registry::class));
        $this->assertSame([3, 2], [count($set->cases()), $set->runs()]);
        foreach ($set->cases() as $case) {
            $this->assertCount(3, $case['turns'][0]['items'], "{$case['id']} brings its own news.");
        }
        foreach ($version->graph['nodes'] as $node) {
            $this->assertSame([], array_intersect_key($node['config'] ?? [], ['provider' => 1, 'model' => 1]), "{$node['id']} leaves the model to the default.");
        }
        $asked = Ai::textProvider();
        $this->assertSame(['gemini', self::MODEL], [$asked->name(), $asked->defaultTextModel()]);
        $this->assertSame(0, $this->responsesCount(), 'Nothing was asked of the model.');

        // Each play is written as it ends, so that what was paid for can be read whatever comes after it.
        $tell = fn (EvaluationResult $result) => fwrite(STDERR, $this->told($result));
        $evaluator = $this->app->make(Evaluator::class);
        $evaluation = $evaluator->play($version, null, $tell);
        fwrite(STDERR, $this->summed($evaluation));
        // As plexus:eval --replay does: a free key answers fewer requests a minute than one evaluation sends.
        for ($replay = 0; $evaluation->status === 'error' && $replay < self::REPLAYS; $replay++) {
            sleep(61);
            $evaluation = $evaluator->replay($evaluation, $tell);
            fwrite(STDERR, $this->summed($evaluation));
        }

        $this->assertSame('passed', $evaluation->status, $this->responsesSeen());
    }

    /** One play for whoever reads the run: where it ended, its result, and what the agent wrote and the judge said. */
    private function told(EvaluationResult $result): string
    {
        $lines = ['', "{$result->case_id}, play {$result->run_index}: {$result->result}, ended at ".($result->output['ended_at'] ?? 'nothing').($result->why === null ? '' : ", {$result->why}")];
        foreach ($result->run->steps()->whereIn('node_id', ['draft', 'facts'])->get() as $step) {
            $lines[] = "  {$step->node_id} ({$step->model}, tokens in {$step->input_tokens} out {$step->output_tokens}): "
                .($step->node_id === 'draft' ? ($step->output['text'] ?? '') : ($step->output['verdict'] ?? '').', '.($step->output['reason'] ?? ''));
        }

        return implode(PHP_EOL, $lines).PHP_EOL;
    }

    private function summed(Evaluation $evaluation): string
    {
        return PHP_EOL."The evaluation {$evaluation->status}, {$this->answersCount()} answers, {$evaluation->cost_usd} USD"
            .($evaluation->cost_partial ? ' in part' : '').', '.json_encode($evaluation->gate).PHP_EOL;
    }
}
