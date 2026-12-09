<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function imported(array $limits): Version
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $version->flow->update(['settings' => [
            'limits' => $limits,
            'refused' => ['rate' => 'Slow down.'],
        ]]);

        return $version->fresh('flow');
    }

    private function ran(Version $version, ?string $caller, ?Thread $thread = null, ?string $tag = null, string $status = 'done', string $by = 'api'): Run
    {
        return Run::create([
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'thread_id' => $thread?->getKey(),
            'triggered_by' => $by,
            'caller' => $caller,
            'tag' => $tag,
            'status' => $status,
            'input' => [],
            'started_at' => now(),
        ]);
    }

    /** A run asked for through the queue: queued_at set, its start the asking time, which is how long it has waited. */
    private function waited(Version $version, ?string $caller, int $minutes, ?string $tag = null, string $by = 'manual'): Run
    {
        $asked = now()->subMinutes($minutes);

        return Run::create([
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'triggered_by' => $by,
            'caller' => $caller,
            'tag' => $tag,
            'status' => 'queued',
            'input' => [],
            'queued_at' => $asked,
            'started_at' => $asked,
        ]);
    }

    private function check(Version $version, ?string $caller, ?Thread $thread = null, ?string $tag = null)
    {
        return $this->app->make(Fences::class)->check($version->flow, $version, $thread, $caller, $tag);
    }

    public function test_the_run_after_the_maximum_is_refused_until_the_window_has_passed()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 10, 'per_hours' => 24]]);
        foreach (range(1, 9) as $_) {
            $this->ran($version, 'a');
        }
        $this->assertNull($this->check($version, 'a'));

        $this->ran($version, 'a');
        $refusal = $this->check($version, 'a');
        $this->assertSame('rate', $refusal->reason);
        $this->assertSame('Slow down.', $refusal->text);
        $this->assertNull($this->check($version, 'b'));

        $this->travel(24)->hours();
        $this->assertNull($this->check($version, 'a'));
    }

    public function test_a_limit_counts_callers_as_the_database_compares_them()
    {
        // Whether Ann and ann are one caller is the database's word, as docs/guides/fences.md says: one under MariaDB's
        // collation, two on SQLite. The host passes a caller in the form it means to count by.
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]);
        $this->ran($version, 'ann');

        $one = Run::where('caller', 'ann')->where('caller', 'Ann')->exists();
        $this->assertSame($one, $this->check($version, 'Ann') !== null);
        $this->assertNotNull($this->check($version, 'ann'));
    }

    public function test_failed_and_refused_runs_do_not_count()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 1]]);
        $this->ran($version, 'a', null, null, 'failed');
        $this->ran($version, 'a', null, null, 'refused');
        $this->ran($version, 'a');

        $this->assertNull($this->check($version, 'a'));
    }

    public function test_a_thread_limit_with_a_tag_counts_only_that_threads_runs_of_that_tag()
    {
        $version = $this->imported([['name' => 'drafts', 'by' => 'thread', 'tag' => 'draft', 'max' => 3, 'per_hours' => 24]]);
        $mine = Thread::create(['flow_id' => $version->flow_id]);
        $other = Thread::create(['flow_id' => $version->flow_id]);
        $this->ran($version, 'a', $mine, 'draft');
        $this->ran($version, 'a', $mine, 'draft');
        $this->ran($version, 'a', $mine, 'ask');
        $this->ran($version, 'a', $other, 'draft');

        $this->assertNull($this->check($version, 'a', $mine, 'draft'));

        $this->ran($version, 'a', $mine, 'draft');
        $this->assertSame('rate', $this->check($version, 'a', $mine, 'draft')->reason);
        $this->assertNull($this->check($version, 'a', $other, 'draft'));
        $this->assertNull($this->check($version, 'a', $mine, 'ask'));
        $this->assertNull($this->check($version, 'a', null, 'draft'));
    }

    public function test_a_caller_limit_with_a_tag_counts_across_threads()
    {
        $version = $this->imported([['name' => 'drafts', 'by' => 'caller', 'tag' => 'draft', 'max' => 6, 'per_hours' => 24]]);
        foreach (range(1, 6) as $_) {
            $this->ran($version, 'a', Thread::create(['flow_id' => $version->flow_id]), 'draft');
        }
        $this->ran($version, 'a', null, 'ask');

        $this->assertSame('rate', $this->check($version, 'a', Thread::create(['flow_id' => $version->flow_id]), 'draft')->reason);
        $this->assertNull($this->check($version, 'a', null, 'ask'));
    }

    public function test_a_run_without_a_caller_passes_a_caller_limit()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 24]]);
        $this->ran($version, null);
        $this->ran($version, null);

        $this->assertNull($this->check($version, null));
    }

    public function test_an_evaluation_run_is_not_counted()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 24]]);
        $this->ran($version, 'a', null, null, 'done', 'evaluation');

        $this->assertNull($this->check($version, 'a'));

        $this->ran($version, 'a');
        $this->assertSame('rate', $this->check($version, 'a')->reason);
    }

    public function test_runs_in_flight_count_against_a_limit()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 3, 'per_hours' => 24]]);
        foreach (range(1, 3) as $_) {
            $this->ran($version, 'a', null, null, 'running');
        }

        $this->assertSame('rate', $this->check($version, 'a')->reason);
        $this->assertNull($this->check($version, 'b'));
    }

    public function test_a_run_left_running_longer_than_the_abandoned_minutes_does_not_hold_a_slot()
    {
        config(['plexus.abandoned_minutes' => 15]);
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 24]]);
        $this->ran($version, 'a', null, null, 'running');

        $this->travel(16)->minutes();
        $this->assertNull($this->check($version, 'a'));

        $this->ran($version, 'a');
        $this->assertSame('rate', $this->check($version, 'a')->reason);
    }

    // Fails without: (int) of 0 or '' is 0 minutes, and a run that is being played holds no slot
    #[DataProvider('unusableMinutes')]
    public function test_a_running_run_is_not_taken_for_abandoned_when_the_abandoned_minutes_are_unusable($value)
    {
        config(['plexus.abandoned_minutes' => $value]);
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 24]]);
        $this->ran($version, 'a', null, null, 'running');

        $this->travel(5)->minutes();

        $this->assertSame('rate', $this->check($version, 'a')->reason);
    }

    public static function unusableMinutes(): array
    {
        return [[0], ['']];
    }

    public function test_another_flows_runs_are_not_counted()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 24]]);
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow']['slug'] = 'other';
        $other = $this->app->make(Plexus::class)->import($file);
        $this->ran($other, 'a');
        $this->ran($other, 'a', null, null, 'running');

        $this->assertNull($this->check($version, 'a'));
    }

    public function test_a_limit_without_a_tag_counts_the_runs_of_every_tag()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 3, 'per_hours' => 24]]);
        $this->ran($version, 'a', null, 'draft');
        $this->ran($version, 'a', null, 'ask');
        $this->ran($version, 'a');

        $this->assertSame('rate', $this->check($version, 'a', null, 'ask')->reason);
        $this->assertSame('rate', $this->check($version, 'a')->reason);
    }

    public function test_a_queued_run_that_has_not_expired_counts_as_a_running_one_does()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 24]]);
        $this->ran($version, 'a');
        $this->waited($version, 'a', 14);

        $this->assertSame('rate', $this->check($version, 'a')->reason);
    }

    public function test_a_queued_run_that_has_expired_does_not_count_though_nothing_closed_it()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 24]]);
        $this->ran($version, 'a');
        $this->waited($version, 'a', 16);

        $this->assertNull($this->check($version, 'a'));
    }

    public function test_a_queued_run_asked_for_exactly_the_minutes_ago_does_not_count()
    {
        $this->travelTo('2026-12-04 08:00:00');
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 24]]);
        $this->ran($version, 'a');
        $this->waited($version, 'a', 15);

        $this->assertNull($this->check($version, 'a'));
    }

    public function test_a_queued_run_of_another_caller_or_another_tag_or_an_evaluation_does_not_count()
    {
        $version = $this->imported([['name' => 'draft', 'by' => 'caller', 'max' => 2, 'per_hours' => 24, 'tag' => 'draft']]);
        $this->ran($version, 'a', null, 'draft');
        $this->waited($version, 'b', 1, 'draft');
        $this->waited($version, 'a', 1, 'ask');
        $this->waited($version, 'a', 1, 'draft', 'evaluation');

        $this->assertNull($this->check($version, 'a', null, 'draft'));
    }
}
