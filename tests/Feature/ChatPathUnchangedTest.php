<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\History;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\KeptFlow;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the chat path reads does not change with the form its rows were stored in (a float and {}, an integer, or []
 * and an integer): the next request to the model, the dashboard's run and the thread's record read the same. A turn that
 * no run started stores nothing of a chain of runs, and its end asks one statement: who listens to the flow.
 */
class ChatPathUnchangedTest extends TestCase
{
    use KeptFlow;
    use ListeningFlow;
    use ReadsStoredJson;
    use RefreshDatabase;
    use WithoutChainMigration;

    private const LOADED_DRAFT = ['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".'];

    /** What the agent is sent before the second prompt of a thread whose first turn was "Write to Ann." and "First." */
    private const AFTER_THE_FIRST_TURN = [
        ['role' => 'user', 'text' => 'Write to Ann.'],
        ['role' => 'assistant', 'text' => 'First.', 'loaded' => ['draft-message']],
    ];

    private Plexus $plexus;

    private Version $version;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->plexus = $this->app->make(Plexus::class);
        $this->version = $this->kept();
    }

    private function answer(float|int $score, string $text): AgentResult
    {
        return new AgentResult($text, ['score' => $score], [self::LOADED_DRAFT, ['name' => 'quiet', 'arguments' => [], 'result' => 'ok']], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    private function say(Thread $thread, string $text): Run
    {
        $run = $this->plexus->run('kept', ['text' => $text], $thread, $this->version);
        $this->assertSame('done', $run->status, (string) $run->error);

        return $run;
    }

    /** The answer's structured score and the quiet call's arguments, as stored in the thread's agent step. */
    private function storedOutput(Run $run): \stdClass
    {
        $id = Step::where('run_id', $run->getKey())->where('node_id', 'answer')->value('id');

        return $this->stored('plexus_steps', $id, 'output');
    }

    /** Every run, step and message row of the thread rewritten in the older form. */
    private function rewriteAsEarlier(Thread $thread): void
    {
        $tables = [
            'plexus_runs' => [Run::where('thread_id', $thread->getKey())->pluck('id'), ['input', 'output']],
            'plexus_steps' => [Step::whereIn('run_id', Run::where('thread_id', $thread->getKey())->pluck('id'))->pluck('id'), ['input', 'output']],
            'plexus_messages' => [Message::where('thread_id', $thread->getKey())->pluck('id'), ['tool_calls']],
        ];
        foreach ($tables as $table => [$ids, $columns]) {
            $this->assertNotEmpty($ids->all(), $table);
            foreach ($ids as $id) {
                $this->writeAsEarlier($table, $id, array_values(array_filter($columns, fn ($column) => $this->raw($table, $id, $column) !== null)));
            }
        }
    }

    public function test_the_next_turns_request_is_the_same_whatever_the_stored_rows_hold()
    {
        $fake = new FakeCaller(
            $this->answer(1.0, 'First.'), $this->answer(1, 'First.'), $this->answer(1.0, 'First.'),
            $this->answer(1.0, 'Second.'), $this->answer(1.0, 'Second.'), $this->answer(1.0, 'Second.'),
        );
        $this->app->instance(Caller::class, $fake);
        [$a, $b, $c] = [$this->plexus->thread('kept', 'a'), $this->plexus->thread('kept', 'b'), $this->plexus->thread('kept', 'c')];

        $first = ['a' => $this->say($a, 'Write to Ann.'), 'b' => $this->say($b, 'Write to Ann.'), 'c' => $this->say($c, 'Write to Ann.')];

        // The rows of turn 1 differ in type: A's a float and {}, B's an integer, C's [] and an integer.
        $outA = $this->storedOutput($first['a']);
        $this->assertSame(1.0, $outA->structured->score);
        $this->assertInstanceOf(\stdClass::class, $outA->tool_calls[1]->arguments);
        $this->assertSame(1, $this->storedOutput($first['b'])->structured->score);
        $this->assertInstanceOf(\stdClass::class, $this->storedOutput($first['b'])->tool_calls[1]->arguments);
        $this->assertSame(1.0, $this->storedOutput($first['c'])->structured->score, 'C is written like A before it is rewritten.');
        $this->rewriteAsEarlier($c);
        $outC = $this->storedOutput($first['c']);
        $this->assertSame(1, $outC->structured->score);
        $this->assertSame([], $outC->tool_calls[1]->arguments);
        $messageC = Message::where('thread_id', $c->getKey())->where('role', 'assistant')->sole();
        $this->assertSame([], $this->stored('plexus_messages', $messageC->getKey(), 'tool_calls')[1]->arguments);
        $messageA = Message::where('thread_id', $a->getKey())->where('role', 'assistant')->sole();
        $this->assertInstanceOf(\stdClass::class, $this->stored('plexus_messages', $messageA->getKey(), 'tool_calls')[1]->arguments);

        $ids = [
            'plexus_runs' => Run::where('thread_id', $c->getKey())->pluck('id')->all(),
            'plexus_steps' => Step::whereIn('run_id', Run::where('thread_id', $c->getKey())->pluck('id'))->pluck('id')->all(),
            'plexus_messages' => Message::where('thread_id', $c->getKey())->pluck('id')->all(),
        ];
        $before = [];
        foreach ($ids as $table => $rows) {
            foreach ($rows as $id) {
                $before[$table][$id] = DB::table($table)->where('id', $id)->first();
            }
        }

        $this->say($a, 'And to Bob?');
        $this->say($b, 'And to Bob?');
        $updates = [];
        $this->statementsOfWithBindings(fn () => $this->say($c, 'And to Bob?'), $updates);

        $this->assertCount(6, $fake->specs);
        [$specA, $specB, $specC] = [$fake->specs[3], $fake->specs[4], $fake->specs[5]];
        // Not empty: the history holds both turns and the skill the first one loaded, the node's tool and skill and its schema.
        $this->assertSame(self::AFTER_THE_FIRST_TURN, $specA->messages);
        $this->assertSame('And to Bob?', $specA->prompt);
        $this->assertSame(['quiet'], $specA->tools);
        $this->assertNotNull($specA->schema);
        $this->assertSame('draft-message', $specA->skills[0]['name']);
        // The whole spec is compared: it holds no thread and no run (provider, model, instructions, messages, prompt, tools,
        // schema, max tokens, max steps, options, timeout, skills), so nothing is left out.
        $this->assertSame(serialize($specA), serialize($specB));
        $this->assertSame(serialize($specA), serialize($specC));

        // C's turn 2 sends no update to a row of turn 1, and leaves each as it was.
        $count = fn (array $sent) => count(array_filter($sent, fn (array $query) => $this->updatesOf([$query[0]], ...array_keys($ids)) !== []
            && in_array(end($query[1]), $ids[$this->tableOf($query[0])], false)));
        $this->assertSame(0, $count($updates));
        foreach ($before as $table => $rows) {
            foreach ($rows as $id => $row) {
                $this->assertEquals($row, DB::table($table)->where('id', $id)->first(), "{$table} {$id} is as it was.");
            }
        }
        // Positive control: the count sees a real update of a row of turn 1.
        $control = [];
        $this->statementsOfWithBindings(fn () => Run::find($ids['plexus_runs'][0])->update(['status' => 'failed']), $control);
        $this->assertSame(1, $count($control));
    }

    /** The table an update statement names. */
    private function tableOf(string $sql): string
    {
        preg_match('/^\s*update\s+["`]?(\w+)["`]?\s/i', $sql, $found);

        return $found[1] ?? '';
    }

    /**
     * Runs the step and collects every statement it sends with its bindings.
     *
     * @param  list<array{string, array}>  $sent
     */
    private function statementsOfWithBindings(callable $step, array &$sent): void
    {
        DB::listen(function ($query) use (&$sent) {
            $sent[] = [$query->sql, $query->bindings];
        });
        $step();
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> the settings; the turn in the record */
    public static function turnsNoRunStarted(): array
    {
        $limit = fn (int $max) => ['limits' => [['name' => 'each', 'by' => 'thread', 'max' => $max, 'per_hours' => 1]], 'refused' => ['rate' => 'Come back later.']];

        return [
            'admitted' => [[], ['run', 'And to Bob?', 'Second.']],
            'admitted under a limit' => [$limit(2), ['run', 'And to Bob?', 'Second.']],
            'refused by a limit' => [$limit(1), ['refused', 'And to Bob?', 'Come back later.']],
            'admitted with a chain budget' => [['chain_budget' => 0.01], ['run', 'And to Bob?', 'Second.']],
        ];
    }

    // Fails without: Plexus::origin() answering null for no run being played, and no column named where it does
    #[DataProvider('turnsNoRunStarted')]
    public function test_a_turn_that_no_run_started_stores_no_origin_and_asks_no_chain(array $settings, array $turn)
    {
        $this->version->flow->update(['settings' => $settings]);
        $fake = new FakeCaller($this->answer(1.0, 'First.'), $this->answer(1.0, 'Second.'));
        $this->app->instance(Caller::class, $fake);
        $thread = $this->plexus->thread('kept', 'a');
        $this->say($thread, 'Write to Ann.');
        $run = null;
        $sent = [];

        $this->statementsOfWithBindings(function () use ($thread, &$run) {
            $run = $this->plexus->run('kept', ['text' => 'And to Bob?'], $thread, $this->version);
        }, $sent);

        $this->assertNotEmpty($sent);
        // A chain's budget is read by a subselect of the chain's first run and its spend is a sum: neither is sent.
        $this->assertSame([], array_values(preg_grep('/\(select .flow_id. from .plexus_runs|sum\(/i', array_column($sent, 0))));
        $this->assertSame(
            array_fill(0, $turn[0] === 'run' ? 2 : 1, [null, 0, null]),
            DB::table('plexus_runs')->get(['origin_run_id', 'origin_depth', 'chain_run_id'])->map(fn (\stdClass $row) => array_values((array) $row))->all(),
        );
        // The run as answered: a refused one has no row.
        $this->assertSame([], array_intersect_key($run->getAttributes(), ['origin_run_id' => 1, 'origin_depth' => 1, 'chain_run_id' => 1]));
        $this->assertSame(
            [['run', 'Write to Ann.', 'First.'], $turn],
            array_map(fn (array $entry) => [$entry['kind'], $entry['asked'], $entry['answered']], History::record($thread)),
        );
        $this->assertSame(
            $turn[0] === 'run' ? [[[], 'Write to Ann.'], [self::AFTER_THE_FIRST_TURN, 'And to Bob?']] : [[[], 'Write to Ann.']],
            array_map(fn (AgentSpec $spec) => [$spec->messages, $spec->prompt], $fake->specs),
        );
    }

    // Fails without: the flow given to ofRun() by Plexus::run(), and nothing read after the listeners where none is
    #[DataProvider('turnsNoRunStarted')]
    public function test_a_turns_end_asks_one_statement_of_the_listeners_and_nothing_else_new(array $settings, array $turn)
    {
        $this->version->flow->update(['settings' => $settings]);
        $this->app->instance(Caller::class, new FakeCaller(
            $this->answer(1.0, 'First.'), $this->answer(1.0, 'First.'), $this->answer(1.0, 'Second.'), $this->answer(1.0, 'Second.'),
        ));
        [$a, $b] = [$this->plexus->thread('kept', 'a'), $this->plexus->thread('kept', 'b')];
        $this->say($a, 'Write to Ann.');
        $this->say($b, 'Write to Ann.');
        $second = fn (Thread $thread) => $this->plexus->run('kept', ['text' => 'And to Bob?'], $thread, $this->version);

        // Inside withoutTriggers() the end of a run asks nothing: what is left is the turn alone.
        $alone = $this->statementsOf(fn () => $this->plexus->withoutTriggers(fn () => $second($a)));
        if ($turn[0] === 'refused') {
            // The turns before hold the answer: without this a refused one that asks would go unseen.
            $this->forgetTheListenersTableSeen();
        }
        $sent = [];
        $this->statementsOfWithBindings(fn () => $second($b), $sent);

        $listeners = array_filter($sent, fn (array $query) => str_contains($query[0], 'plexus_listeners'));
        $this->assertSame($turn[0] === 'run' ? [['flow', 'kept']] : [], array_values(array_column($listeners, 1)));
        $this->assertSame($alone, array_values(array_column(array_diff_key($sent, $listeners), 0)));
    }

    // Fails without: the table remembered by the cache once it was seen, for the turns of other requests
    public function test_a_turns_end_asks_the_schema_only_until_the_table_was_seen()
    {
        $this->app->instance(Caller::class, new FakeCaller($this->answer(1.0, 'First.'), $this->answer(1.0, 'Second.'), $this->answer(1.0, 'Third.')));
        $thread = $this->plexus->thread('kept', 'a');
        $this->say($thread, 'Write to Ann.');
        $askings = fn (string $text) => count(preg_grep("/'plexus_listeners'/", $this->statementsOf(fn () => $this->say($thread, $text))));

        $this->forgetTheListenersTableSeen();
        $this->assertSame(1, $askings('And to Bob?'));

        // The next request holds no answer of its own.
        $this->app->forgetInstance(Listener::MIGRATED);
        $this->assertSame(0, $askings('And to Eve?'));
    }

    // Fails without: ofRun() leaving the run it is given as the caller holds it
    public function test_a_turn_of_a_flow_that_is_listened_to_answers_the_same()
    {
        Queue::fake();
        $this->freezeSecond();
        $this->app->instance(Caller::class, new FakeCaller($this->answer(1.0, 'First.'), $this->answer(1.0, 'First.')));
        [$a, $b] = [$this->plexus->thread('kept', 'a'), $this->plexus->thread('kept', 'b')];
        $alone = $this->say($a, 'Write to Ann.');
        $kept = $this->version;
        $after = $this->listeningToFlow('kept', fields: ['structured.score']);
        $this->version = $kept;

        $listened = $this->say($b, 'Write to Ann.');

        $own = ['id' => 1, 'thread_id' => 1, 'duration_ms' => 1];
        $this->assertSame(array_diff_key($alone->getAttributes(), $own), array_diff_key($listened->getAttributes(), $own));
        $this->assertSame(array_keys($alone->getRelations()), array_keys($listened->getRelations()));
        $this->assertEquals(
            array_diff_key((array) DB::table('plexus_runs')->find($alone->getKey()), $own),
            array_diff_key((array) DB::table('plexus_runs')->find($listened->getKey()), $own),
        );
        $this->assertSame(History::thread($a), History::thread($b));
        $started = Run::where('flow_id', $after->getKey())->sole();
        $this->assertSame(['queued', $listened->getKey()], [$started->status, (int) $started->origin_run_id]);
        Queue::assertPushed(RunQueued::class, 1);
    }

    public function test_the_dashboards_json_of_a_run_is_the_same_bytes()
    {
        $this->app->instance(Caller::class, new FakeCaller($this->answer(1.0, 'First.')));
        $run = $this->say($this->plexus->thread('kept', 'a'), 'Write to Ann.');
        $this->assertSame(1.0, $this->storedOutput($run)->structured->score);

        $now = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->getContent();
        $this->assertStringContainsString('"score":1', $now);
        $this->assertStringContainsString('"arguments":[]', $now);

        $this->rewriteAsEarlier($run->thread);
        $this->assertSame(1, $this->storedOutput($run)->structured->score, 'The rows are now as an earlier release wrote them.');
        $this->assertSame([], $this->storedOutput($run)->tool_calls[1]->arguments);

        $then = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->getContent();
        $this->assertSame($now, $then);
    }

    public function test_the_threads_record_reads_the_same_texts()
    {
        $this->app->instance(Caller::class, new FakeCaller(
            $this->answer(1.0, 'First.'), $this->answer(1.0, 'Second.'),
            $this->answer(1.0, 'First.'), $this->answer(1.0, 'Second.'),
        ));
        [$a, $c] = [$this->plexus->thread('kept', 'a'), $this->plexus->thread('kept', 'c')];
        $given = ['run' => 5, 'score' => 2.0, 'inner' => []];
        foreach ([$a, $c] as $thread) {
            $this->say($thread, 'Write to Ann.');
            $this->plexus->entry($thread, 'note', 'Asked.', 'Answered.', $given);
            $this->say($thread, 'And to Bob?');
        }
        $this->assertSame(1.0, $this->storedOutput(Run::where('thread_id', $c->getKey())->orderBy('id')->first())->structured->score);
        $this->rewriteAsEarlier($c);
        $this->assertSame(1, $this->storedOutput(Run::where('thread_id', $c->getKey())->orderBy('id')->first())->structured->score);

        $texts = fn (Thread $thread) => array_map(
            fn (array $turn) => array_diff_key($turn, ['run_id' => 1, 'at' => 1]),
            History::record($thread),
        );
        $recordA = $texts($a);
        $this->assertSame($recordA, $texts($c));
        $this->assertSame(['run', 'note', 'run'], array_column($recordA, 'kind'));
        $this->assertSame(['Write to Ann.', 'Asked.', 'And to Bob?'], array_column($recordA, 'asked'));
        $this->assertSame('First.', $recordA[0]['answered']);
        $this->assertSameStored($given, $recordA[1]['data']);
        $this->assertSame(2.0, History::record($c)[1]['data']['score']);
        $this->assertSame(5, History::record($c)[1]['data']['run']);
        $this->assertSame(History::thread($a), History::thread($c));
    }
}
