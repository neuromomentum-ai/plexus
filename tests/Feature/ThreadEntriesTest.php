<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class ThreadEntriesTest extends TestCase
{
    use RefreshDatabase;
    use WithoutSkillsMigration;

    private Version $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->plexus()->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->version->flow->update(['active_version_id' => $this->version->getKey()]);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    private function calls(string ...$finishes): FakeCaller
    {
        $caller = new FakeCaller(...array_map(fn (string $finish) => new AgentResult(
            '',
            $finish === 'stop' ? ['kind' => 'answer', 'lang' => 'en', 'text' => 'Hello.'] : null,
            [],
            $finish,
            new Usage('anthropic', 'm1', 1, 1),
        ), $finishes));
        $this->app->instance(Caller::class, $caller);

        return $caller;
    }

    /** Fences that refuse every run for $reason, with the flow's words for it and, for the budget, its period. */
    private function refusing(string $reason, ?string $period = null): void
    {
        $this->app->instance(Fences::class, new class($reason, $period) extends Fences
        {
            public function __construct(private readonly string $reason, private readonly ?string $period) {}

            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                $refusal = $this->refuse($flow, $this->reason);

                return new Refusal($refusal->reason, $refusal->text, $this->period);
            }
        });
    }

    private function words(): void
    {
        $this->version->flow->update(['settings' => ['refused' => [
            'rate' => 'Slow down.', 'budget' => 'Back tomorrow.', 'resting' => 'Resting a while.', 'unpriced' => 'Not today.',
        ]]]);
    }

    public function test_a_refused_run_on_a_thread_writes_one_refused_entry_and_returns_as_before()
    {
        $caller = $this->calls();
        $this->words();
        $said = ['budget' => 'Back tomorrow.', 'resting' => 'Resting a while.', 'unpriced' => 'Not today.'];

        foreach (['budget' => 'day', 'resting' => null, 'unpriced' => null] as $reason => $period) {
            $this->refusing($reason, $period);
            $thread = $this->plexus()->thread('decide', "user-{$reason}");

            $run = $this->plexus()->run('decide', ['text' => 'Hi'], $thread, caller: 'user-42', tag: 'draft');

            // The run comes back exactly as it did before entries.
            $this->assertFalse($run->exists);
            $this->assertSame('refused', $run->status);
            $this->assertSame($reason, $run->failure);
            $this->assertSame(['text' => $said[$reason]], $run->output);
            $this->assertSame($thread->getKey(), $run->thread_id);
            $this->assertSame('user-42', $run->caller);
            $this->assertSame('draft', $run->tag);

            $entries = ThreadEntry::where('thread_id', $thread->getKey())->get();
            $this->assertCount(1, $entries, $reason);
            $entry = $entries->first();
            $this->assertSame('refused', $entry->kind);
            $this->assertSame('Hi', $entry->asked);
            $this->assertSame($said[$reason], $entry->answered);
            $this->assertSameStored(['reason' => $reason, 'period' => $period, 'caller' => 'user-42', 'tag' => 'draft'], $entry->data);
            $this->assertNull($entry->after_run_id);
            $this->assertNotNull($entry->created_at);
        }

        $this->assertSame(0, Run::count());
        $this->assertSame(0, Message::count());
        $this->assertSame([], $caller->specs);
    }

    public function test_a_refused_run_keeps_what_was_asked_up_to_4000_characters_and_notes_the_length_it_was_cut_from()
    {
        $caller = $this->calls();
        $this->words();
        $this->refusing('unpriced', null);
        $thread = $this->plexus()->thread('decide', 'user-long');
        $text = str_repeat('ą', 1000).str_repeat('b', 3001);
        $this->assertSame(4001, mb_strlen($text));

        $run = $this->plexus()->run('decide', ['text' => $text], $thread, caller: 'user-42', tag: 'draft');

        $this->assertFalse($run->exists);
        $this->assertSame('refused', $run->status);
        $this->assertSame('unpriced', $run->failure);
        $this->assertSame(['text' => 'Not today.'], $run->output);
        $this->assertSame($thread->getKey(), $run->thread_id);
        $this->assertSame('user-42', $run->caller);
        $this->assertSame('draft', $run->tag);

        $entry = ThreadEntry::where('thread_id', $thread->getKey())->sole();
        $this->assertSame(4000, mb_strlen($entry->asked));
        $this->assertSame(mb_substr($text, 0, 4000), $entry->asked);
        $this->assertSame('Not today.', $entry->answered);
        $this->assertSame(4001, $entry->data['asked_cut']);
        $this->assertSameStored(['reason' => 'unpriced', 'period' => null, 'caller' => 'user-42', 'tag' => 'draft', 'asked_cut' => 4001], $entry->data);
        $this->assertSame(0, Run::count());
        $this->assertSame(0, Message::count());
        $this->assertSame([], $caller->specs);
    }

    public function test_a_refused_run_whose_asked_text_is_exactly_4000_characters_stores_it_whole_with_no_asked_cut()
    {
        $this->calls();
        $this->words();
        $this->refusing('unpriced', null);
        $thread = $this->plexus()->thread('decide', 'user-exact');
        $text = str_repeat('ą', 4000);

        $run = $this->plexus()->run('decide', ['text' => $text], $thread);

        $this->assertSame('refused', $run->status);
        $this->assertSame(['text' => 'Not today.'], $run->output);
        $entry = ThreadEntry::where('thread_id', $thread->getKey())->sole();
        $this->assertSame($text, $entry->asked);
        $this->assertArrayNotHasKey('asked_cut', $entry->data);
    }

    public function test_a_rate_refusal_on_a_thread_after_a_run_names_that_run_and_nulls_what_it_lacks()
    {
        $this->calls('stop');
        $this->version->flow->update(['settings' => [
            'limits' => [['name' => 'ask', 'max' => 1, 'per_hours' => 1, 'by' => 'thread']],
            'refused' => ['rate' => 'Slow down.'],
        ]]);
        $thread = $this->plexus()->thread('decide', 'user-42');

        $done = $this->plexus()->run('decide', ['text' => 'Hi'], $thread);
        $refused = $this->plexus()->run('decide', ['text' => ['not' => 'text']], $thread);

        $this->assertSame('done', $done->status);
        $this->assertFalse($refused->exists);
        $this->assertSame('rate', $refused->failure);
        $this->assertSame(['text' => 'Slow down.'], $refused->output);
        $this->assertSame(1, Run::count());
        $this->assertSame(2, Message::count());

        $entry = $thread->entries()->sole();
        $this->assertSame('refused', $entry->kind);
        $this->assertNull($entry->asked, 'An input text that is not a scalar is not asked.');
        $this->assertSame('Slow down.', $entry->answered);
        $this->assertSameStored(['reason' => 'rate', 'period' => null, 'caller' => null, 'tag' => null], $entry->data);
        $this->assertSame($done->getKey(), (int) $entry->after_run_id);
    }

    public function test_a_refused_run_with_no_thread_writes_nothing()
    {
        $this->calls();
        $this->refusing('resting');
        $this->plexus()->thread('decide', 'user-42');

        $run = $this->plexus()->run('decide', ['text' => 'Hi'], caller: 'user-42');

        $this->assertSame('refused', $run->status);
        $this->assertSame(0, ThreadEntry::count());
        $this->assertSame(0, Run::count());
    }

    public function test_an_entry_that_cannot_be_written_is_reported_and_the_refusal_comes_back()
    {
        Exceptions::fake();
        $this->calls();
        $this->words();
        $this->refusing('budget', 'month');
        $thread = $this->plexus()->thread('decide', 'user-42');
        ThreadEntry::creating(fn () => throw new \RuntimeException('The table is gone.'));

        $run = $this->plexus()->run('decide', ['text' => 'Hi'], $thread, caller: 'user-42');

        $this->assertFalse($run->exists);
        $this->assertSame('refused', $run->status);
        $this->assertSame('budget', $run->failure);
        $this->assertSame(['text' => 'Back tomorrow.'], $run->output);
        $this->assertSame(0, ThreadEntry::count());
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The table is gone.');
    }

    public function test_a_done_and_a_failed_run_on_a_thread_store_as_before_and_write_no_entry()
    {
        $this->calls('stop', 'error');
        $thread = $this->plexus()->thread('decide', 'user-42');

        $done = $this->plexus()->run('decide', ['text' => 'Hi'], $thread, caller: 'user-42');
        $failed = $this->plexus()->run('decide', ['text' => 'Again'], $thread, caller: 'user-42');

        $this->assertTrue($done->exists);
        $this->assertSame('done', $done->status);
        $this->assertSame('Hello.', $done->output['text']);
        $this->assertTrue($failed->exists);
        $this->assertSame('failed', $failed->status);
        $this->assertSame('provider', $failed->failure);
        $this->assertSame(2, Run::count());
        $this->assertSame(
            [['user', 'Hi', $done->getKey()], ['assistant', 'Hello.', $done->getKey()]],
            $thread->messages()->get()->map(fn (Message $m) => [$m->role, $m->text, (int) $m->run_id])->all(),
        );
        $this->assertSame(0, ThreadEntry::count());
    }

    public function test_the_host_adds_an_entry()
    {
        $this->calls('stop');
        $thread = $this->plexus()->thread('decide', 'user-42');

        $first = $this->plexus()->entry($thread, 'ready-answer', 'Opening hours?', 'Nine to five.', ['source' => 'faq']);
        $run = $this->plexus()->run('decide', ['text' => 'Hi'], $thread);
        $second = $this->plexus()->entry($thread, 'sent_2');

        $this->assertTrue($first->exists);
        $this->assertSame('ready-answer', $first->kind);
        $this->assertSame('Opening hours?', $first->asked);
        $this->assertSame('Nine to five.', $first->answered);
        $this->assertSame(['source' => 'faq'], $first->fresh()->data);
        $this->assertNull($first->fresh()->after_run_id);
        $this->assertNotNull($first->created_at);

        $this->assertSame('sent_2', $second->kind);
        $this->assertNull($second->fresh()->asked);
        $this->assertNull($second->fresh()->answered);
        $this->assertNull($second->fresh()->data);
        $this->assertSame($run->getKey(), (int) $second->fresh()->after_run_id);

        $this->assertSame([$first->getKey(), $second->getKey()], $thread->entries()->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(2, Message::count(), 'An entry is never a message.');
        $this->assertSame(32, strlen($this->plexus()->entry($thread, str_repeat('a', 32))->kind));
    }

    public function test_a_host_entry_with_a_fault_throws_a_sentence_and_stores_nothing()
    {
        $thread = $this->plexus()->thread('decide', 'user-42');
        $faults = [
            'reserved refused' => [$thread, 'refused', []],
            'reserved run' => [$thread, 'run', []],
            'empty kind' => [$thread, '', []],
            'too long a kind' => [$thread, str_repeat('a', 33), []],
            'a capital' => [$thread, 'Sent', []],
            'a space' => [$thread, 'sent now', []],
            'a dot' => [$thread, 'sent.now', []],
            'a newline' => [$thread, "sent\n", []],
            'an unsaved thread' => [new Thread(['flow_id' => $this->version->flow_id]), 'sent', []],
            'a list' => [$thread, 'sent', ['a', 'b']],
            'what JSON cannot hold' => [$thread, 'sent', ['x' => NAN]],
        ];

        foreach ($faults as $what => [$on, $kind, $data]) {
            try {
                $this->plexus()->entry($on, $kind, 'a', 'b', $data);
                $this->fail("No exception for {$what}.");
            } catch (\InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/^[A-Z].*\.$/', $e->getMessage(), $what);
            }
        }

        $this->assertSame(0, ThreadEntry::count());
    }

    public function test_deleting_a_thread_deletes_its_entries()
    {
        $thread = $this->plexus()->thread('decide', 'user-42');
        $other = $this->plexus()->thread('decide', 'user-43');
        $this->plexus()->entry($thread, 'sent', 'a', 'b');
        $this->plexus()->entry($other, 'sent', 'c', 'd');

        $thread->delete();

        $this->assertSame([$other->getKey()], ThreadEntry::pluck('thread_id')->all());
        $this->assertTrue(ThreadEntry::first()->thread->is($other));
    }

    // A host that pulled the code and has not run the entries' migration: a refused turn is refused as before, and the
    // entry that could not be written is reported. The entry is written apart (a savepoint inside a transaction), so a
    // host's own transaction is left usable even where a failed statement would end it (PostgreSQL).
    public function test_a_host_that_has_not_run_the_entries_migration_is_refused_as_before_and_the_cause_reported()
    {
        Exceptions::fake();
        $migration = require __DIR__.'/../../database/migrations/2026_12_06_000003_create_plexus_thread_entries.php';

        try {
            $migration->down();
            $this->openATransactionAgain();
            $this->calls();
            $this->words();
            $this->refusing('rate');
            $thread = $this->plexus()->thread('decide', 'user-42');

            $run = $this->plexus()->run('decide', ['text' => 'Hi'], $thread, caller: 'user-42');
            try {
                $this->plexus()->entry($thread, 'sent', 'a', 'b');
                $entry = 'stored';
            } catch (QueryException) {
                $entry = 'failed as the database fails it';
            }

            $seen = [Schema::hasTable('plexus_thread_entries'), $run->exists, $run->status, $run->failure, $run->output, $entry, Run::count()];
        } finally {
            if (! Schema::hasTable('plexus_thread_entries')) {
                $migration->up();
            }
            $this->putSkillsMigrationBack();
        }

        $this->assertSame([false, false, 'refused', 'rate', ['text' => 'Slow down.'], 'failed as the database fails it', 0], $seen);
        Exceptions::assertReported(QueryException::class);
        $this->assertTrue(Schema::hasTable('plexus_thread_entries'), 'The table is back.');
    }
}
