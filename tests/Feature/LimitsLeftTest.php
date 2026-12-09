<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class LimitsLeftTest extends TestCase
{
    use RefreshDatabase;

    private function imported(?array $limits): Version
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $version->flow->update(['settings' => $limits === null ? [] : [
            'limits' => $limits,
            'refused' => ['rate' => 'Slow down.'],
        ]]);

        return $version->fresh('flow');
    }

    private function ran(Version $version, ?string $caller, ?Thread $thread = null, ?string $tag = null, string $status = 'done', string $by = 'api', ?\DateTimeInterface $started = null): Run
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
            'started_at' => $started ?? now(),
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

    private function limits(Version $version, ?string $caller, ?Thread $thread = null, ?string $tag = null): array
    {
        return $this->app->make(Fences::class)->limits($version->flow, $thread, $caller, $tag);
    }

    private function used(Version $version, string $caller): ?int
    {
        return $this->limits($version, $caller)[0]['used'];
    }

    public function test_a_flow_with_no_limits_has_none()
    {
        $version = $this->imported(null);

        $this->assertSame([], $this->limits($version, 'a'));
    }

    public function test_each_limit_says_what_it_has_used_and_left_in_the_settings_order()
    {
        $version = $this->imported([
            ['name' => 'ip', 'by' => 'caller', 'max' => 10, 'per_hours' => 24],
            ['name' => 'drafts', 'by' => 'thread', 'tag' => 'draft', 'max' => 3, 'per_hours' => 24],
        ]);
        $t = Thread::create(['flow_id' => $version->flow_id]);
        $this->ran($version, 'a', $t, 'draft');
        $this->ran($version, 'a');
        $this->ran($version, 'a');

        $this->assertSame([
            ['name' => 'ip', 'by' => 'caller', 'tag' => null, 'max' => 10, 'per_hours' => 24, 'used' => 3, 'left' => 7, 'applies' => true],
            ['name' => 'drafts', 'by' => 'thread', 'tag' => 'draft', 'max' => 3, 'per_hours' => 24, 'used' => 1, 'left' => 2, 'applies' => false],
        ], $this->limits($version, 'a', $t));

        $this->assertTrue($this->limits($version, 'a', $t, 'draft')[1]['applies']);
    }

    public function test_left_is_never_below_zero()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 24]]);
        foreach (range(1, 3) as $_) {
            $this->ran($version, 'a');
        }

        $limit = $this->limits($version, 'a')[0];
        $this->assertSame(3, $limit['used']);
        $this->assertSame(0, $limit['left']);
    }

    public function test_no_caller_or_no_thread_leaves_used_and_left_null_and_the_limit_not_applying()
    {
        $version = $this->imported([
            ['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 24],
            ['name' => 'mine', 'by' => 'thread', 'max' => 2, 'per_hours' => 24],
        ]);
        $this->ran($version, 'a');

        $limits = $this->limits($version, null, null);
        $this->assertCount(2, $limits);
        foreach ($limits as $limit) {
            $this->assertNull($limit['used']);
            $this->assertNull($limit['left']);
            $this->assertFalse($limit['applies']);
        }
    }

    public function test_it_counts_as_the_refusal_counts()
    {
        config(['plexus.abandoned_minutes' => 15, 'plexus.queued.expire_minutes' => 15]);
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 50, 'per_hours' => 2]]);

        $this->ran($version, 'a', null, null, 'failed');
        $this->ran($version, 'a', null, null, 'refused');
        $this->ran($version, 'a', null, null, 'done', 'evaluation');
        $this->assertSame(0, $this->used($version, 'a'));

        $this->ran($version, 'a', null, null, 'running', 'api', now()->subMinute());
        $this->assertSame(1, $this->used($version, 'a'));

        $this->ran($version, 'a', null, null, 'running', 'api', now()->subMinutes(16));
        $this->assertSame(1, $this->used($version, 'a'));

        $this->waited($version, 'a', 14);
        $this->assertSame(2, $this->used($version, 'a'));

        $this->waited($version, 'a', 16);
        $this->assertSame(2, $this->used($version, 'a'));

        $this->ran($version, 'a', null, null, 'done', 'api', now()->subHours(3));
        $this->assertSame(2, $this->used($version, 'a'));

        $this->ran($version, 'b');
        $this->assertSame(2, $this->used($version, 'a'));
    }

    public function test_used_agrees_with_the_refusal_on_the_databases_comparison()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]);
        $this->ran($version, 'ann');

        $this->assertSame(
            $this->limits($version, 'Ann')[0]['left'] === 0,
            $this->check($version, 'Ann') !== null,
        );
    }

    public function test_a_thread_limit_with_a_tag_counts_only_the_runs_of_that_tag_on_the_thread()
    {
        $version = $this->imported([['name' => 'drafts', 'by' => 'thread', 'tag' => 'draft', 'max' => 3, 'per_hours' => 24]]);
        $thread = Thread::create(['flow_id' => $version->flow_id]);
        $this->ran($version, null, $thread, 'draft');
        $this->ran($version, null, $thread);
        $this->ran($version, null, $thread, 'other');

        $limit = $this->limits($version, null, $thread, 'draft')[0];

        $this->assertSame(1, $limit['used']);
        $this->assertSame(2, $limit['left']);
        $this->assertTrue($limit['applies']);
    }

    public function test_asking_stores_nothing()
    {
        $version = $this->imported([['name' => 'ip', 'by' => 'caller', 'max' => 2, 'per_hours' => 24]]);
        $this->ran($version, 'a');
        $before = Run::count();

        $this->limits($version, 'a');

        $this->assertSame($before, Run::count());
    }
}
