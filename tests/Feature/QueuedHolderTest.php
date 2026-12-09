<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** holder(): the run that holds a key, as one who asks again is answered of it. */
class QueuedHolderTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->decide();
    }

    private function holder(string $key): ?Run
    {
        return $this->app->make(QueuedRuns::class)->holder($this->flow, $key);
    }

    public function test_a_key_no_run_holds_and_one_another_flows_run_holds_answer_null_and_write_nothing()
    {
        Event::fake([RunEnded::class]);
        $other = Flow::create(['slug' => 'other', 'name' => 'Other']);
        Run::create([
            'flow_id' => $other->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'manual', 'status' => 'queued',
            'input' => [], 'queued_at' => now()->subMinutes(30), 'started_at' => now()->subMinutes(30), 'request_key' => 'order-7',
        ]);
        $before = Run::query()->get()->map->getAttributes()->all();

        $this->assertNull($this->holder('order-7'));
        $this->assertNull($this->holder('order-8'));

        $this->assertSame($before, Run::query()->get()->map->getAttributes()->all());
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_a_waiting_run_asked_for_14_minutes_ago_is_answered_queued_and_nothing_is_written()
    {
        Event::fake([RunEnded::class]);
        $run = $this->queued(['request_key' => 'order-7', 'queued_at' => now()->subMinutes(14), 'started_at' => now()->subMinutes(14)]);
        $before = $run->fresh()->getAttributes();

        $held = $this->holder('order-7');

        $this->assertNotNull($held, 'A run holds the key.');
        $this->assertTrue($held->is($run));
        $this->assertSame('queued', $held->status);
        $this->assertSame($before, $run->fresh()->getAttributes());
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_one_asked_for_16_minutes_ago_is_closed_as_expired_with_the_event_raised_once()
    {
        Event::fake([RunEnded::class]);
        $run = $this->queued(['request_key' => 'order-7', 'queued_at' => now()->subMinutes(16), 'started_at' => now()->subMinutes(16)]);

        $held = $this->holder('order-7');

        $this->assertNotNull($held, 'A run holds the key.');
        $this->assertTrue($held->is($run));
        $this->assertSame(['failed', 'expired'], [$held->status, $held->failure]);
        $this->assertNotNull($held->finished_at);
        $stored = $run->fresh();
        $this->assertSame(['failed', 'expired'], [$stored->status, $stored->failure]);
        $this->assertNotNull($stored->finished_at);
        Event::assertDispatchedTimes(RunEnded::class, 1);

        $again = $this->holder('order-7');

        $this->assertNotNull($again, 'A run holds the key.');
        $this->assertSame(['failed', 'expired'], [$again->status, $again->failure]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_a_done_run_is_answered_as_it_is()
    {
        Event::fake([RunEnded::class]);
        $run = $this->queued(['request_key' => 'order-7', 'queued_at' => now()->subMinutes(30), 'started_at' => now()->subMinutes(30)]);
        $run->close(['status' => 'done', 'output' => ['text' => 'Noted.'], 'finished_at' => now()], 'queued');

        $held = $this->holder('order-7');

        $this->assertNotNull($held, 'A run holds the key.');
        $this->assertSame(['done', ['text' => 'Noted.']], [$held->status, $held->output]);
        Event::assertNotDispatched(RunEnded::class);
    }
}
