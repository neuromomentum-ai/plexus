<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\WithoutThreadEntriesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class ThreadsEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WithoutThreadEntriesMigration;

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
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
    }

    /** @param array<string, mixed>|null $meta */
    private function thread(?string $key = null, string $began = '2026-12-01 09:00:00', ?array $meta = null): Thread
    {
        return Thread::create(['flow_id' => $this->version->flow_id, 'thread_key' => $key, 'meta' => $meta, 'created_at' => $began, 'updated_at' => $began]);
    }

    /** @param array<string, mixed> $attributes */
    private function ran(Thread $thread, string $at, ?string $asked = 'Hello', ?string $answered = 'Hi', array $attributes = []): Run
    {
        return Run::create($attributes + [
            'flow_id' => $this->version->flow_id,
            'version_id' => $this->version->getKey(),
            'thread_id' => $thread->getKey(),
            'triggered_by' => 'chat',
            'status' => 'done',
            'input' => $asked === null ? [] : ['text' => $asked],
            'output' => $answered === null ? null : ['text' => $answered],
            'started_at' => $at,
        ]);
    }

    /** @param array<string, mixed>|null $data */
    private function entry(Thread $thread, string $kind, string $at, ?int $after = null, ?string $asked = null, ?string $answered = null, ?array $data = null): ThreadEntry
    {
        return ThreadEntry::create(['thread_id' => $thread->getKey(), 'kind' => $kind, 'asked' => $asked, 'answered' => $answered, 'data' => $data, 'after_run_id' => $after, 'created_at' => $at]);
    }

    /** @return list<string|null> */
    private function keys(string $query = ''): array
    {
        return array_column($this->getJson('/plexus/api/flows/decide/threads'.$query)->assertOk()->json('threads'), 'key');
    }

    public function test_the_flow_answer_has_a_box_of_the_conversations(): void
    {
        $this->assertSame(['count' => 0, 'refused' => 0, 'latest' => []], $this->getJson('/plexus/api/flows/decide')->assertOk()->json('threads_box'));

        $a = $this->thread('user-a');
        $this->ran($a, '2026-12-02 10:00:00');
        $b = $this->thread('user-b');
        $ranB = $this->ran($b, '2026-12-03 10:00:00');
        $this->entry($b, 'refused', '2026-12-05 10:00:00', $ranB->getKey(), 'Hello?', 'Closed.', ['reason' => 'budget']);
        $c = $this->thread('user-c');
        $this->ran($c, '2026-12-04 10:00:00');
        $d = $this->thread('user-d');
        $this->ran($d, '2026-12-06 10:00:00');
        // Held by no run or entry, and one an evaluation played on: neither is a conversation.
        $this->thread('user-empty');
        $evaluated = $this->thread('played', '2026-12-01 09:00:00', ['evaluation' => 7]);
        $this->ran($evaluated, '2026-12-07 10:00:00');

        $box = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('threads_box');
        $this->assertSame(4, $box['count']);
        $this->assertSame(1, $box['refused']);
        $this->assertSame(['user-d', 'user-b', 'user-c'], array_column($box['latest'], 'key'));
        $this->assertSame(['id', 'key', 'began', 'last', 'turns', 'refused', 'last_said'], array_keys($box['latest'][1]));
        $this->assertSame([$b->getKey(), 2, 1, 'Hello?'], [$box['latest'][1]['id'], $box['latest'][1]['turns'], $box['latest'][1]['refused'], $box['latest'][1]['last_said']]);
    }

    public function test_the_list_is_newest_first_by_the_last_turn_whether_a_run_or_an_entry(): void
    {
        $this->ran($this->thread('old'), '2026-12-02 10:00:00');
        $entried = $this->thread('entried');
        $this->ran($entried, '2026-12-01 10:00:00');
        $this->entry($entried, 'note', '2026-12-04 10:00:00');
        $this->ran($this->thread('fresh'), '2026-12-03 10:00:00');
        // The same last turn: the greater thread id comes first.
        $tie = [$this->thread('tie-1'), $this->thread('tie-2')];
        foreach ($tie as $thread) {
            $this->ran($thread, '2026-12-03 09:00:00');
        }
        usort($tie, fn (Thread $x, Thread $y) => strcmp($y->getKey(), $x->getKey()));

        $this->assertSame(['entried', 'fresh', $tie[0]->thread_key, $tie[1]->thread_key, 'old'], $this->keys());
        $answer = $this->getJson('/plexus/api/flows/decide/threads')->json();
        $this->assertSame([1, 1, 5], [$answer['page'], $answer['pages'], $answer['total']]);
        $this->assertSame('2026-12-04T10:00:00+00:00', $answer['threads'][0]['last']);
        $this->assertSame('2026-12-01T09:00:00+00:00', $answer['threads'][0]['began']);
    }

    public function test_fifty_to_a_page(): void
    {
        foreach (range(1, 51) as $n) {
            $this->ran($this->thread('u-'.$n), '2026-12-02 10:00:00');
        }

        $first = $this->getJson('/plexus/api/flows/decide/threads')->assertOk()->json();
        $this->assertSame([50, 2, 51], [count($first['threads']), $first['pages'], $first['total']]);
        $second = $this->getJson('/plexus/api/flows/decide/threads?page=2')->assertOk()->json();
        $this->assertSame([1, 2], [count($second['threads']), $second['page']]);
    }

    public function test_the_list_is_filtered_by_key_refusals_and_the_day_of_the_last_turn(): void
    {
        $this->ran($this->thread('user-a'), '2026-12-02 10:00:00');
        $b = $this->thread('user-b');
        $this->ran($b, '2026-12-03 23:59:59');
        $this->entry($b, 'refused', '2026-12-03 23:59:59', null, 'x', 'y');
        $this->ran($this->thread('user-c'), '2026-12-04 00:00:00');

        $this->assertSame(['user-b'], $this->keys('?key=user-b'));
        $this->assertSame([], $this->keys('?key=user'));
        $this->assertSame(['user-b'], $this->keys('?refused=1'));
        $this->assertSame(['user-c', 'user-b'], $this->keys('?from=2026-12-03'));
        $this->assertSame(['user-b', 'user-a'], $this->keys('?to=2026-12-03'));
        $this->assertSame(['user-b'], $this->keys('?from=2026-12-03&to=2026-12-03'));
        $this->assertSame(['user-c', 'user-b', 'user-a'], $this->keys('?key=&from='));
    }

    public function test_a_bad_value_answers_422_with_a_sentence_and_an_unknown_flow_404(): void
    {
        foreach ([
            '?refused=2' => 'refused must be 1.',
            '?from=yesterday' => 'from must be a date as YYYY-MM-DD.',
            '?to=2026-02-30' => 'to must be a date as YYYY-MM-DD.',
            '?page=0' => 'page must be a whole number of 1 or more.',
            '?page=x' => 'page must be a whole number of 1 or more.',
            '?key[]=a' => 'key must be text.',
        ] as $query => $sentence) {
            $this->getJson('/plexus/api/flows/decide/threads'.$query)->assertStatus(422)->assertJson(['message' => $sentence]);
        }
        $this->getJson('/plexus/api/flows/nothing/threads')->assertNotFound();
    }

    public function test_the_last_said_is_the_last_asked_else_the_last_answered_cut_to_two_hundred(): void
    {
        $a = $this->thread('asked');
        $this->ran($a, '2026-12-02 10:00:00', 'First', 'One');
        $this->ran($a, '2026-12-02 11:00:00', str_repeat('é', 250), 'Two');
        $this->entry($a, 'refused', '2026-12-02 12:00:00', null, null, 'Refusal');
        $this->ran($this->thread('answered'), '2026-12-02 10:00:00', null, 'Only an answer');
        $this->ran($this->thread('nothing-said'), '2026-12-02 10:00:00', null, null);

        $said = collect($this->getJson('/plexus/api/flows/decide/threads')->json('threads'))->pluck('last_said', 'key');
        $this->assertSame(str_repeat('é', 200), $said['asked']);
        $this->assertSame('Only an answer', $said['answered']);
        $this->assertNull($said['nothing-said']);
    }

    public function test_an_entry_after_the_newest_run_supplies_the_last_said(): void
    {
        $thread = $this->thread('entried');
        $run = $this->ran($thread, '2026-12-02 10:00:00', 'First', 'One');
        $this->entry($thread, 'refused', '2026-12-02 11:00:00', $run->getKey(), 'Asked after', null);
        // One before the run it followed is pruned, and another with no run to follow, are placed as the record places them.
        $this->entry($thread, 'note', '2026-12-02 12:00:00', $run->getKey() + 100, null, 'Said last');
        $this->ran($this->thread('only-entries'), '2026-12-02 09:00:00', null, null);
        $bare = $this->thread('bare');
        $this->entry($bare, 'note', '2026-12-02 12:00:00', null, 'Early ask', 'Early answer');
        $this->entry($bare, 'note', '2026-12-02 12:30:00', 999, null, 'Later answer');

        $said = collect($this->getJson('/plexus/api/flows/decide/threads')->json('threads'))->pluck('last_said', 'key');
        $this->assertSame('Asked after', $said['entried']);
        $this->assertSame('Early ask', $said['bare']);
        $this->assertNull($said['only-entries']);
    }

    public function test_when_the_newest_run_asked_nothing_an_earlier_ask_or_else_the_last_answer_is_said(): void
    {
        $a = $this->thread('earlier-ask');
        $this->ran($a, '2026-12-02 10:00:00', 'Early question', 'One');
        $this->ran($a, '2026-12-02 11:00:00', null, 'Two');
        $b = $this->thread('no-ask');
        $this->ran($b, '2026-12-02 10:00:00', null, 'One');
        $this->ran($b, '2026-12-02 11:00:00', null, 'Two');

        $said = collect($this->getJson('/plexus/api/flows/decide/threads')->json('threads'))->pluck('last_said', 'key');
        $this->assertSame('Early question', $said['earlier-ask']);
        $this->assertSame('Two', $said['no-ask']);
    }

    public function test_the_lists_queries_do_not_grow_with_its_rows_or_their_runs(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/plexus/api/flows/decide/threads')->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $first = $this->thread('one');
        $this->ran($first, '2026-12-02 10:00:00');
        $this->entry($first, 'refused', '2026-12-02 11:00:00', null, 'x', 'y');
        $small = $count();

        foreach (range(1, 20) as $n) {
            $thread = $this->thread('many-'.$n);
            foreach (range(1, 6) as $m) {
                $this->ran($thread, '2026-12-02 1'.($m % 10).':00:00', 'q'.$m, 'a'.$m);
            }
            $this->entry($thread, 'note', '2026-12-03 10:00:00', null, 'e', 'f');
        }

        $this->assertSame($small, $count());
    }

    // A thread's newest run and newest entry are each read once per thread, for the order and the days alike; the box's
    // counts ask only whether a thread holds a run or an entry, and read no time at all.
    public function test_each_newest_turn_is_read_once_and_the_boxs_counts_read_none(): void
    {
        $thread = $this->thread('user-a');
        $run = $this->ran($thread, '2026-12-02 10:00:00');
        $this->entry($thread, 'refused', '2026-12-02 11:00:00', $run->getKey(), 'x', 'y');

        $logged = function (string $url): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return $queries;
        };

        foreach ([...$logged('/plexus/api/flows/decide'), ...$logged('/plexus/api/flows/decide/threads?from=2026-12-01&to=2026-12-31'), ...$logged('/plexus/api/threads/'.$thread->getKey())] as $sql) {
            $this->assertLessThanOrEqual(1, substr_count($sql, 'max(started_at)'), $sql);
            $this->assertLessThanOrEqual(1, substr_count($sql, 'max(created_at)'), $sql);
        }
        $counts = array_values(array_filter($logged('/plexus/api/flows/decide'), fn (string $sql) => preg_match('/aggregate\W* from \W*\w*plexus_threads\W/', $sql) === 1));
        $this->assertCount(2, $counts);
        foreach ($counts as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('case', $sql);
            $this->assertStringNotContainsStringIgnoringCase('max(', $sql);
        }
    }

    public function test_a_conversation_has_its_totals_and_its_turns_in_order(): void
    {
        $thread = $this->thread('user-42');
        $first = $this->ran($thread, '2026-12-02 10:00:00', 'Hello', 'Hi', ['tag' => 'vip', 'duration_ms' => 1200, 'cost_usd' => '0.001500', 'output' => ['text' => 'Hi', 'ended_at' => '2026-12-02T10:00:01+00:00']]);
        $refused = $this->entry($thread, 'refused', '2026-12-02 10:30:00', $first->getKey(), 'Again', 'Closed.', ['reason' => 'budget']);
        $second = $this->ran($thread, '2026-12-02 11:00:00', 'Later', 'Yes', ['cost_usd' => '0.000500']);
        $note = $this->entry($thread, 'note', '2026-12-02 11:30:00', $second->getKey());

        $answer = $this->getJson('/plexus/api/threads/'.$thread->getKey())->assertOk()->json();

        $this->assertSame(
            ['id' => $thread->getKey(), 'key' => 'user-42', 'flow' => ['slug' => 'decide', 'name' => Flow::find($this->version->flow_id)->name], 'began' => '2026-12-01T09:00:00+00:00', 'last' => '2026-12-02T11:30:00+00:00', 'runs' => 2, 'refused' => 1, 'entries' => 1, 'cost_usd' => '0.002000'],
            $answer['thread'],
        );
        $this->assertSame(['run:'.$first->getKey(), 'entry:'.$refused->getKey(), 'run:'.$second->getKey(), 'entry:'.$note->getKey()], array_column($answer['turns'], 'key'));
        $this->assertSame(['run', 'refused', 'run', 'note'], array_column($answer['turns'], 'kind'));
        $run = $answer['turns'][0];
        $this->assertSame([$first->getKey(), 'done', 'Hello', 'Hi', $this->version->number, '2026-12-02T10:00:01+00:00', 'vip', 1200, '0.001500'], [$run['run_id'], $run['status'], $run['asked'], $run['answered'], $run['version'], $run['ended_at'], $run['tag'], $run['duration_ms'], $run['cost_usd']]);
        $this->assertSame(['reason' => 'budget'], $answer['turns'][1]['data']);
        $this->assertNull($answer['earlier']);
        config(['plexus.retention_days' => null]);
        $this->assertNull($this->getJson('/plexus/api/threads/'.$thread->getKey())->json('retention_days'));
        config(['plexus.retention_days' => 90]);
        $this->assertSame(90, $this->getJson('/plexus/api/threads/'.$thread->getKey())->json('retention_days'));
    }

    // Fails without: retention_days read with PositiveInt in ThreadResource, so 0 or '' is null, kept for ever, as prune does
    public function test_a_retention_of_zero_or_empty_is_said_as_none_as_prune_keeps_everything(): void
    {
        $thread = $this->thread('user-42');

        foreach ([0, '', '0', -5] as $days) {
            config(['plexus.retention_days' => $days]);
            $this->assertNull($this->getJson('/plexus/api/threads/'.$thread->getKey())->json('retention_days'), var_export($days, true));
        }
        config(['plexus.retention_days' => '30']);
        $this->assertSame(30, $this->getJson('/plexus/api/threads/'.$thread->getKey())->json('retention_days'));
    }

    public function test_a_run_turn_says_why_it_failed_and_a_done_one_says_null(): void
    {
        $thread = $this->thread('user-42');
        $done = $this->ran($thread, '2026-12-02 10:00:00');
        $failed = $this->ran($thread, '2026-12-02 11:00:00', 'Hello', null, ['status' => 'failed', 'failure' => 'provider']);

        $turns = $this->getJson('/plexus/api/threads/'.$thread->getKey())->assertOk()->json('turns');
        $this->assertSame([[$done->getKey(), null], [$failed->getKey(), 'provider']], array_map(fn (array $turn) => [$turn['run_id'], $turn['failure']], $turns));
    }

    public function test_the_newest_fifty_turns_are_shown_and_earlier_ones_by_a_turn_key(): void
    {
        $thread = $this->thread('long');
        $runs = [];
        foreach (range(1, 120) as $n) {
            $runs[] = $this->ran($thread, '2026-12-02 10:00:00', 'q'.$n, 'a'.$n)->getKey();
        }
        $keys = fn (array $ids) => array_map(fn (int $id) => 'run:'.$id, $ids);
        $url = '/plexus/api/threads/'.$thread->getKey();

        $page = $this->getJson($url)->assertOk()->json();
        $this->assertSame($keys(array_slice($runs, 70)), array_column($page['turns'], 'key'));
        $this->assertSame('run:'.$runs[70], $page['earlier']);
        $this->assertSame(120, $page['thread']['runs']);

        $before = $this->getJson($url.'?before='.$page['earlier'])->assertOk()->json();
        $this->assertSame($keys(array_slice($runs, 20, 50)), array_column($before['turns'], 'key'));
        $this->assertSame('run:'.$runs[20], $before['earlier']);

        $last = $this->getJson($url.'?before='.$before['earlier'])->assertOk()->json();
        $this->assertSame($keys(array_slice($runs, 0, 20)), array_column($last['turns'], 'key'));
        $this->assertNull($last['earlier']);
    }

    public function test_a_bad_cursor_answers_422_and_an_unknown_conversation_404(): void
    {
        $thread = $this->thread('user-42');
        $run = $this->ran($thread, '2026-12-02 10:00:00')->getKey();
        $url = '/plexus/api/threads/'.$thread->getKey();

        foreach (['nonsense', 'run:abc', 'run:999999999', 'entry:1', 'run:1:2', 'run:99999999999999999999', 'run:00'.$run] as $before) {
            $this->getJson($url.'?before='.$before)->assertStatus(422)->assertJson(['message' => 'before must be the key of a turn of this conversation.']);
        }
        $this->getJson($url.'?before[]=run:1')->assertStatus(422);

        $this->getJson('/plexus/api/threads/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->getJson('/plexus/api/threads/not-an-id')->assertNotFound();

        // One whose flow is gone, as a database that does not enforce the foreign key would leave it: SQLite can
        // defer the check to a commit this test never makes.
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
            DB::table('plexus_threads')->where('id', $thread->getKey())->update(['flow_id' => 987654]);
            $this->getJson($url)->assertNotFound();
        }
    }

    // Fails without: a newline after a turn's key is trimmed from the address before the key is read.
    public function test_a_turn_key_with_a_newline_after_it_is_read_as_the_key(): void
    {
        $thread = $this->thread('user-42');
        $this->ran($thread, '2026-12-02 10:00:00');
        $second = $this->ran($thread, '2026-12-02 10:01:00')->getKey();

        $this->getJson('/plexus/api/threads/'.$thread->getKey().'?before=run:'.$second.'%0A')->assertOk()->assertJsonCount(1, 'turns');
    }

    public function test_an_evaluations_thread_is_no_conversation_of_the_list_yet_opens_by_its_id(): void
    {
        $played = $this->thread(null, '2026-12-01 09:00:00', ['evaluation' => 3]);
        $this->ran($played, '2026-12-02 10:00:00');

        $this->assertSame([], $this->keys());
        $this->assertSame(0, $this->getJson('/plexus/api/flows/decide')->json('threads_box.count'));
        $this->getJson('/plexus/api/threads/'.$played->getKey())->assertOk()->assertJsonPath('thread.runs', 1);
    }

    // A host that pulled the code and has not run the entries' migration: the flow's page has no box, and its
    // conversations are read by their runs alone, as a thread with no entry is read.
    public function test_a_host_that_has_not_run_the_entries_migration_reads_its_conversations_by_their_runs(): void
    {
        $seen = $this->withoutThreadEntriesMigration(function () {
            $thread = $this->thread('user-a');
            $run = $this->ran($thread, '2026-12-02 10:00:00', 'Hello', 'Hi');
            $this->thread('user-empty');

            $flow = $this->getJson('/plexus/api/flows/decide')->assertOk()->json();
            $list = $this->getJson('/plexus/api/flows/decide/threads?from=2026-12-02&to=2026-12-02')->assertOk()->json();
            $shown = $this->getJson('/plexus/api/threads/'.$thread->getKey())->assertOk()->json();

            return [
                array_key_exists('threads_box', $flow) ? $flow['threads_box'] : 'absent',
                array_map(fn (array $row) => [$row['key'], $row['last'], $row['turns'], $row['refused'], $row['last_said']], $list['threads']),
                $this->keys('?refused=1'),
                [$shown['thread']['runs'], $shown['thread']['refused'], $shown['thread']['entries'], $shown['thread']['last']],
                array_column($shown['turns'], 'key'),
                'run:'.$run->getKey(),
            ];
        });

        $this->assertNull($seen[0]);
        $this->assertSame([['user-a', '2026-12-02T10:00:00+00:00', 1, 0, 'Hello']], $seen[1]);
        $this->assertSame([], $seen[2]);
        $this->assertSame([1, 0, 0, '2026-12-02T10:00:00+00:00'], $seen[3]);
        $this->assertSame([$seen[5]], $seen[4]);
    }

    public function test_a_runs_answer_names_its_threads_key(): void
    {
        $run = $this->ran($this->thread('user-42'), '2026-12-02 10:00:00');
        $this->assertSame('user-42', $this->getJson('/plexus/api/runs/'.$run->getKey())->json('run.thread.key'));

        $keyless = $this->thread(null);
        $other = $this->ran($keyless, '2026-12-02 10:00:00');
        $this->assertNull($this->getJson('/plexus/api/runs/'.$other->getKey())->json('run.thread.key'));
        $this->assertSame($keyless->getKey(), $this->getJson('/plexus/api/runs/'.$other->getKey())->json('run.thread.id'));
    }
}
