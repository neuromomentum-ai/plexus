<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\ReadFeed;

class ExampleFlowTest extends TestCase
{
    use RefreshDatabase;

    /** What the fake model writes whenever the news example's agent asks it. */
    private const DIGEST = "A new command lists the routes a middleware guards.\nhttps://example.com/news/routes-by-middleware";

    private function file(): string
    {
        return __DIR__.'/../../examples/hello.json';
    }

    private function imported(): void
    {
        $this->artisan('plexus:import', ['file' => $this->file()])->assertExitCode(0);
        $this->artisan('plexus:activate', ['flow' => 'hello', 'version' => 1])->assertExitCode(0);
    }

    // Fails without: examples/hello.json (the quick start imports it from vendor/neuromomentum/plexus/examples).
    public function test_the_example_flow_imports_and_is_activated_at_once()
    {
        $this->imported();

        $this->assertSame(1, Flow::where('slug', 'hello')->first()->activeVersion->number);
    }

    // Fails without: the example's start -> end graph and the fixed text of its output node.
    public function test_the_example_flow_answers_hi_with_its_fixed_text()
    {
        $this->imported();

        $run = $this->app->make(Plexus::class)->run('hello', ['text' => 'Hi']);

        $this->assertSame('done', $run->status);
        $this->assertSame('Hello from Plexus.', $run->output['text']);
        $this->assertSame(['start', 'end'], $run->steps()->pluck('node_id')->all());
        // Getting started says of this run: no tokens or cost, and nothing recorded as given to either step.
        $this->assertNull($run->cost_usd);
        $this->assertSame([null, null], $run->steps()->orderBy('sequence')->get()->map(fn ($step) => $step->input)->all());
        $this->assertSame([0, 0], [(int) $run->steps()->sum('input_tokens'), (int) $run->steps()->sum('output_tokens')]);
    }

    // Fails without: the example's fixed text, which the quick start prints from plexus:run.
    public function test_the_console_runs_the_example_as_the_quick_start_writes_it()
    {
        $this->imported();

        $this->artisan('plexus:run', ['flow' => 'hello', '--input' => 'Hi'])
            ->expectsOutputToContain('Hello from Plexus.')
            ->assertExitCode(0);
    }

    // Fails without: the example holding only nodes that call no model and no knowledge.
    public function test_the_example_calls_no_model()
    {
        $this->artisan('plexus:import', ['file' => $this->file()])->assertExitCode(0);

        $this->assertNull(Flow::where('slug', 'hello')->first()->versions()->where('number', 1)->first()->whyNotActivatable());
    }

    private function gate(): string
    {
        return __DIR__.'/../../examples/decide.json';
    }

    // Fails without: examples/decide.json (the quick start's step 4 imports it from vendor/neuromomentum/plexus/examples).
    public function test_the_gate_example_imports_on_its_own_and_its_activation_is_refused_without_a_key_or_a_call()
    {
        // A caller with no answer: any model call would throw, and none is recorded.
        $caller = new FakeCaller;
        $this->app->instance(Caller::class, $caller);

        $this->artisan('plexus:import', ['file' => $this->gate()])->assertExitCode(0);
        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutputToContain('A version that calls a model needs a passed evaluation.')
            ->assertExitCode(1);

        $this->assertSame([], $caller->specs);
        $flow = Flow::where('slug', 'decide')->first();
        $this->assertNull($flow->active_version_id);
        // Its cases come with it and read as a set, so that with a key `plexus:eval decide 1` has four to play.
        $this->assertCount(4, $flow->caseSet($this->app->make(Registry::class))->cases());
    }

    // Fails without: the example being the worked example's flow and its cases, so the pages and the file stay one flow.
    public function test_the_gate_example_is_the_worked_examples_flow_with_its_cases()
    {
        $example = json_decode(file_get_contents($this->gate()), true);
        $flow = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);

        $this->assertSame($flow['flow'], $example['flow']);
        $this->assertSame($flow['version'], $example['version']);
        $this->assertSame($cases, $example['cases']);
    }

    private function news(): string
    {
        return __DIR__.'/../../examples/news.json';
    }

    /** Registers the tool as a host does. */
    private function withTheFeedTool(): void
    {
        $this->app->make(Plexus::class)->tool('read_feed', ReadFeed::class, '1');
    }

    // Fails without: the tool node `read` of examples/news.json, whose problem an import prints with the node's id.
    public function test_the_news_example_is_refused_while_read_feed_is_not_registered()
    {
        $this->artisan('plexus:import', ['file' => $this->news()])
            ->expectsOutputToContain('read: no tool is registered as "read_feed"')
            ->assertExitCode(1);

        $this->assertNull(Flow::where('slug', 'news')->first());
    }

    // Fails without: examples/news.json holding its schedule off and its three cases, played twice.
    public function test_the_news_example_imports_with_its_schedule_off_and_its_cases()
    {
        $this->withTheFeedTool();
        $this->artisan('plexus:import', ['file' => $this->news()])->assertExitCode(0);

        $flow = Flow::where('slug', 'news')->first();
        $this->assertSame("The morning's news", $flow->name);
        $this->assertNull($flow->active_version_id);
        $this->assertSameStored(
            [['name' => 'morning', 'cron' => '0 7 * * *', 'timezone' => 'UTC', 'input' => [], 'on' => false]],
            $flow->settings['schedules'],
        );
        $set = $flow->caseSet($this->app->make(Registry::class));
        $this->assertSame(['published', 'rewritten-after-a-no', 'nobody-answered'], array_column($set->cases(), 'id'));
        $this->assertSame(2, $set->runs());
        $this->assertSameStored(['publishing' => ['kind' => 'quality', 'threshold' => 0.8]], $set->groups());
    }

    // Fails without: the list examples/news.json's trigger names, which a case's turn is drawn by: its text and its items.
    public function test_the_news_examples_trigger_names_a_text_and_a_list_of_feed_items()
    {
        $fields = InputFields::of($this->importedNews()->graph);

        $this->assertSame(['text', 'items'], array_column($fields, 'name'));
        $this->assertTrue($fields[1]['list']);
        $this->assertSame(['feed', 'title', 'link', 'published', 'summary'], array_column($fields[1]['fields'], 'name'));
        $this->assertSame(['title', 'link'], array_column(array_filter($fields[1]['fields'], fn (array $field) => ($field['required'] ?? false) === true), 'name'));
    }

    // Fails without: the example's agent and judge, which keep its version a draft until an evaluation has passed.
    public function test_the_news_example_cannot_be_activated_untested_and_calls_no_model_for_the_refusal()
    {
        $caller = new FakeCaller;
        $this->app->instance(Caller::class, $caller);
        $this->withTheFeedTool();
        $this->artisan('plexus:import', ['file' => $this->news()])->assertExitCode(0);

        $this->artisan('plexus:activate', ['flow' => 'news', 'version' => 1])
            ->expectsOutputToContain('A version that calls a model needs a passed evaluation.')
            ->assertExitCode(1);

        $this->assertSame([], $caller->specs);
    }

    // Fails without: the example leaving the provider and the model to the reader's own config/ai.php.
    public function test_the_news_example_names_no_provider_and_no_model()
    {
        $nodes = json_decode(file_get_contents($this->news()), true)['version']['graph']['nodes'];

        foreach ($nodes as $node) {
            $this->assertArrayNotHasKey('provider', $node['config'] ?? [], $node['id']);
            $this->assertArrayNotHasKey('model', $node['config'] ?? [], $node['id']);
        }
    }

    private function importedNews(): Version
    {
        $this->withTheFeedTool();
        $this->artisan('plexus:import', ['file' => $this->news()])->assertExitCode(0);

        return Flow::where('slug', 'news')->first()->versions()->where('number', 1)->first();
    }

    /** A model that writes DIGEST for the agent and gives the judge these verdicts in order, then `pass`. */
    private function writesAndJudges(string ...$verdicts): FakeCaller
    {
        $answer = function (AgentSpec $spec) use (&$verdicts) {
            $structured = self::isTheJudges($spec)
                ? ['verdict' => array_shift($verdicts) ?? 'pass', 'reason' => 'It adds a number.']
                : null;

            return new AgentResult($structured === null ? self::DIGEST : '', $structured, [], 'stop', new Usage('openai', 'm1', 10, 5));
        };
        $caller = new FakeCaller(...array_fill(0, 50, $answer));
        $this->app->instance(Caller::class, $caller);

        return $caller;
    }

    private static function isTheJudges(AgentSpec $spec): bool
    {
        return isset($spec->schema['properties']['verdict']);
    }

    /** @return list<AgentSpec> what the example's agent was asked, in order */
    private function askedOfTheAgent(FakeCaller $caller): array
    {
        return array_values(array_filter($caller->specs, fn (AgentSpec $spec) => ! self::isTheJudges($spec)));
    }

    /** Plays one case of the example once, alone in its flow's set, with these keys of it changed. */
    private function playedAlone(string $id, array $change = []): EvaluationResult
    {
        $version = $this->importedNews();
        $set = json_decode(file_get_contents($this->news()), true)['cases'];
        $case = $change + array_column($set['cases'], null, 'id')[$id];
        $this->app->make(Plexus::class)->cases('news', ['cases' => [$case]] + $set);

        return $this->app->make(Evaluator::class)->play($version, 1)->results()->sole();
    }

    /** Runs the example with no items, on a queue where a run can wait. */
    private function runWithNoItems(): Run
    {
        config(['plexus.queue.connection' => 'database']);

        return $this->app->make(Plexus::class)->run('news', [], version: $this->importedNews());
    }

    /** The feed `laravel` as a host names it, holding one item published this many hours ago. */
    private function feedWithOneItem(string $title, int $hoursAgo): void
    {
        config(['plexus.feeds' => ['laravel' => 'https://laravel.test/feed']]);
        $item = "<item><title>{$title}</title><link>https://laravel.test/one</link><pubDate>".now()->subHours($hoursAgo)->toRssString().'</pubDate></item>';
        Http::fake(['laravel.test/*' => Http::response("<rss version=\"2.0\"><channel>{$item}</channel></rss>")]);
    }

    // Fails without: the three cases of examples/news.json and their answers for the node review.
    public function test_an_evaluation_of_the_news_example_passes_on_a_model_that_writes_and_judges_well()
    {
        $this->writesAndJudges();

        // No feed is named here and a stray request throws: the cases bring their own items.
        $evaluation = $this->app->make(Evaluator::class)->play($this->importedNews());

        $once = [['published', 'published', 'pass'], ['rewritten-after-a-no', 'published', 'pass'], ['nobody-answered', 'unanswered', 'pass']];
        $this->assertSame(
            [...$once, ...$once],
            $evaluation->results()->orderBy('id')->get()->map(fn (EvaluationResult $result) => [$result->case_id, $result->output['ended_at'], $result->result])->all(),
        );
        $this->assertSame('passed', $evaluation->status);
    }

    // Fails without: feedback_for on the example's review node.
    public function test_the_rewritten_case_asks_the_agent_twice_and_the_second_call_carries_the_note()
    {
        $caller = $this->writesAndJudges();

        $this->assertSame('pass', $this->playedAlone('rewritten-after-a-no')->result);

        $asked = $this->askedOfTheAgent($caller);
        $this->assertCount(2, $asked);
        $this->assertSame('That reply was not accepted: Shorter. Write the reply again.', $asked[1]->prompt);
    }

    // Fails without: the threshold 0.8 of the example's group.
    public function test_one_missed_play_of_six_still_passes_the_news_examples_gate()
    {
        $version = $this->importedNews();

        $this->writesAndJudges('fail', 'fail', 'fail');
        $evaluation = $this->app->make(Evaluator::class)->play($version);
        $first = $evaluation->results()->orderBy('id')->first();
        $this->assertSame(['withheld', 'warn'], [$first->output['ended_at'], $first->result]);
        $this->assertSame(5, $evaluation->results()->where('result', 'pass')->count());
        $this->assertSame('passed', $evaluation->status);

        $this->writesAndJudges('fail', 'fail', 'fail', 'fail', 'fail', 'fail');
        $evaluation = $this->app->make(Evaluator::class)->play($version);
        $this->assertSame(4, $evaluation->results()->where('result', 'pass')->count());
        $this->assertSame('failed', $evaluation->status);
    }

    // Fails without: retries 2 on the example's judge.
    public function test_a_fail_before_the_no_and_one_after_it_still_reach_published()
    {
        $caller = $this->writesAndJudges('fail', 'pass', 'fail', 'pass');

        $this->assertSame('published', $this->playedAlone('rewritten-after-a-no')->output['ended_at']);
        // Fails without: feedback_for on the example's judge.
        $again = $this->askedOfTheAgent($caller)[1];
        $this->assertSame('That reply was not accepted: It adds a number. Write the reply again.', $again->prompt);
        // Fails without: the judge's whole subject given back as the reply, as docs/reference/node-types.md says it is.
        $this->assertStringStartsWith('The feed items:', $again->messages[array_key_last($again->messages)]['text']);
    }

    // Fails without: rounds 1 on the example's review node.
    public function test_two_noes_end_the_news_example_at_dropped()
    {
        $this->writesAndJudges();

        $result = $this->playedAlone('rewritten-after-a-no', [
            'approvals' => ['review' => [['answer' => 'no', 'note' => 'Shorter.'], ['answer' => 'no', 'note' => 'Still too long.']]],
            'checks' => [['use' => 'ends_at', 'node' => 'dropped']],
            'good' => [['ended_at' => 'dropped']],
            'bad' => [['ended_at' => 'published']],
        ]);

        $this->assertSame(['dropped', 'pass'], [$result->output['ended_at'] ?? null, $result->result]);
    }

    // Fails without: the argument feeds of the example's read node.
    public function test_a_run_of_the_news_example_with_no_items_reads_the_feed_named_laravel()
    {
        $this->writesAndJudges();
        $this->feedWithOneItem('A fresh item', 1);

        $run = $this->runWithNoItems();

        Http::assertSent(fn ($request) => $request->url() === 'https://laravel.test/feed');
        $this->assertStringContainsString('"title":"A fresh item"', $run->steps()->where('node_id', 'read')->sole()->output['result']);
        $this->assertSame('waiting', $run->status);
        $wait = $run->waits()->sole();
        $this->assertSame(['review', self::DIGEST], [$wait->node_id, $wait->shown]);
    }

    // Fails without: the feed's items in the subject of the example's judge, beside the text it checks.
    public function test_the_news_examples_judge_is_shown_the_items_and_the_text()
    {
        $caller = $this->writesAndJudges();
        $this->feedWithOneItem('A fresh item', 1);

        $this->runWithNoItems();

        $judged = array_values(array_filter($caller->specs, self::isTheJudges(...)));
        $this->assertCount(1, $judged);
        $this->assertStringContainsString('"title":"A fresh item"', $judged[0]->prompt);
        $this->assertStringContainsString(self::DIGEST, $judged[0]->prompt);
    }

    // Fails without: the limit of 12 hours on the example's review node.
    public function test_a_draft_of_the_news_example_waits_twelve_hours_for_its_answer()
    {
        $this->freezeSecond();
        $this->writesAndJudges();
        $this->feedWithOneItem('A fresh item', 1);

        $this->assertEquals(now()->addHours(12), $this->runWithNoItems()->waits()->sole()->due_at);
    }

    // Fails without: the example naming a feed the host must configure.
    public function test_a_run_of_the_news_example_fails_at_read_while_the_feed_is_not_named()
    {
        $caller = $this->writesAndJudges();

        $run = $this->runWithNoItems();

        $this->assertSame('failed', $run->status);
        $this->assertSame(['start', 'read'], $run->steps()->pluck('node_id')->all());
        $this->assertStringContainsString('No feed could be read. laravel: no feed of that name.', $run->error);
        $this->assertSame([], $caller->specs);
    }

    // Fails without: since_hours 24 on the example's read node: an item of yesterday's run would be read again today.
    public function test_the_news_example_leaves_out_an_item_that_the_run_of_the_day_before_read()
    {
        $this->writesAndJudges();
        $this->feedWithOneItem('An item of yesterday', 25);

        $this->assertStringContainsString('"counts":{"read":1,"kept":0}', $this->runWithNoItems()->steps()->where('node_id', 'read')->sole()->output['result']);
    }

    // Fails without: the prompt of the example's draft node, the tool's whole answer, also when it kept no item.
    public function test_the_news_example_asks_the_agent_even_when_the_feed_has_nothing_new()
    {
        $caller = $this->writesAndJudges();
        $this->feedWithOneItem('An old item', 40);

        $run = $this->runWithNoItems();

        $asked = $this->askedOfTheAgent($caller);
        $this->assertCount(1, $asked);
        $this->assertStringContainsString('"counts":{"read":1,"kept":0}', $asked[0]->prompt);
        $this->assertSame('pass', $run->steps()->where('node_id', 'facts')->sole()->port);
    }
}
