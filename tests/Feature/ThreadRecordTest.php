<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\History;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class ThreadRecordTest extends TestCase
{
    use RefreshDatabase;
    use WithoutSkillsMigration;

    private Version $version;

    private Thread $thread;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->plexus()->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->version->flow->update(['active_version_id' => $this->version->getKey()]);
        $this->thread = $this->plexus()->thread('decide', 'user-42');
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    private function ran(string $status, ?string $asked, ?string $answered, ?Thread $thread = null): Run
    {
        return Run::create([
            'flow_id' => $this->version->flow_id,
            'version_id' => $this->version->getKey(),
            'thread_id' => ($thread ?? $this->thread)->getKey(),
            'status' => $status,
            'triggered_by' => 'chat',
            'input' => $asked === null ? null : ['text' => $asked],
            'output' => $answered === null ? null : ['text' => $answered],
            'started_at' => '2026-12-06 10:00:00',
        ]);
    }

    private function entry(string $kind, ?int $after, ?string $asked = null, ?string $answered = null, array $data = []): ThreadEntry
    {
        return ThreadEntry::create([
            'thread_id' => $this->thread->getKey(),
            'kind' => $kind,
            'asked' => $asked,
            'answered' => $answered,
            'data' => $data === [] ? null : $data,
            'after_run_id' => $after,
        ]);
    }

    /** @return list<string> */
    private function order(?Thread $thread = null): array
    {
        return array_map(
            fn (array $turn) => $turn['kind'] === 'run' ? 'run:'.$turn['asked'] : $turn['kind'],
            History::record($thread ?? $this->thread),
        );
    }

    public function test_the_record_orders_runs_and_entries_by_the_run_each_followed_with_no_clock()
    {
        $one = $this->ran('done', 'one', 'a');
        $this->entry('dropped', $one->getKey());
        $two = $this->ran('done', 'two', 'b');
        $this->entry('sent', $two->getKey());
        $this->entry('sent2', $two->getKey());
        $this->entry('first', null);
        // Written in the same second as the run it comes before, and the one it comes after: only the run names the place.
        $this->entry('early', null);

        $this->assertSame(['first', 'early', 'run:one', 'dropped', 'run:two', 'sent', 'sent2'], $this->order());
    }

    public function test_an_entry_whose_run_was_pruned_follows_the_newest_remaining_run_before_it_or_comes_first()
    {
        $one = $this->ran('done', 'one', 'a');
        $gone = $this->ran('done', 'gone', 'b');
        $three = $this->ran('done', 'three', 'c');
        $this->entry('lost', $gone->getKey());
        $this->entry('after_three', $three->getKey());
        $this->entry('before_all', 0);
        $this->entry('after_one', $one->getKey());
        $gone->delete();

        $this->assertSame(['before_all', 'run:one', 'lost', 'after_one', 'run:three', 'after_three'], $this->order());
    }

    public function test_a_failed_run_has_no_answer_and_a_running_run_is_in_the_record_with_its_status()
    {
        $this->ran('failed', 'broke', null);
        $running = $this->ran('running', 'now', null);

        $record = History::record($this->thread);

        $this->assertSame('failed', $record[0]['status']);
        $this->assertSame('broke', $record[0]['asked']);
        $this->assertNull($record[0]['answered']);
        $this->assertSame(['run', $running->getKey(), 'running', 'now', null], [
            $record[1]['kind'], $record[1]['run_id'], $record[1]['status'], $record[1]['asked'], $record[1]['answered'],
        ]);
    }

    public function test_a_run_turn_and_an_entry_turn_have_their_shapes()
    {
        $run = $this->ran('done', 'Hi', 'Hello.');
        $entry = $this->entry('sent', $run->getKey(), 'q', 'a', ['to' => 'user-42']);

        $record = History::record($this->thread);

        $this->assertSame(['kind', 'run_id', 'status', 'asked', 'answered', 'at'], array_keys($record[0]));
        $this->assertSame(['run', $run->getKey(), 'done', 'Hi', 'Hello.'], array_slice(array_values($record[0]), 0, 5));
        $this->assertSame($run->started_at->toIso8601String(), $record[0]['at']);
        $this->assertSame(['kind', 'asked', 'answered', 'data', 'at'], array_keys($record[1]));
        $this->assertSame(['sent', 'q', 'a', ['to' => 'user-42']], array_slice(array_values($record[1]), 0, 4));
        $this->assertSame($entry->created_at->toIso8601String(), $record[1]['at']);
    }

    public function test_an_entry_with_no_data_has_an_empty_one()
    {
        $this->entry('note', null, 'x');

        $this->assertSame([], History::record($this->thread)[0]['data']);
    }

    public function test_a_thread_with_only_entries_and_an_empty_thread()
    {
        $this->entry('note', null, 'x');
        $this->entry('other', null, 'y');

        $this->assertSame(['note', 'other'], $this->order());
        $this->assertSame([], History::record($this->plexus()->thread('decide', 'user-43')));
    }

    public function test_the_after_run_id_is_an_integer_on_every_driver()
    {
        $run = $this->ran('done', 'one', 'a');
        $entry = $this->entry('note', $run->getKey());

        $this->assertSame($run->getKey(), ThreadEntry::find($entry->getKey())->after_run_id);
    }

    public function test_the_record_of_another_thread_is_not_read_and_nothing_is_written()
    {
        $this->ran('done', 'mine', 'a');
        $other = $this->plexus()->thread('decide', 'user-43');
        $this->ran('done', 'theirs', 'b', $other);
        $runs = Run::count();
        $entries = ThreadEntry::count();

        $this->assertSame(['run:mine'], $this->order());
        $this->assertSame($runs, Run::count());
        $this->assertSame($entries, ThreadEntry::count());
    }

    public function test_the_default_thread_history_is_the_same_with_entries_as_without()
    {
        $run = $this->ran('done', 'Hi', 'Hello.');
        $this->thread->messages()->create(['run_id' => $run->getKey(), 'role' => 'user', 'text' => 'Hi']);
        $this->thread->messages()->create(['run_id' => $run->getKey(), 'role' => 'assistant', 'text' => 'Hello.']);
        $without = History::thread($this->thread);

        $this->entry('refused', $run->getKey(), 'Again', 'Slow down.', ['reason' => 'rate']);
        $this->entry('sent', null, 'x');

        $this->assertSame([['role' => 'user', 'text' => 'Hi'], ['role' => 'assistant', 'text' => 'Hello.']], $without);
        $this->assertSame($without, History::thread($this->thread));
    }

    public function test_a_registered_history_builder_that_reads_the_record_is_given_the_entries()
    {
        $run = $this->ran('done', 'Hi', 'Hello.');
        $this->entry('sent', $run->getKey(), null, 'A mail went out.');
        $this->app->make(Registry::class)->history('whole', function (Thread $thread, RunContext $context) {
            $messages = [];
            foreach (History::record($thread) as $turn) {
                foreach ([['user', $turn['asked']], ['assistant', $turn['answered']]] as [$role, $text]) {
                    if ($text !== null) {
                        $messages[] = ['role' => $role, 'text' => $text];
                    }
                }
            }

            return $messages;
        });
        $fake = new FakeCaller(new AgentResult('ok', null, [], 'stop', new Usage('anthropic', 'm1', 1, 1)));
        $this->app->instance(Caller::class, $fake);

        $node = $this->app->make(Registry::class)->nodeType('agent');
        $context = new RunContext(['text' => 'next']);
        $context->version = $this->version;
        $context->thread = $this->thread;
        $node->run(['instructions' => 'x', 'history' => 'whole'], $context);

        $this->assertSame([
            ['role' => 'user', 'text' => 'Hi'],
            ['role' => 'assistant', 'text' => 'Hello.'],
            ['role' => 'assistant', 'text' => 'A mail went out.'],
        ], $fake->specs[0]->messages);
    }

    // The spec's signature, `record(Thread $thread)`: the keyed form the dashboard reads, and the text of a run's side,
    // are no part of the class a host builds with.
    public function test_the_record_is_read_by_the_thread_alone_and_history_names_nothing_else_new()
    {
        $methods = array_map(fn (\ReflectionMethod $method) => $method->getName(), (new \ReflectionClass(History::class))->getMethods(\ReflectionMethod::IS_PUBLIC));
        sort($methods);

        $this->assertSame(['loaded', 'record', 'thread'], $methods);
        $this->assertSame(['thread'], array_map(fn (\ReflectionParameter $parameter) => $parameter->getName(), (new \ReflectionMethod(History::class, 'record'))->getParameters()));
    }

    // A run's error, a long text the record never shows, is not read with it.
    public function test_the_record_reads_only_the_run_columns_it_shows()
    {
        $this->ran('done', 'one', 'a');

        DB::flushQueryLog();
        DB::enableQueryLog();
        History::record($this->thread);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $runs = array_values(array_filter($queries, fn (string $sql) => preg_match('/ from \W*plexus_runs\W/', $sql) === 1));
        $this->assertCount(1, $runs);
        $this->assertStringNotContainsString('*', $runs[0]);
        $this->assertStringNotContainsString('error', $runs[0]);
    }
}
