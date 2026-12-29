<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

class QueuedRowTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->decide();
    }

    public function test_a_waiting_run_is_taken_once_and_its_start_is_then_the_taking()
    {
        $this->travelTo('2026-12-04 08:00:00');
        $run = $this->queued();
        $copy = Run::find($run->getKey());
        $this->travel(14)->minutes();

        $this->assertTrue($run->take());
        $this->assertFalse($copy->take());

        $stored = $run->fresh();
        $this->assertSame('running', $stored->status);
        $this->assertSame('2026-12-04 08:14:00', $stored->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-04 08:00:00', $stored->queued_at->format('Y-m-d H:i:s'));
        $this->assertSame('running', $run->status, 'The model holds what it wrote.');
        $this->assertSame('2026-12-04 08:14:00', $run->started_at->format('Y-m-d H:i:s'), 'The model holds the start it wrote.');
    }

    public function test_a_run_that_waited_past_the_minutes_is_not_taken_and_is_closed_as_expired_once()
    {
        $run = $this->queued();
        $this->travel(16)->minutes();

        $this->assertFalse($run->take());
        $this->assertSame('queued', $run->fresh()->status);
        $this->assertTrue($run->expire());
        $this->assertFalse(Run::find($run->getKey())->expire());

        $stored = $run->fresh();
        $this->assertSame(
            ['failed', 'expired', 'The run waited on the queue for more than 15 minutes and was not played.'],
            [$stored->status, $stored->failure, $stored->error],
        );
        $this->assertNotNull($stored->finished_at);
        $this->assertNotNull($stored->started_at);
    }

    public function test_an_ending_is_written_only_over_a_row_still_in_a_status_named()
    {
        $run = $this->queued(['status' => 'running']);
        $late = Run::find($run->getKey());

        $this->assertTrue($run->close(['status' => 'failed', 'failure' => 'limit', 'error' => Run::ABANDONED, 'finished_at' => now()], 'running'));
        $this->assertFalse($late->close(['status' => 'done', 'output' => ['text' => 'Hello.'], 'finished_at' => now()], 'running'));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'limit', 'The run was abandoned.', null], [$stored->status, $stored->failure, $stored->error, $stored->output]);
        $this->assertSame(['failed', null], [$late->status, $late->output], 'A model whose ending was not written holds the row as stored.');
    }

    public function test_a_run_asked_for_14_minutes_ago_is_not_expired()
    {
        $run = $this->queued();
        $this->travel(14)->minutes();

        $this->assertFalse($run->expire());
        $this->assertSame('queued', $run->fresh()->status);
    }

    // Fails without: inQueue() and expired() reading the later of started_at and resumed_at
    public function test_a_run_sent_on_waits_on_the_queue_from_then()
    {
        $this->freezeSecond();
        $run = $this->queued(['queued_at' => now()->subHour(), 'started_at' => now()->subHour()]);
        $run->forceFill(['resumed_at' => now()])->save();
        $counted = fn () => [Run::query()->inQueue()->count(), Run::query()->expired()->count()];

        $this->assertSame([1, 0], $counted());
        $this->travel(15)->minutes();
        $this->assertSame([0, 1], $counted());
    }

    public function test_only_a_queued_run_is_expired()
    {
        foreach (['running', 'done', 'refused'] as $status) {
            $run = $this->queued(['status' => $status]);
            $this->travel(16)->minutes();

            $this->assertFalse($run->expire(), $status);
            $stored = $run->fresh();
            $this->assertSame([$status, null, null], [$stored->status, $stored->failure, $stored->error], $status);
            $this->assertNull($stored->finished_at, $status);
        }
    }

    public function test_an_output_is_stored_by_close_as_a_save_would_store_it()
    {
        $output = ['text' => 'Hello.', 'route' => [['node' => 'start', 'port' => 'out']]];
        $run = $this->queued(['status' => 'running']);

        $this->assertTrue($run->close(['status' => 'done', 'output' => $output, 'finished_at' => now(), 'duration_ms' => 12], 'running'));

        $stored = Run::find($run->getKey());
        $this->assertSame($output, $stored->output);
        $this->assertSame(['done', 12], [$stored->status, $stored->duration_ms]);
        $this->assertSame($output, $run->output);
    }

    public function test_an_ending_over_a_row_that_is_gone_answers_false_and_leaves_the_model_as_it_is()
    {
        $run = $this->queued(['status' => 'running']);
        $before = $run->getAttributes();
        Run::query()->whereKey($run->getKey())->delete();

        try {
            $written = $run->close(['status' => 'failed', 'failure' => 'limit', 'error' => Run::ABANDONED, 'finished_at' => now()], 'running');
        } catch (\Throwable $error) {
            $this->fail('close() threw '.$error::class.' for a row that is gone.');
        }

        $this->assertFalse($written);
        $this->assertSame('running', $run->status);
        $this->assertSame($before['status'], $run->getAttribute('status'));
        $this->assertNull($run->failure);
    }

    public function test_an_expiry_answers_true_when_the_row_was_deleted_right_after_the_write()
    {
        $run = $this->queued();
        $this->travel(16)->minutes();
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $run) {
            if ($done || ! str_starts_with(strtolower($query->sql), 'update') || ! in_array('expired', $query->bindings, true)) {
                return;
            }
            $done = true;
            Run::query()->whereKey($run->getKey())->delete();
        });

        try {
            $closed = $run->expire();
        } catch (\Throwable $error) {
            $this->fail('expire() threw '.$error::class.' for a row deleted right after its write.');
        }

        $this->assertTrue($closed);
        $this->assertNull(Run::find($run->getKey()));
    }

    public function test_an_ending_is_written_whole_whatever_the_model_remembered_of_the_row()
    {
        $run = $this->queued(['status' => 'running', 'error' => 'First.']);
        $stale = Run::find($run->getKey());
        Run::query()->whereKey($run->getKey())->update(['error' => 'Changed meanwhile.']);

        $this->assertTrue($stale->close(['status' => 'failed', 'failure' => 'limit', 'error' => 'First.', 'finished_at' => now()], 'running'));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'limit', 'First.'], [$stored->status, $stored->failure, $stored->error]);
        $this->assertSame('First.', $stale->error);
    }

    public function test_an_ending_over_either_of_two_statuses_is_written_over_either()
    {
        foreach (['queued', 'running'] as $status) {
            $run = $this->queued(['status' => $status]);

            $this->assertTrue($run->close(['status' => 'failed', 'failure' => 'queue', 'error' => Run::NOT_HANDED, 'finished_at' => now()], 'queued', 'running'), $status);
            $this->assertSame(['failed', 'queue', Run::NOT_HANDED], [$run->fresh()->status, $run->fresh()->failure, $run->fresh()->error], $status);
        }
    }

    public function test_the_in_queue_and_the_expired_split_the_rows_as_their_rules_say()
    {
        $this->travelTo('2026-12-04 08:00:00');
        $fresh = $this->queued(['started_at' => now()->subMinutes(14)]);
        $stale = $this->queued(['started_at' => now()->subMinutes(16)]);
        $others = collect(['running', 'done', 'failed', 'refused'])->map(fn (string $status) => $this->queued(['status' => $status, 'started_at' => now()->subMinutes(16)]));

        $this->assertSame([$fresh->getKey()], Run::inQueue()->pluck('id')->all());
        $this->assertSame([$stale->getKey()], Run::expired()->pluck('id')->all());
        $ids = $others->map->getKey()->all();
        $this->assertSame([], array_intersect($ids, Run::inQueue()->pluck('id')->all()));
        $this->assertSame([], array_intersect($ids, Run::expired()->pluck('id')->all()));
    }

    public function test_the_sentence_says_one_minute_in_the_singular()
    {
        config(['plexus.queued' => ['expire_minutes' => 1]]);

        $this->assertSame('The run waited on the queue for more than 1 minute and was not played.', Run::expiredSentence());

        config(['plexus.queued' => ['expire_minutes' => 2]]);

        $this->assertSame('The run waited on the queue for more than 2 minutes and was not played.', Run::expiredSentence());
    }

    public function test_a_config_of_nothing_does_not_expire_every_run_the_moment_it_is_asked_for()
    {
        config(['plexus.queued' => ['expire_minutes' => 0]]);
        $run = $this->queued();

        $this->assertSame([1, 0], [Run::inQueue()->count(), Run::expired()->count()]);
        $this->assertFalse($run->expire());
    }

    public function test_a_run_asked_for_exactly_the_minutes_ago_is_expired_not_in_the_queue_and_not_taken()
    {
        $this->travelTo('2026-12-04 08:00:00');
        $run = $this->queued(['started_at' => now()->subMinutes(15)]);

        $this->assertSame([$run->getKey()], Run::expired()->pluck('id')->all());
        $this->assertSame([], Run::inQueue()->pluck('id')->all());
        $this->assertFalse($run->take());
        $this->assertSame('queued', $run->fresh()->status);
        $this->assertTrue($run->expire());
        $this->assertSame('expired', $run->fresh()->failure);
    }

    public function test_the_minutes_are_the_configured_ones_and_the_sentence_says_them()
    {
        config(['plexus.queued' => ['expire_minutes' => 5]]);
        $run = $this->queued();
        $this->travel(6)->minutes();

        $this->assertSame([0, 1], [Run::inQueue()->count(), Run::expired()->count()]);
        $this->assertTrue($run->expire());
        $this->assertSame('The run waited on the queue for more than 5 minutes and was not played.', $run->fresh()->error);
    }
}
