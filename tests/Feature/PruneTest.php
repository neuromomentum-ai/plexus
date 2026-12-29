<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Checks;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Exceptions\CannotActivate;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutFailureMailsMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutQueuedMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutThreadEntriesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PruneTest extends TestCase
{
    use RefreshDatabase;
    use WithoutChainMigration;
    use WithoutFailureMailsMigration;
    use WithoutQueuedMigration;
    use WithoutThreadEntriesMigration;

    private Version $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function ran(string $status, $startedAt): Run
    {
        $run = Run::create([
            'flow_id' => $this->version->flow_id,
            'version_id' => $this->version->getKey(),
            'triggered_by' => 'api',
            'status' => $status,
            'input' => [],
            'started_at' => $startedAt,
        ]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'start', 'type' => 'trigger.chat', 'started_at' => $startedAt]);

        return $run;
    }

    /** A row a queue made: asked for at $startedAt, with no step. */
    private function asked(string $status, $startedAt): Run
    {
        return Run::create([
            'flow_id' => $this->version->flow_id,
            'version_id' => $this->version->getKey(),
            'triggered_by' => 'manual',
            'status' => $status,
            'input' => [],
            'queued_at' => $startedAt,
            'started_at' => $startedAt,
        ]);
    }

    /** Runs $change once, right after the first select of plexus_runs that is bound to $status has been read. */
    private function afterTheSelectOf(string $status, callable $change): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $status, $change) {
            if ($done || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'plexus_runs') || ! in_array($status, $query->bindings, true)) {
                return;
            }
            $done = true;
            $change();
        });
    }

    private function thread($createdAt): Thread
    {
        $thread = Thread::create(['flow_id' => $this->version->flow_id]);
        $thread->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();

        return $thread;
    }

    private function message(Thread $thread, $createdAt): Message
    {
        $message = $thread->messages()->create(['role' => 'user', 'text' => 'hi']);
        $message->forceFill(['created_at' => $createdAt])->save();

        return $message;
    }

    public function test_a_run_left_running_is_marked_abandoned_and_keeps_its_steps()
    {
        $old = $this->ran('running', now()->subMinutes(16));
        $young = $this->ran('running', now()->subMinutes(14));
        $done = $this->ran('done', now()->subHour());

        $this->artisan('plexus:prune')->expectsOutput('Marked 1 abandoned run(s).')->assertExitCode(0);

        $old->refresh();
        $this->assertSame('failed', $old->status);
        $this->assertSame('limit', $old->failure);
        $this->assertSame('The run was abandoned.', $old->error);
        $this->assertNotNull($old->finished_at);
        $this->assertSame(1, $old->steps()->count());
        $this->assertSame('running', $young->fresh()->status);
        $this->assertSame('done', $done->fresh()->status);
    }

    public function test_runs_older_than_the_retention_go_with_their_steps()
    {
        config(['plexus.retention_days' => 30]);
        $outside = $this->ran('done', now()->subDays(30)->subMinute());
        $inside = $this->ran('done', now()->subDays(30)->addMinute());

        $this->artisan('plexus:prune')->expectsOutput('Deleted 1 run(s) with their steps.')->assertExitCode(0);

        $this->assertNull(Run::find($outside->getKey()));
        $this->assertSame(0, $outside->steps()->count());
        $this->assertNotNull(Run::find($inside->getKey()));
        $this->assertSame(1, $inside->steps()->count());
    }

    public function test_pruning_a_run_removes_its_steps_inputs()
    {
        config(['plexus.retention_days' => 30]);
        $run = $this->ran('done', now()->subDays(31));
        $step = $run->steps()->first();
        $step->update(['input' => ['prompt' => 'a person wrote this']]);

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertNull(Step::find($step->getKey()));
        $this->assertSame(0, DB::table('plexus_steps')->whereNotNull('input')->count());
    }

    // Fails without: the delete of plexus_halts in Prune, before the one of plexus_runs
    public function test_a_runs_kept_states_are_deleted_before_it()
    {
        config(['plexus.retention_days' => 30]);
        $run = $this->ran('failed', now()->subDays(31));
        $run->halts()->create(['flow_id' => $run->flow_id, 'place' => 'step']);
        $deletes = [];
        DB::listen(function (QueryExecuted $query) use (&$deletes) {
            if (preg_match('/^delete from .(plexus_halts|plexus_runs)./', $query->sql, $table) === 1) {
                $deletes[] = $table[1];
            }
        });

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertSame(['plexus_halts', 'plexus_runs'], array_slice($deletes, 0, 2));
        $this->assertSame(0, Halt::query()->count());
    }

    public function test_messages_and_empty_threads_older_than_the_retention_are_deleted()
    {
        config(['plexus.retention_days' => 30]);
        $line = now()->subDays(30);
        $keeper = $this->thread($line->copy()->subDays(5));
        $this->message($keeper, $line->copy()->addMinute());
        $this->message($keeper, $line->copy()->subMinute());
        $emptyOld = $this->thread($line->copy()->subMinute());
        $emptyNew = $this->thread($line->copy()->addMinute());

        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 1 message(s).')
            ->expectsOutput('Deleted 1 thread(s).')
            ->assertExitCode(0);

        $this->assertSame(1, $keeper->messages()->count());
        $this->assertNotNull(Thread::find($keeper->getKey()), 'A thread that holds a message stays.');
        $this->assertNull(Thread::find($emptyOld->getKey()));
        $this->assertNotNull(Thread::find($emptyNew->getKey()));
    }

    public function test_a_thread_whose_messages_all_go_is_deleted_by_the_same_sweep()
    {
        config(['plexus.retention_days' => 30]);
        $thread = $this->thread(now()->subDays(40));
        $this->message($thread, now()->subDays(40));

        $this->artisan('plexus:prune')->expectsOutput('Deleted 1 thread(s).')->assertExitCode(0);

        $this->assertNull(Thread::find($thread->getKey()));
    }

    private function entryOf(Thread $thread, $createdAt): ThreadEntry
    {
        $entry = ThreadEntry::create(['thread_id' => $thread->getKey(), 'kind' => 'refused', 'asked' => 'hi', 'answered' => 'no']);
        $entry->forceFill(['created_at' => $createdAt])->save();

        return $entry;
    }

    public function test_entries_older_than_the_retention_are_deleted_and_counted()
    {
        config(['plexus.retention_days' => 30]);
        $line = now()->subDays(30);
        $thread = $this->thread($line->copy()->subDays(5));
        $this->entryOf($thread, $line->copy()->subMinute());
        $this->entryOf($thread, $line->copy()->subDay());
        $kept = $this->entryOf($thread, $line->copy()->addMinute());

        $this->artisan('plexus:prune')->expectsOutput('Deleted 2 entry(ies).')->assertExitCode(0);

        $this->assertSame([$kept->getKey()], ThreadEntry::pluck('id')->all());
        $this->assertNotNull(Thread::find($thread->getKey()), 'A thread that holds an entry stays.');
    }

    public function test_a_thread_with_only_old_entries_is_deleted_and_one_with_a_recent_entry_stays()
    {
        config(['plexus.retention_days' => 30]);
        $line = now()->subDays(30);
        $old = $this->thread($line->copy()->subDays(5));
        $this->entryOf($old, $line->copy()->subMinute());
        $recent = $this->thread($line->copy()->subDays(5));
        $this->entryOf($recent, $line->copy()->addMinute());

        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 1 entry(ies).')
            ->expectsOutput('Deleted 1 thread(s).')
            ->assertExitCode(0);

        $this->assertNull(Thread::find($old->getKey()));
        $this->assertNotNull(Thread::find($recent->getKey()));
        $this->assertSame(1, ThreadEntry::count());
    }

    public function test_a_null_retention_keeps_every_entry()
    {
        config(['plexus.retention_days' => null]);
        $thread = $this->thread(now()->subDays(400));
        $this->entryOf($thread, now()->subDays(400));

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertSame(1, ThreadEntry::count());
        $this->assertNotNull(Thread::find($thread->getKey()));
    }

    /** What a trigger in trial recorded at the given time. */
    private function fired($createdAt): Firing
    {
        return Firing::create([
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->getKey(), 'kind' => 'record', 'source' => 'orders',
            'event' => 'updated', 'input' => ['id' => 1], 'state' => Firing::TRIAL, 'created_at' => $createdAt,
        ]);
    }

    // Fails without: prune's deleteFirings()
    public function test_kept_firings_older_than_the_retention_are_deleted_and_counted()
    {
        $this->freezeSecond();
        config(['plexus.retention_days' => 30]);
        $line = now()->subDays(30);
        $this->fired($line->copy()->subSecond());
        $this->fired($line->copy()->subDay());
        $kept = $this->fired($line);

        $this->artisan('plexus:prune')->expectsOutput('Deleted 2 kept firings.')->assertExitCode(0);

        $this->assertSame([$kept->getKey()], Firing::pluck('id')->all());
    }

    // Fails without: handle() returning for a null retention before it calls deleteFirings()
    public function test_a_null_retention_keeps_every_firing()
    {
        config(['plexus.retention_days' => null]);
        $this->fired(now()->subDays(400));

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertSame(1, Firing::count());
    }

    // Fails without: Listener::migrated() asked before deleteFirings() reads the table
    public function test_prune_leaves_out_the_kept_firings_on_a_host_that_has_not_run_their_migration()
    {
        config(['plexus.retention_days' => 30]);

        $seen = $this->withoutChainMigration(function () {
            $old = $this->thread(now()->subDays(40));

            $this->artisan('plexus:prune')
                ->expectsOutput('Left out the kept firings until the migrations are run.')
                ->assertExitCode(0);

            return [Thread::find($old->getKey()), Schema::hasTable('plexus_firings')];
        });

        $this->assertSame([null, false], $seen, 'What comes after the firings is pruned all the same.');
    }

    public function test_an_old_thread_that_holds_a_recent_run_with_no_message_stays()
    {
        config(['plexus.retention_days' => 30]);
        $thread = $this->thread(now()->subDays(40));
        $run = $this->ran('failed', now()->subDay());
        $run->forceFill(['thread_id' => $thread->getKey()])->save();

        $this->artisan('plexus:prune')->expectsOutput('Deleted 0 thread(s).')->assertExitCode(0);

        $this->assertNotNull(Thread::find($thread->getKey()));
        $this->assertSame($thread->getKey(), $run->fresh()->thread_id);
    }

    public function test_an_old_thread_whose_only_run_is_old_goes_with_it_in_the_same_prune()
    {
        config(['plexus.retention_days' => 30]);
        $thread = $this->thread(now()->subDays(40));
        $run = $this->ran('failed', now()->subDays(35));
        $run->forceFill(['thread_id' => $thread->getKey()])->save();

        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 1 run(s) with their steps.')
            ->expectsOutput('Deleted 1 thread(s).')
            ->assertExitCode(0);

        $this->assertNull(Run::find($run->getKey()));
        $this->assertNull(Thread::find($thread->getKey()));
    }

    public function test_a_null_retention_keeps_everything_and_still_closes_abandoned_runs()
    {
        config(['plexus.retention_days' => null]);
        $old = $this->ran('done', now()->subYears(2));
        $stuck = $this->ran('running', now()->subYears(2));
        $thread = $this->thread(now()->subYears(2));

        $this->artisan('plexus:prune')->expectsOutput('Marked 1 abandoned run(s).')->assertExitCode(0);

        $this->assertNotNull(Run::find($old->getKey()));
        $this->assertSame('failed', $stuck->fresh()->status);
        $this->assertNotNull(Thread::find($thread->getKey()));
    }

    #[DataProvider('unusableRetentions')]
    public function test_a_retention_of_zero_or_empty_deletes_nothing_and_says_why($value)
    {
        // Fails without: (int) of 0, '' or 'abc' is 0, now()->subDays(0) is now, and every run is deleted
        config(['plexus.retention_days' => $value]);
        $old = $this->ran('done', now()->subYears(2));
        $recent = $this->ran('done', now()->subMinutes(1));

        $this->artisan('plexus:prune')
            ->expectsOutput('Kept everything: retention_days is not a positive whole number. Set it to null to keep everything on purpose.')
            ->assertExitCode(0);

        $this->assertNotNull(Run::find($old->getKey()));
        $this->assertNotNull(Run::find($recent->getKey()));
    }

    public static function unusableRetentions(): array
    {
        return [['0'], [0], [''], ['abc']];
    }

    #[DataProvider('unusableMinutes')]
    public function test_an_invalid_abandoned_minutes_means_fifteen($value)
    {
        // Fails without: (int) of 0 or '' is 0, and a run that started five minutes ago is closed as abandoned
        config(['plexus.abandoned_minutes' => $value]);
        $live = $this->ran('running', now()->subMinutes(5));
        $stuck = $this->ran('running', now()->subMinutes(16));

        $this->artisan('plexus:prune')->expectsOutput('Marked 1 abandoned run(s).')->assertExitCode(0);

        $this->assertSame('running', $live->fresh()->status);
        $this->assertSame('failed', $stuck->fresh()->status);
    }

    public static function unusableMinutes(): array
    {
        return [[0], ['']];
    }

    public function test_the_defaults_are_ninety_days_and_fifteen_minutes()
    {
        $this->assertSame(90, config('plexus.retention_days'));
        $this->assertSame(15, config('plexus.abandoned_minutes'));
    }

    /** An evaluation that started long ago and ended in an error, with one result from then, claimed now by a replay. */
    private function resumed(): Evaluation
    {
        $evaluation = Evaluation::create([
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->id, 'version_hash' => $this->version->hash,
            'cases_hash' => str_repeat('a', 64), 'status' => 'error', 'runs' => 1,
            'started_at' => now()->subDay(), 'finished_at' => now()->subDay(),
        ]);
        $result = $evaluation->results()->create(['case_id' => 'c', 'group' => 'g', 'run_index' => 1, 'result' => 'pass']);
        $result->forceFill(['created_at' => now()->subDay()])->save();
        // The claim replay() makes, as it makes it: the replay has stored no result yet.
        $evaluation->update(['status' => 'running', 'finished_at' => null, 'resumed_at' => now()]);

        return $evaluation;
    }

    public function test_an_evaluation_a_replay_has_just_resumed_is_not_taken_for_abandoned()
    {
        $evaluation = $this->resumed();

        $this->artisan('plexus:prune')->expectsOutput('Marked 0 abandoned evaluation(s).')->assertExitCode(0);

        $this->assertSame('running', $evaluation->fresh()->status);
    }

    public function test_a_resumed_evaluation_with_no_result_since_its_resumption_is_closed_by_prune()
    {
        $evaluation = $this->resumed();
        $this->travel(16)->minutes();

        $this->artisan('plexus:prune')->expectsOutput('Marked 1 abandoned evaluation(s).')->assertExitCode(0);

        $this->assertSame('error', $evaluation->fresh()->status);
    }

    public function test_an_evaluation_prune_closes_says_why()
    {
        $evaluation = $this->resumed();
        $this->travel(16)->minutes();

        $this->artisan('plexus:prune')->assertExitCode(0);

        $evaluation = $evaluation->fresh();
        $this->assertSame('It was abandoned: no result was stored for 15 minutes.', $evaluation->ended_because);
        $this->assertNotNull($evaluation->finished_at);
    }

    public function test_a_running_evaluation_with_a_result_five_minutes_old_is_left()
    {
        $evaluation = $this->resumed();
        $this->travel(20)->minutes();
        $evaluation->results()->create(['case_id' => 'd', 'group' => 'g', 'run_index' => 1, 'result' => 'pass'])
            ->forceFill(['created_at' => now()->subMinutes(5)])->save();

        $this->artisan('plexus:prune')->expectsOutput('Marked 0 abandoned evaluation(s).')->assertExitCode(0);

        $this->assertSame('running', $evaluation->fresh()->status);
        $this->assertNull($evaluation->fresh()->ended_because);
    }

    public function test_prune_keeps_the_evaluation_a_versions_mark_names_whatever_its_age()
    {
        $plexus = $this->app->make(Plexus::class);
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $plexus->cases('decide', ['runs' => 1] + $set);
        $decide = fn (string $kind, string $text = '') => new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
        $this->app->instance(Caller::class, new FakeCaller(
            $decide('decline'), $decide('decline'), $decide('decline'),
            $decide('answer', 'We build agent flows for Laravel.'), $decide('answer', 'A flow of 3 steps is quick.'),
        ));
        $marked = $this->app->make(Evaluator::class)->play($this->version);
        $this->version->fresh()->activate();
        // An error, so it says nothing of the version: a later counting failure would make the mark stale, and prune
        // takes a stale mark before it deletes (test_prune_takes_a_stale_mark_before_it_forgets_the_failure_...).
        $unmarked = Evaluation::create([
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->id, 'version_hash' => $this->version->hash,
            'cases_hash' => $marked->cases_hash, 'status' => 'error', 'runs' => 1, 'started_at' => now(), 'finished_at' => now(),
        ]);
        $unmarked->results()->create(['case_id' => 'c', 'group' => 'g', 'run_index' => 1, 'result' => 'warn']);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 1 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertNotNull(Evaluation::find($marked->id));
        $this->assertNull(Evaluation::find($unmarked->id));
        $this->assertSame(4, EvaluationResult::where('evaluation_id', $marked->id)->count());
        $this->assertSame(0, Run::count(), 'The runs it played may go: the results are the record.');
        $this->assertSame($marked->id, $this->version->fresh()->evaluation['evaluation']);
        $this->assertSame(4, count($plexus->export($this->version->fresh())['evaluation']['results']));
    }

    /** The decide flow's cases at one run, played rightly now: the version is passed by the evaluation returned. */
    private function playedRightly(): Evaluation
    {
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1] + $set);
        $decide = fn (string $kind, string $text = '') => new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
        $this->app->instance(Caller::class, new FakeCaller(
            $decide('decline'), $decide('decline'), $decide('decline'),
            $decide('answer', 'We build agent flows for Laravel.'), $decide('answer', 'A flow of 3 steps is quick.'),
        ));

        return $this->app->make(Evaluator::class)->play($this->version);
    }

    /** An evaluation of the version under the flow's cases now, as stored rows: it counts when it ended passed or failed. */
    private function evaluated(string $status, $startedAt, $finishedAt, ?string $casesHash = null): Evaluation
    {
        $evaluation = Evaluation::create([
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->id, 'version_hash' => $this->version->hash,
            'cases_hash' => $casesHash ?? $this->version->flow->fresh()->cases_hash, 'status' => $status, 'runs' => 1,
            'started_at' => $startedAt, 'finished_at' => $finishedAt,
        ]);
        $evaluation->results()->create(['case_id' => 'declining-1', 'group' => 'declining', 'run_index' => 1, 'result' => 'fail']);

        return $evaluation;
    }

    public function test_prune_does_not_bring_back_a_pass_that_a_later_replayed_failure_took()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));
        $first = $this->evaluated('error', now(), now());
        $this->travelTo('2026-01-02 10:00:00');
        $passed = $this->playedRightly();
        $this->assertSame($passed->id, $this->version->fresh()->evaluation['evaluation']);
        // The first evaluation, replayed: its start stays, it resumes and ends now, failed.
        $this->travelTo('2026-01-03 10:00:00');
        $first->update(['status' => 'failed', 'resumed_at' => now(), 'finished_at' => now()]);
        $first->settle($this->version->fresh());
        $this->assertNull($this->version->fresh()->passed_at);

        // 90.5 days after the first began: by its start it is past the line, by its end it is not.
        $this->travelTo('2026-04-01 22:00:00');
        $this->artisan('plexus:prune')->assertExitCode(0);

        try {
            $this->version->fresh()->activate();
            $this->fail('A pass a later failure took was brought back by prune.');
        } catch (CannotActivate $e) {
            $this->assertSame('A version that calls a model needs a passed evaluation.', $e->getMessage());
        }
        $this->assertNull($this->version->fresh()->evaluation);
        $this->assertNull($this->version->fresh()->passed_at);
        $this->assertNotNull(Evaluation::find($first->id), 'What decides is what is kept longest.');
    }

    public function test_prune_takes_a_stale_mark_before_it_forgets_the_failure_that_made_it_stale()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $passed = $this->playedRightly();
        // A failure that counts, left as a process killed between closing it and settling it would leave it.
        $failed = $this->evaluated('failed', now()->addHour(), now()->addHour());
        $this->assertSame($passed->id, $this->version->fresh()->evaluation['evaluation']);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 2 evaluation(s) with their results.')
            ->assertExitCode(0);

        $version = $this->version->fresh();
        $this->assertNull($version->evaluation);
        $this->assertNull($version->passed_at);
        $this->assertSame('draft', $version->state);
        $this->assertNull(Evaluation::find($passed->id));
        $this->assertNull(Evaluation::find($failed->id));
    }

    public function test_prune_leaves_the_mark_as_stored_when_the_flows_cases_no_longer_validate_here()
    {
        $passed = $this->playedRightly();
        $this->evaluated('failed', now()->addHour(), now()->addHour());
        $mark = $this->version->fresh()->evaluation;
        // A host check re-registered so that a stored good example fails: the cases cannot be read here.
        $this->app->make(Registry::class)->check('ends_at', fn () => 'never', ['node']);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Kept the evaluations of decide: its cases no longer validate here.')
            ->expectsOutput('Deleted 0 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertSame($mark, $this->version->fresh()->evaluation);
        $this->assertNotNull(Evaluation::find($passed->id));
    }

    public function test_prune_keeps_every_evaluation_of_a_flow_whose_cases_cannot_be_read()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $passed = $this->playedRightly();
        // A failure that counts, never settled: the mark it should have taken is stale.
        $failed = $this->evaluated('failed', now()->addHour(), now()->addHour());
        $this->app->make(Registry::class)->check('ends_at', fn () => 'never', ['node']);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Kept the evaluations of decide: its cases no longer validate here.')
            ->expectsOutput('Deleted 0 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertNotNull(Evaluation::find($passed->id));
        $this->assertNotNull(Evaluation::find($failed->id));
        $this->assertSame($passed->id, $this->version->fresh()->evaluation['evaluation']);

        // The check restored, the cases read again: the stale mark is taken, and then both may go.
        $this->app->make(Registry::class)->check('ends_at', Checks::endsAt(...), ['node'], Checks::endsAtProblems(...));
        $this->artisan('plexus:prune')
            ->doesntExpectOutputToContain('Kept the evaluations')
            ->expectsOutput('Deleted 2 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertNull($this->version->fresh()->evaluation);
        $this->assertNull(Evaluation::find($passed->id));
        $this->assertNull(Evaluation::find($failed->id));
    }

    // Fails without: a check's wrong answer while a stored set is read is a fault of the set (CaseSet::play), not a CheckThrew out of prune
    public function test_prune_keeps_the_evaluations_of_a_flow_whose_check_now_answers_true_and_goes_on()
    {
        $passed = $this->playedRightly();
        $thread = $this->thread(now());
        $this->message($thread, now());
        // A redeploy re-registers the check, and it now answers true for a pass.
        $this->app->make(Registry::class)->check('ends_at', fn () => true, ['node']);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Kept the evaluations of decide: its cases no longer validate here.')
            ->expectsOutput('Deleted 0 evaluation(s) with their results.')
            ->expectsOutputToContain('message(s).')
            ->expectsOutputToContain('thread(s).')
            ->assertExitCode(0);

        $this->assertNotNull(Evaluation::find($passed->id));
        $this->assertNull(Thread::find($thread->getKey()), 'The sweep went on past the evaluations.');
    }

    // Fails without: Evaluation::caseSetHere() asks caseSetOrProblems() instead of caseSet(), which lets the host's exception out of prune
    public function test_prune_keeps_the_evaluations_of_a_flow_whose_check_now_throws_and_goes_on()
    {
        $passed = $this->playedRightly();
        $thread = $this->thread(now());
        $this->message($thread, now());
        // A redeploy broke the check.
        $this->app->make(Registry::class)->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
        Exceptions::fake();

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Kept the evaluations of decide: its cases no longer validate here.')
            ->expectsOutput('Deleted 0 evaluation(s) with their results.')
            ->doesntExpectOutputToContain('The host broke.')
            ->assertExitCode(0);

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $this->assertNotNull(Evaluation::find($passed->id));
        $this->assertNull(Thread::find($thread->getKey()), 'The sweep went on past the evaluations.');
    }

    // Fails without: Evaluation::caseSetHere() asks caseSetOrProblems() instead of caseSet(), which lets the host's exception out of settle and reconcile
    public function test_a_settle_and_a_reconcile_leave_the_mark_as_stored_when_the_check_now_throws()
    {
        $passed = $this->playedRightly();
        $before = $this->version->fresh();
        $this->assertNotNull($before->passed_at);
        $this->app->make(Registry::class)->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
        Exceptions::fake();

        $said = $passed->settle($this->version->fresh());
        $this->assertSame("The version is not marked passed: it played another case set than the flow's now.", $said);
        $this->assertSame(Version::CASES_UNREADABLE, $this->version->fresh()->reconcile());

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $after = $this->version->fresh();
        $this->assertEquals($before->passed_at, $after->passed_at);
        $this->assertSame($before->state, $after->state);
        $this->assertSame($before->evaluation, $after->evaluation);
    }

    /** How many times one whole read of the decide flow's stored set asks the ends_at check, the check left working. */
    private function asksOfOneRead(): int
    {
        $asked = 0;
        $this->app->make(Registry::class)->check('ends_at', function (...$given) use (&$asked) {
            $asked++;

            return Checks::endsAt(...$given);
        }, ['node'], Checks::endsAtProblems(...));
        $this->version->flow->fresh()->caseSet($this->app->make(Registry::class));

        return $asked;
    }

    /** The ends_at check as it was, but throwing on every ask after the $after-th from now on: an outage that begins mid-run. */
    private function outageAfter(int $after, int &$asked): void
    {
        $asked = 0;
        $this->app->make(Registry::class)->check('ends_at', function (...$given) use (&$asked, $after) {
            if (++$asked > $after) {
                throw new \RuntimeException('The host broke.');
            }

            return Checks::endsAt(...$given);
        }, ['node'], Checks::endsAtProblems(...));
    }

    // Fails without: plexus:prune reads each flow's stored set once per run and decides the mark, the kept flows and both kept lists under that read
    public function test_prune_keeps_the_latest_counting_failure_of_the_active_version_when_the_check_throws_after_two_reads()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->playedRightly();
        $this->version->fresh()->activate();
        $failed = $this->evaluated('failed', now()->addHour(), now()->addHour());
        $failed->settle($this->version->fresh());
        $read = $this->asksOfOneRead();
        $this->assertGreaterThan(0, $read);
        // Read once by the reconcile and once for the flows to keep, the set reads; read again, it throws.
        $asked = 0;
        $this->outageAfter(2 * $read, $asked);
        Exceptions::fake();

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->doesntExpectOutputToContain('The host broke.')
            ->assertExitCode(0);

        $this->assertNotNull(Evaluation::find($failed->id), 'The latest counting failure of the active version was deleted.');
        $this->assertSame($read, $asked, 'The set was read more than once in one run.');
        Exceptions::assertNothingReported();
    }

    // Fails without: plexus:prune reads each flow's stored set once per run and decides the mark, the kept flows and both kept lists under that read
    public function test_prune_keeps_the_later_failure_of_an_overruled_pass_when_the_check_throws_after_two_reads()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->withCases();
        $overruled = $this->evaluated('passed', now(), now());
        $overruled->results()->first()->update(['overruled_at' => now(), 'overruled_by' => 'ada', 'overrule_note' => 'The reply is right.']);
        $failed = $this->evaluated('failed', now()->addHour(), now()->addHour());
        $read = $this->asksOfOneRead();
        $this->assertGreaterThan(0, $read);
        // Read once by the reconcile and once for the flows to keep, the set reads; read again, it throws.
        $asked = 0;
        $this->outageAfter(2 * $read, $asked);
        Exceptions::fake();

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->doesntExpectOutputToContain('The host broke.')
            ->assertExitCode(0);

        $this->assertNotNull(Evaluation::find($overruled->id));
        $this->assertNotNull(Evaluation::find($failed->id), 'The later failure an old overruled pass is contradicted by was deleted.');
        $this->assertSame($read, $asked, 'The set was read more than once in one run.');
        Exceptions::assertNothingReported();
    }

    /** The decide flow's cases at one run, stored: an evaluation made with evaluated() then counts for the version. */
    private function withCases(): void
    {
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));
    }

    /** A withdrawn overrule, as withdraw() writes one into the play's history. */
    private function withdrawnOverrule(): array
    {
        return ['by' => 'ada', 'at' => '2026-01-01T10:00:00+00:00', 'note' => 'The reply is right.', 'withdrawn_by' => 'grace', 'withdrawn_at' => '2026-01-02T10:00:00+00:00'];
    }

    public function test_prune_keeps_an_old_evaluation_whose_overrule_was_withdrawn_with_its_results()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->withCases();
        $withdrawn = $this->evaluated('failed', now(), now());
        $withdrawn->results()->first()->update(['overrule_history' => [$this->withdrawnOverrule()]]);
        $plain = $this->evaluated('failed', now()->addMinute(), now()->addMinute());

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 1 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertNotNull(Evaluation::find($withdrawn->id), 'A person\'s decision on a play, and its withdrawal, are not removed by age.');
        $this->assertSameStored([$this->withdrawnOverrule()], EvaluationResult::where('evaluation_id', $withdrawn->id)->sole()->overrule_history);
        $this->assertNull(Evaluation::find($plain->id));
        $this->assertSame(0, EvaluationResult::where('evaluation_id', $plain->id)->count());
    }

    public function test_prune_keeps_an_old_evaluation_with_a_standing_overrule_that_does_not_decide_its_gate()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->withCases();
        $overruled = $this->evaluated('failed', now(), now());
        $overruled->results()->create(['case_id' => 'declining-2', 'group' => 'declining', 'run_index' => 1, 'result' => 'fail',
            'overruled_at' => now(), 'overruled_by' => 'ada', 'overrule_note' => 'The reply is right.']);
        $plain = $this->evaluated('failed', now()->addMinute(), now()->addMinute());

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 1 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertNotNull(Evaluation::find($overruled->id));
        $this->assertSame(2, EvaluationResult::where('evaluation_id', $overruled->id)->count());
        $this->assertSame('ada', EvaluationResult::where('evaluation_id', $overruled->id)->whereNotNull('overruled_at')->sole()->overruled_by);
        $this->assertNull(Evaluation::find($plain->id));
    }

    public function test_prune_keeps_the_old_failed_latest_counting_evaluation_of_the_active_version()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $passed = $this->playedRightly();
        $this->version->fresh()->activate();
        $failed = $this->evaluated('failed', now()->addHour(), now()->addHour());
        $failed->settle($this->version->fresh());
        $this->assertNull($this->version->fresh()->evaluation);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 1 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertNull(Evaluation::find($passed->id));
        $this->assertNotNull(Evaluation::find($failed->id), 'What is said of the active version does not disappear by age.');
        $this->assertSame(1, EvaluationResult::where('evaluation_id', $failed->id)->count());
        $this->assertTrue($failed->is(Evaluation::latestCounting($this->version->fresh())));
    }

    public function test_prune_keeps_the_later_failure_an_old_overruled_pass_is_contradicted_by()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->withCases();
        $overruled = $this->evaluated('passed', now(), now());
        $overruled->results()->first()->update(['overruled_at' => now(), 'overruled_by' => 'ada', 'overrule_note' => 'The reply is right.']);
        $failed = $this->evaluated('failed', now()->addHour(), now()->addHour());

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 0 evaluation(s) with their results.')
            ->assertExitCode(0);

        // Kept alone, the overruled pass would be the latest counting evaluation, and the next reconcile would mark by it.
        $this->assertNotNull(Evaluation::find($overruled->id));
        $this->assertNotNull(Evaluation::find($failed->id));
        $this->assertNull($this->version->fresh()->reconcile());
        $this->assertNull($this->version->fresh()->passed_at);
    }

    // Fails without: overruledEvaluations() keeps the latest counting evaluation under the flow's CURRENT set, so a later failure on the overruled pass's own replaced set is kept by nothing and goes by age
    public function test_a_replaced_case_set_does_not_let_prune_forget_the_later_failure_of_an_overruled_pass()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->withCases();
        $overruled = $this->evaluated('passed', now(), now());
        $overruled->results()->first()->update(['overruled_at' => now(), 'overruled_by' => 'ada', 'overrule_note' => 'The reply is right.']);
        $failed = $this->evaluated('failed', now()->addHour(), now()->addHour());
        // The flow's cases replaced by another set: the hash stored on both evaluations is no longer the flow's.
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 2] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));
        $this->assertNotSame($overruled->cases_hash, $this->version->flow->fresh()->cases_hash);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 0 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertNotNull(Evaluation::find($overruled->id));
        $this->assertNotNull(Evaluation::find($failed->id), 'The later failure of an overruled pass, on the set it was overruled under, was deleted.');
        // The old set given back: the pass counts again, and the failure still contradicts it.
        $this->withCases();
        $this->assertSame($overruled->cases_hash, $this->version->flow->fresh()->cases_hash);
        $this->assertNull($this->version->fresh()->reconcile());
        $this->assertNull($this->version->fresh()->passed_at);
    }

    // Guard, passes at once: an overruled pass with no later evaluation keeps nothing more when the set was replaced.
    public function test_an_overruled_pass_with_no_later_evaluation_keeps_nothing_more_when_the_case_set_was_replaced()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->withCases();
        $earlier = $this->evaluated('failed', now()->subHour(), now()->subHour());
        $overruled = $this->evaluated('passed', now(), now());
        $overruled->results()->first()->update(['overruled_at' => now(), 'overruled_by' => 'ada', 'overrule_note' => 'The reply is right.']);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 2] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 1 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertNotNull(Evaluation::find($overruled->id));
        $this->assertNull(Evaluation::find($earlier->id));
    }

    public function test_an_empty_or_null_overrule_history_is_no_history_to_prune()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->withCases();
        $empty = $this->evaluated('failed', now(), now());
        $null = $this->evaluated('failed', now()->addMinute(), now()->addMinute());
        DB::table('plexus_evaluation_results')->where('evaluation_id', $empty->id)->update(['overrule_history' => '[]']);
        DB::table('plexus_evaluation_results')->where('evaluation_id', $null->id)->update(['overrule_history' => 'null']);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 2 evaluation(s) with their results.')
            ->assertExitCode(0);

        $this->assertNull(Evaluation::find($empty->id));
        $this->assertNull(Evaluation::find($null->id));
    }

    public function test_prune_says_how_many_deleted_runs_had_not_been_digested()
    {
        config(['plexus.retention_days' => 30]);
        $old = now()->subDays(31);
        foreach (['waiting', 'mailed', 'no model'] as $kind) {
            $run = $this->ran('done', $old);
            if ($kind !== 'no model') {
                $run->steps()->create(['sequence' => 2, 'node_id' => 'decide', 'type' => 'agent', 'model' => 'm1', 'started_at' => $old]);
            }
            if ($kind === 'mailed') {
                $run->update(['digested_at' => $old]);
            }
        }

        $this->artisan('plexus:prune')
            ->expectsOutput('Deleted 3 run(s) with their steps.')
            ->expectsOutput('1 of them had not been digested.')
            ->assertExitCode(0);
    }

    public function test_prune_says_how_many_versions_it_changed_the_mark_of()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->playedRightly();
        $this->evaluated('failed', now()->addHour(), now()->addHour());

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Changed the mark of 1 version(s).')
            ->assertExitCode(0);
    }

    public function test_prune_says_it_changed_the_mark_of_no_version_when_none_changed()
    {
        $this->artisan('plexus:prune')
            ->expectsOutput('Changed the mark of 0 version(s).')
            ->assertExitCode(0);
    }

    public function test_a_message_whose_run_is_gone_is_deleted_when_older_than_the_retention_and_counted()
    {
        config(['plexus.retention_days' => 30]);
        $line = now()->subDays(30);
        $thread = $this->thread($line->copy()->subDays(5));
        $alive = $this->ran('done', $line->copy()->addDay());
        $gone = $this->message($thread, $line->copy()->subMinute());
        $newGone = $this->message($thread, $line->copy()->addMinute());
        $withRun = $this->message($thread, $line->copy()->subMinute());
        $withRun->update(['run_id' => $alive->id]);

        $this->withoutTheRunsOf([$gone->id, $newGone->id], 987654);

        $this->artisan('plexus:prune')->expectsOutput('Deleted 1 message(s).')->assertExitCode(0);

        $this->assertNull(Message::find($gone->id));
        $this->assertNotNull(Message::find($newGone->id), 'A message newer than the line stays.');
        $this->assertNotNull(Message::find($withRun->id), 'A message whose run exists stays whatever its age.');
    }

    /**
     * Points messages at a run that does not exist, as a database with no enforced foreign key can hold. The driver
     * is the Plexus connection's, which is not always the default one.
     */
    private function withoutTheRunsOf(array $ids, int $runId): void
    {
        $connection = DB::connection(config('plexus.connection'));
        $messages = $connection->table((new Message)->getTable());

        // A database that enforces the foreign key never holds such a row; this one is made with the check off.
        // SQLite cannot switch the check off inside the test's transaction, so it defers it to a commit that never comes.
        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement('PRAGMA defer_foreign_keys = ON');
            $messages->whereIn('id', $ids)->update(['run_id' => $runId]);
        } elseif ($connection->getDriverName() === 'pgsql') {
            // Its constraints are not deferrable, so the triggers that enforce them are switched off for the session.
            $connection->statement("SET session_replication_role = 'replica'");
            try {
                $messages->whereIn('id', $ids)->update(['run_id' => $runId]);
            } finally {
                $connection->statement("SET session_replication_role = 'origin'");
            }
        } else {
            Schema::connection(config('plexus.connection'))->disableForeignKeyConstraints();
            try {
                $messages->whereIn('id', $ids)->update(['run_id' => $runId]);
            } finally {
                Schema::connection(config('plexus.connection'))->enableForeignKeyConstraints();
            }
        }
    }

    public function test_prune_counts_a_version_it_gives_a_mark_to()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $this->playedRightly();
        // The pass is not on the version: its stored mark is gone while an evaluation that counts is still there.
        $this->version->update(['passed_at' => null, 'evaluation' => null]);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Changed the mark of 1 version(s).')
            ->assertExitCode(0);
        $this->assertNotNull($this->version->fresh()->passed_at);
    }

    public function test_prune_counts_once_a_version_whose_mark_moves_to_another_passed_evaluation()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $first = $this->playedRightly();
        $this->assertSame($first->id, $this->version->fresh()->evaluation['evaluation']);
        $second = $this->evaluated('passed', now()->addHour(), now()->addHour());

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Changed the mark of 1 version(s).')
            ->assertExitCode(0);
        $this->assertSame($second->id, $this->version->fresh()->evaluation['evaluation']);
    }

    public function test_prune_leaves_a_version_whose_mark_already_names_its_pass_out_of_the_count()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $passed = $this->playedRightly();
        $this->assertSame($passed->id, $this->version->fresh()->evaluation['evaluation']);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Changed the mark of 0 version(s).')
            ->assertExitCode(0);
        $this->assertSame($passed->id, $this->version->fresh()->evaluation['evaluation']);
    }

    public function test_prune_counts_only_the_version_whose_mark_moved_of_two_with_aged_evaluations()
    {
        $this->travelTo('2026-01-01 10:00:00');
        $first = $this->playedRightly();
        $second = $this->evaluated('passed', now()->addHour(), now()->addHour());

        // Another flow's version, whose mark already names its one pass.
        $other = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/classify.json'), true));
        $this->app->make(Plexus::class)->cases('classify', json_decode(file_get_contents(__DIR__.'/../fixtures/classify.cases.json'), true));
        $moving = $this->version;
        $this->version = $other;
        $steady = $this->evaluated('passed', now(), now());
        $other->reconcile();
        $this->version = $moving;
        $this->assertSame($steady->id, $other->fresh()->evaluation['evaluation']);
        $this->assertSame($first->id, $moving->fresh()->evaluation['evaluation']);

        $this->travel(91)->days();
        $this->artisan('plexus:prune')
            ->expectsOutput('Changed the mark of 1 version(s).')
            ->assertExitCode(0);
        $this->assertSame($second->id, $moving->fresh()->evaluation['evaluation']);
        $this->assertSame($steady->id, $other->fresh()->evaluation['evaluation']);
    }

    public function test_a_null_retention_keeps_a_message_whose_run_is_gone()
    {
        config(['plexus.retention_days' => null]);
        $thread = $this->thread(now()->subYears(2));
        $gone = $this->message($thread, now()->subYears(2));
        $this->withoutTheRunsOf([$gone->id], 987654);

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertNotNull(Message::find($gone->id));
    }

    public function test_a_runs_two_messages_go_with_the_run_and_never_one_without_the_other()
    {
        config(['plexus.retention_days' => 30]);
        $line = now()->subDays(30);
        $thread = $this->thread($line->copy()->subDays(5));
        $old = $this->ran('done', $line->copy()->subMinutes(2));
        $young = $this->ran('done', $line->copy()->addMinute());
        // The old run's reply was written just after the line, the young run's question just before it.
        $this->message($thread, $line->copy()->subMinute())->update(['run_id' => $old->id]);
        $this->message($thread, $line->copy()->addMinute())->update(['run_id' => $old->id]);
        $this->message($thread, $line->copy()->subSecond())->update(['run_id' => $young->id]);
        $this->message($thread, $line->copy()->addMinutes(2))->update(['run_id' => $young->id]);

        $this->artisan('plexus:prune')->expectsOutput('Deleted 2 message(s).')->assertExitCode(0);

        $this->assertSame([$young->id, $young->id], $thread->messages()->pluck('run_id')->all());
    }

    public function test_a_turn_that_prune_took_leaves_the_next_turn_no_skill_to_keep_and_the_run_is_done()
    {
        config(['plexus.retention_days' => 30]);
        $plexus = $this->app->make(Plexus::class);
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => []];
        $version = $plexus->import([
            'plexus' => 1,
            'flow' => ['slug' => 'kept', 'name' => 'Kept'],
            'version' => [
                'graph' => ['schema' => 1, 'nodes' => [
                    ['id' => 'start', 'type' => 'trigger.chat'],
                    ['id' => 'answer', 'type' => 'agent', 'config' => ['instructions' => 'Be brief.', 'max_steps' => 2, 'skills' => ['draft-message']]],
                    ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'Dear Ann.']],
                ], 'edges' => [
                    ['from' => 'start', 'port' => 'out', 'to' => 'answer'],
                    ['from' => 'answer', 'port' => 'out', 'to' => 'done'],
                ]],
                'skills' => ['draft-message' => $copy],
            ],
        ]);
        $thread = $plexus->thread('kept');
        $load = ['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".'];
        $reply = fn (array $calls) => new AgentResult('Dear Ann.', null, $calls, 'stop', new Usage('anthropic', 'm1', 1, 1));
        $fake = new FakeCaller($reply([$load]), $reply([]), $reply([]));
        $this->app->instance(Caller::class, $fake);

        $first = $plexus->run('kept', ['text' => 'Write to Ann.'], $thread, $version);
        $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version);
        $this->assertSame(['draft-message'], $fake->specs[1]->messages[1]['loaded'], 'Before the prune the turn is kept.');

        // Only the first turn is old: it goes with its steps and its two messages.
        $first->update(['started_at' => now()->subDays(31)]);
        $this->artisan('plexus:prune')->assertExitCode(0);
        $this->assertNull(Run::find($first->getKey()));

        $third = $plexus->run('kept', ['text' => 'A third?'], $thread, $version);

        $this->assertSame('done', $third->status, (string) $third->error);
        $this->assertSame([['role' => 'user', 'text' => 'And to Bob?'], ['role' => 'assistant', 'text' => 'Dear Ann.']], $fake->specs[2]->messages);
    }

    public function test_a_waiting_run_no_job_came_for_is_closed_as_expired_with_its_event()
    {
        Event::fake([RunEnded::class]);
        $old = $this->asked('queued', now()->subMinutes(16));
        $young = $this->asked('queued', now()->subMinutes(14));

        $this->artisan('plexus:prune')
            ->expectsOutput('Marked 0 abandoned run(s).')
            ->expectsOutput('Marked 1 expired run(s).')
            ->doesntExpectOutput('Left out the sweep of queued runs until the migrations are run.')
            ->assertExitCode(0);

        $old->refresh();
        $this->assertSame(
            ['failed', 'expired', 'The run waited on the queue for more than 15 minutes and was not played.'],
            [$old->status, $old->failure, $old->error],
        );
        $this->assertNotNull($old->finished_at);
        $this->assertSame('queued', $young->fresh()->status);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($old) && $event->run->failure === 'expired');
    }

    public function test_a_waiting_run_asked_for_exactly_the_minutes_ago_is_closed_as_expired()
    {
        Event::fake([RunEnded::class]);
        $this->travelTo('2026-12-04 08:00:00');
        $edge = $this->asked('queued', now()->subMinutes(15));

        $this->artisan('plexus:prune')->expectsOutput('Marked 1 expired run(s).')->assertExitCode(0);

        $this->assertSame(['failed', 'expired'], [$edge->fresh()->status, $edge->fresh()->failure]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_an_abandoned_run_a_queue_made_is_closed_with_its_event_and_one_run_made_without()
    {
        Event::fake([RunEnded::class]);
        $queued = $this->asked('running', now()->subMinutes(16));
        $inRequest = $this->ran('running', now()->subMinutes(16));

        $this->artisan('plexus:prune')->expectsOutput('Marked 2 abandoned run(s).')->expectsOutput('Marked 0 expired run(s).')->assertExitCode(0);

        foreach ([$queued, $inRequest] as $run) {
            $run->refresh();
            $this->assertSame(['failed', 'limit', 'The run was abandoned.'], [$run->status, $run->failure, $run->error]);
        }
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($queued));
    }

    // Fails without: the one-by-one close asking again whether the run is abandoned
    public function test_a_run_that_went_on_as_the_sweep_ran_is_not_closed()
    {
        $first = $this->asked('running', now()->subMinutes(16));
        $second = $this->asked('running', now()->subMinutes(16));
        // As a listener of the first run's ending lets time pass, in which the second is sent on and taken.
        Event::listen(RunEnded::class, fn () => $second->fresh()->forceFill(['resumed_at' => now()])->save());

        $this->artisan('plexus:prune')->expectsOutput('Marked 1 abandoned run(s).')->assertExitCode(0);

        $this->assertSame(['failed', 'running'], [$first->fresh()->status, $second->fresh()->status]);
    }

    public function test_a_run_a_queue_made_that_has_run_fourteen_minutes_is_left_alone()
    {
        Event::fake([RunEnded::class]);
        $playing = $this->asked('running', now()->subMinutes(14));

        $this->artisan('plexus:prune')->expectsOutput('Marked 0 abandoned run(s).')->assertExitCode(0);

        $this->assertSame(['running', null], [$playing->fresh()->status, $playing->fresh()->failure]);
        Event::assertNothingDispatched();
    }

    public function test_prune_does_what_it_did_on_a_host_that_has_not_run_the_migration()
    {
        config(['plexus.retention_days' => 30]);

        $seen = $this->withoutQueuedMigration(function () {
            $old = $this->ran('running', now()->subMinutes(16));
            $young = $this->ran('running', now()->subMinutes(14));
            $aged = $this->ran('done', now()->subDays(31));

            $this->artisan('plexus:prune')
                ->expectsOutput('Marked 1 abandoned run(s).')
                ->expectsOutput('Left out the sweep of queued runs until the migrations are run.')
                ->doesntExpectOutput('Marked 0 expired run(s).')
                ->expectsOutput('Deleted 1 run(s) with their steps.')
                ->assertExitCode(0);

            $old->refresh();

            return [$old->status, $old->failure, $old->error, $young->fresh()->status, Run::find($aged->getKey()), Schema::hasColumn('plexus_runs', 'queued_at')];
        });

        $this->assertSame(['failed', 'limit', 'The run was abandoned.', 'running', null, false], $seen);
    }

    // A host that pulled the code and has not run the entries' migration: runs, messages and threads are pruned as
    // before, the entries are left out, and the command ends well.
    public function test_prune_leaves_out_the_entries_on_a_host_that_has_not_run_their_migration()
    {
        config(['plexus.retention_days' => 30]);

        $seen = $this->withoutThreadEntriesMigration(function () {
            $aged = $this->ran('done', now()->subDays(31));
            $old = $this->thread(now()->subDays(40));
            $kept = $this->thread(now()->subDays(40));
            $this->message($kept, now()->subDay());

            $this->artisan('plexus:prune')
                ->expectsOutput('Deleted 1 run(s) with their steps.')
                ->expectsOutput('Left out the entries until the migrations are run.')
                ->doesntExpectOutputToContain('entry(ies)')
                ->expectsOutput('Deleted 1 thread(s).')
                ->assertExitCode(0);

            return [Run::find($aged->getKey()), Thread::find($old->getKey()), Thread::find($kept->getKey()) !== null, Schema::hasTable('plexus_thread_entries')];
        });

        $this->assertSame([null, null, true, false], $seen);
    }

    public function test_a_run_closed_between_the_reading_and_the_write_is_left_as_it_is_and_raises_nothing()
    {
        Event::fake([RunEnded::class]);
        $expiring = $this->asked('queued', now()->subMinutes(16));
        $abandoned = $this->asked('running', now()->subMinutes(16));
        $this->afterTheSelectOf('queued', fn () => Run::query()->whereKey($expiring->getKey())->update(['status' => 'done']));
        $this->afterTheSelectOf('running', fn () => Run::query()->whereKey($abandoned->getKey())->update(['status' => 'done']));

        $this->artisan('plexus:prune')
            ->expectsOutput('Marked 0 abandoned run(s).')
            ->expectsOutput('Marked 0 expired run(s).')
            ->assertExitCode(0);

        $this->assertSame(['done', 'done'], [$expiring->fresh()->status, $abandoned->fresh()->status]);
        $this->assertNull($expiring->fresh()->failure);
        $this->assertNull($abandoned->fresh()->failure);
        Event::assertNothingDispatched();
    }

    public function test_a_run_deleted_between_the_reading_and_the_write_is_passed_over_and_the_sweep_goes_on()
    {
        Event::fake([RunEnded::class]);
        $gone = $this->asked('running', now()->subMinutes(20));
        $next = $this->asked('running', now()->subMinutes(19));
        $this->afterTheSelectOf('running', fn () => Run::query()->whereKey($gone->getKey())->delete());

        try {
            $this->artisan('plexus:prune')->expectsOutput('Marked 1 abandoned run(s).')->assertExitCode(0);
        } catch (\Throwable $error) {
            $this->fail('The sweep threw '.$error::class.' for a row deleted meanwhile: '.$error->getMessage());
        }

        $this->assertSame(['failed', 'limit'], [$next->fresh()->status, $next->fresh()->failure]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_a_listener_that_throws_is_reported_and_the_sweep_goes_on()
    {
        Exceptions::fake();
        $runs = [
            $this->asked('queued', now()->subMinutes(20)),
            $this->asked('queued', now()->subMinutes(19)),
            $this->asked('queued', now()->subMinutes(18)),
        ];
        $heard = 0;
        Event::listen(RunEnded::class, function () use (&$heard) {
            if ($heard++ === 0) {
                throw new \RuntimeException('A listener failed.');
            }
        });

        $this->artisan('plexus:prune')->expectsOutput('Marked 3 expired run(s).')->assertExitCode(0);

        foreach ($runs as $run) {
            $this->assertSame('expired', $run->fresh()->failure);
        }
        $this->assertSame(3, $heard);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'A listener failed.');
    }

    public function test_an_expired_run_older_than_the_retention_is_closed_its_event_raised_and_deleted_in_the_same_sweep()
    {
        config(['plexus.retention_days' => 30]);
        Event::fake([RunEnded::class]);
        $old = $this->asked('queued', now()->subDays(31));

        $this->artisan('plexus:prune')
            ->expectsOutput('Marked 1 expired run(s).')
            ->expectsOutput('Deleted 1 run(s) with their steps.')
            ->assertExitCode(0);

        $this->assertNull(Run::find($old->getKey()));
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: the run's ending asked again where its rows are deleted
    public function test_a_run_sent_on_between_the_look_and_the_delete_keeps_its_rows(): void
    {
        config(['plexus.retention_days' => 30]);
        $run = $this->ran('failed', now()->subDays(31));
        Halt::create(['run_id' => $run->getKey(), 'flow_id' => $run->flow_id, 'place' => 'start', 'after_step' => 1]);
        $thread = $this->app->make(Plexus::class)->thread('decide', 'kept');
        Message::create(['thread_id' => $thread->getKey(), 'run_id' => $run->getKey(), 'role' => 'user', 'text' => 'Hi']);
        $sent = false;
        DB::listen(function (QueryExecuted $query) use ($run, &$sent) {
            // The deleting sweep's first look, and none of the closing sweeps': the ids older than the line.
            if (! $sent && preg_match('/^select .id. from .plexus_runs. where .started_at. < /', $query->sql) === 1) {
                $sent = true;
                DB::table('plexus_runs')->where('id', $run->getKey())->update(['status' => 'queued', 'resumed_at' => now()]);
            }
        });

        $this->artisan('plexus:prune')->expectsOutput('Deleted 0 run(s) with their steps.')->assertExitCode(0);

        $this->assertTrue($sent);
        $this->assertSame([1, 1, 1, 1], [Run::count(), Step::count(), Halt::count(), Message::count()]);
    }

    // Fails without: FailureMail::forget() asked by plexus:prune, whatever the retention, and only where its table is
    public function test_the_failure_mails_row_of_a_flow_that_is_gone_is_removed(): void
    {
        config(['plexus.retention_days' => null]);
        $gone = $this->version->flow_id + 1;
        FailureMail::query()->insert([['flow_id' => $this->version->flow_id], ['flow_id' => $gone]]);

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertSame([$this->version->flow_id], FailureMail::query()->pluck('flow_id')->all());
        $this->withoutFailureMailsMigration(fn () => $this->artisan('plexus:prune')->assertExitCode(0)->run());
    }

    // Fails without: what FailureMail::forget() throws caught by plexus:prune
    public function test_a_failure_mails_table_that_cannot_be_read_keeps_no_run_from_being_deleted(): void
    {
        config(['plexus.retention_days' => 30, 'plexus.failures.to' => null]);
        Exceptions::fake();
        $this->app->instance(FailureMail::MIGRATED, true);
        $old = $this->ran('done', now()->subDays(31));
        // Thrown before the statement is sent: one that fails on Postgres would end the test's own transaction.
        $gone = new \PDOException('no such table: plexus_failure_mails');
        DB::connection()->beforeExecuting(
            fn (string $sql) => str_contains($sql, 'plexus_failure_mails') ? throw $gone : null,
        );

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertNull(Run::find($old->getKey()));
        $this->assertSame([$gone], Exceptions::reported());
    }
}
