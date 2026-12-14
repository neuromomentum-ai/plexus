<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

// Fails without: one builder for a refused run; stored or not, each stays as it was, and only the fields it lacked are added.
class RefusedRunTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;

    private const KEYS = ['flow_id', 'version_id', 'thread_id', 'triggered_by', 'caller', 'tag', 'input', 'status', 'failure', 'output'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->decide([
            'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]],
            'refused' => ['rate' => 'Slow down.'],
        ]);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** One run of the caller already done: the next one it asks for is over the limit. */
    private function oneDone(): void
    {
        Run::create([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'manual',
            'caller' => 'ada', 'status' => 'done', 'input' => ['text' => 'a'], 'started_at' => now(), 'finished_at' => now(),
        ]);
    }

    private function assertUnsavedRefusal(Run $run, int $count, string $by, mixed $thread, array $input, ?string $tag = 'order-7'): void
    {
        $this->assertFalse($run->exists);
        $this->assertSame($count, Run::count());
        $this->assertEqualsCanonicalizing(self::KEYS, array_keys($run->getAttributes()));
        $this->assertSame([$by, $input, $thread, 'ada', $tag, 'refused', 'rate', ['text' => 'Slow down.']], [
            $run->triggered_by, $run->input, $run->thread_id, $run->caller, $run->tag, $run->status, $run->failure, $run->output,
        ]);
        $this->assertSame([null, null, null], [$run->queued_at, $run->started_at, $run->finished_at]);
    }

    public function test_a_run_refused_by_run_carries_every_field_and_is_not_stored(): void
    {
        $this->oneDone();
        $count = Run::count();

        $run = $this->plexus()->run('decide', ['text' => 'Hi'], null, null, 'ada', 'order-7');

        $this->assertUnsavedRefusal($run, $count, 'manual', null, ['text' => 'Hi']);

        $thread = $this->plexus()->thread('decide', 'v1');
        $run = $this->plexus()->run('decide', ['text' => 'Hi'], $thread, null, 'ada', 'order-7');

        $this->assertUnsavedRefusal($run, $count, 'chat', $thread->getKey(), ['text' => 'Hi']);
    }

    public function test_a_queued_asking_refused_carries_every_field_and_is_not_stored(): void
    {
        Queue::fake();
        $this->oneDone();
        $count = Run::count();

        $run = $this->plexus()->queue('decide', ['text' => 'b'], 'ada', null, 'order-7');

        $this->assertUnsavedRefusal($run, $count, 'manual', null, ['text' => 'b'], null);
        Queue::assertNothingPushed();
    }

    public function test_a_kept_refusal_carries_every_field_and_is_stored_once_with_its_times(): void
    {
        $this->freezeSecond();
        $count = Run::count();

        $run = app(QueuedRuns::class)->refuse($this->flow, $this->version, ['text' => 'c'], 'schedule', null, null, null, new Refusal('rate', 'Slow down.'));

        $this->assertTrue($run->exists);
        $this->assertSame($count + 1, Run::count());
        $stored = Run::find($run->getKey());
        $this->assertSame(['schedule', ['text' => 'c'], null, 'refused', 'rate', ['text' => 'Slow down.']], [
            $stored->triggered_by, $stored->input, $stored->thread_id, $stored->status, $stored->failure, $stored->output,
        ]);
        $this->assertTrue($stored->queued_at->equalTo(now()));
        $this->assertTrue($stored->started_at->equalTo(now()));
        $this->assertTrue($stored->finished_at->equalTo(now()));
    }

    // Fails without: ask() storing a refusal under the key $refusedKey answers, which the run it queues does not get
    public function test_a_refusal_is_stored_once_under_the_key_its_asker_names_from_it(): void
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $ask = fn () => app(QueuedRuns::class)->ask(
            $this->flow, ['text' => 'd'], 'event', 'ada', refusedKey: fn (Refusal $refusal) => "refused:{$refusal->reason}",
        );

        [$queued, $refused, $again] = [$ask(), $ask(), $ask()];

        $this->assertSame(['queued', null], [$queued->status, $queued->request_key]);
        $this->assertSame(['refused', 'refused:rate', ['text' => 'Slow down.']], [$refused->status, $refused->request_key, $refused->output]);
        $this->assertTrue($again->is($refused));
        $this->assertSame(2, Run::count());
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_a_run_the_fences_refuse_as_its_job_plays_it_stays_the_row_it_was(): void
    {
        // The clock is held: taking the row writes its start again, and in the same second it reads as it was.
        $this->freezeSecond();
        Queue::fake();
        $asked = $this->plexus()->queue('decide', ['text' => 'd'], 'ada', 'order-7');
        Queue::assertPushed(RunQueued::class, 1);
        $this->assertSame(1, Run::count());
        $before = Run::find($asked->getKey());

        $this->app->bind(Fences::class, fn () => new class(app(Registry::class), app(Breaker::class)) extends Fences
        {
            public function again(Flow $flow, Version $version): ?Refusal
            {
                return new Refusal('budget', 'Spent.');
            }
        });
        app(QueuedRuns::class)->play($asked->getKey(), time(), 300);

        $this->assertSame(1, Run::count());
        $after = Run::find($asked->getKey());
        $this->assertSame(['refused', 'budget', ['text' => 'Spent.']], [$after->status, $after->failure, $after->output]);
        $this->assertTrue($after->finished_at->equalTo(now()));
        $this->assertSame(
            [$before->triggered_by, $before->input, $before->caller, $before->tag, $before->thread_id, (string) $before->queued_at, (string) $before->started_at],
            [$after->triggered_by, $after->input, $after->caller, $after->tag, $after->thread_id, (string) $after->queued_at, (string) $after->started_at],
        );
    }

    public function test_a_run_refused_on_a_thread_with_an_input_that_cannot_be_written_as_json_is_still_returned(): void
    {
        // Fails without: a refused run that is not stored being returned whatever was asked with, as before the columns were built in one place.
        $this->oneDone();
        $count = Run::count();
        $thread = $this->plexus()->thread('decide', 'v1');

        // A number no JSON can hold, beside a text every database takes: the entry's own write is not what is tried here.
        $run = $this->plexus()->run('decide', ['text' => 'How long?', 'n' => INF], $thread, null, 'ada', 'order-7');

        $this->assertFalse($run->exists);
        $this->assertSame($count, Run::count());
        $this->assertSame(['refused', 'chat', $thread->getKey(), null], [$run->status, $run->triggered_by, $run->thread_id, $run->input]);
        $this->assertArrayHasKey('input', $run->getAttributes());
        $entry = $thread->entries()->sole();
        $this->assertSame(['refused', 'How long?', 'Slow down.'], [$entry->kind, $entry->asked, $entry->answered]);
    }

    public function test_a_run_refused_on_a_thread_with_an_input_whose_object_throws_when_written_as_json_is_still_returned(): void
    {
        // Fails without: a refused run that is not stored being returned whatever its input's encoding throws, not only when Laravel reports it failed.
        $this->oneDone();
        $count = Run::count();
        $thread = $this->plexus()->thread('decide', 'v1');
        $throws = new class implements \JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('This object cannot be written.');
            }
        };

        $run = $this->plexus()->run('decide', ['text' => 'How long?', 'object' => $throws], $thread, null, 'ada', 'order-7');

        $this->assertFalse($run->exists);
        $this->assertSame($count, Run::count());
        $this->assertSame(['refused', 'chat', $thread->getKey(), null], [$run->status, $run->triggered_by, $run->thread_id, $run->input]);
        $this->assertArrayHasKey('input', $run->getAttributes());
        $entry = $thread->entries()->sole();
        $this->assertSame(['refused', 'How long?', 'Slow down.'], [$entry->kind, $entry->asked, $entry->answered]);
    }

    public function test_a_run_refused_on_a_thread_is_still_returned_when_the_hosts_json_encoder_throws_on_its_input(): void
    {
        // Fails without: a refused run that is not stored being returned whatever its input's encoding throws, a host's own encoder too.
        $this->oneDone();
        $count = Run::count();
        $thread = $this->plexus()->thread('decide', 'v1');

        // A host may encode with JSON_THROW_ON_ERROR: a number no JSON can hold then throws, and does not return false.
        Json::encodeUsing(fn ($value, $flags) => json_encode($value, $flags | JSON_THROW_ON_ERROR));
        try {
            $run = $this->plexus()->run('decide', ['text' => 'How long?', 'n' => INF], $thread, null, 'ada', 'order-7');
        } finally {
            Json::encodeUsing(null);
        }

        $this->assertFalse($run->exists);
        $this->assertSame($count, Run::count());
        $this->assertSame(['refused', 'chat', $thread->getKey(), null], [$run->status, $run->triggered_by, $run->thread_id, $run->input]);
        $this->assertArrayHasKey('input', $run->getAttributes());
        $entry = $thread->entries()->sole();
        $this->assertSame(['refused', 'How long?', 'Slow down.'], [$entry->kind, $entry->asked, $entry->answered]);
    }

    public function test_a_queued_asking_refused_with_an_input_that_cannot_be_written_as_json_is_still_returned(): void
    {
        // Fails without: a refused run that is not stored being returned whatever was asked with, as before the columns were built in one place.
        Queue::fake();
        $this->oneDone();
        $count = Run::count();

        foreach ([['n' => INF], ['text' => "\xB1"]] as $input) {
            $run = $this->plexus()->queue('decide', $input, 'ada');

            $this->assertFalse($run->exists);
            $this->assertSame($count, Run::count());
            $this->assertSame(['refused', 'manual', null], [$run->status, $run->triggered_by, $run->input]);
            $this->assertArrayHasKey('input', $run->getAttributes());
        }
        Queue::assertNothingPushed();
    }
}
