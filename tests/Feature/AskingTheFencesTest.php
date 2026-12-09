<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Exceptions\NotOfThisFlow;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Fences\Admission;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\TestCase;

class AskingTheFencesTest extends TestCase
{
    use RefreshDatabase;

    private function file(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** The decide flow, active, with these settings. */
    private function imported(array $settings = []): Version
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $data = $this->file();
        $data['version']['graph']['nodes'][1]['config']['model'] = 'm1';
        $version = $this->plexus()->import($data);
        $version->flow->update(['settings' => $settings, 'active_version_id' => $version->getKey()]);

        return $version->fresh('flow');
    }

    private function budget(array $over = []): array
    {
        return $over + ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0];
    }

    private function spent(Version $version, float $usd): void
    {
        $run = Run::create([
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'triggered_by' => 'api',
            'status' => 'done',
            'input' => [],
            'started_at' => now('UTC'),
        ]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => $usd, 'started_at' => now('UTC')]);
    }

    private function ran(Version $version, ?string $caller, ?Thread $thread = null, ?string $tag = null): Run
    {
        return Run::create([
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'thread_id' => $thread?->getKey(),
            'triggered_by' => 'api',
            'caller' => $caller,
            'tag' => $tag,
            'status' => 'done',
            'input' => [],
            'started_at' => now(),
        ]);
    }

    public function test_a_flow_with_nothing_in_the_way_is_admitted()
    {
        $this->imported();

        $admission = $this->plexus()->admission('decide');

        $this->assertInstanceOf(Admission::class, $admission);
        $this->assertTrue($admission->admitted);
        $this->assertNull($admission->reason);
        $this->assertSame('', $admission->text);
        $this->assertSame([], $admission->limits);
    }

    public function test_an_unpriced_model_is_refused_with_its_words()
    {
        $version = $this->imported(['budget' => $this->budget(), 'refused' => ['unpriced' => 'Not priced.']]);
        $graph = $this->file();
        $graph['version']['graph']['nodes'][1]['config']['model'] = 'nameless';
        $version->flow->update(['active_version_id' => $this->plexus()->import($graph)->getKey()]);
        $admission = $this->plexus()->admission('decide');
        $this->assertFalse($admission->admitted);
        $this->assertSame('unpriced', $admission->reason);
        $this->assertSame('Not priced.', $admission->text);
    }

    public function test_a_resting_flow_is_refused_with_its_words()
    {
        $version = $this->imported([
            'breaker' => ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10],
            'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 3, 'per_hours' => 1]],
            'refused' => ['resting' => 'Resting for a while.'],
        ]);
        $this->ran($version, 'user-42');
        Cache::put('plexus:breaker:'.$version->flow_id, ['failures' => [], 'until' => now()->addMinutes(5)->getTimestamp()], 600);
        $this->assertTrue($this->app->make(Breaker::class)->resting($version->flow), 'The test must rest the flow as the breaker keeps it.');

        $admission = $this->plexus()->admission('decide', null, 'user-42');

        $this->assertFalse($admission->admitted);
        $this->assertSame('resting', $admission->reason);
        $this->assertSame('Resting for a while.', $admission->text);
        $this->assertSame(1, $admission->limits[0]['used']);
        $this->assertSame(2, $admission->limits[0]['left']);
    }

    public function test_a_spent_budget_is_refused_with_its_words()
    {
        $version = $this->imported(['budget' => $this->budget(), 'refused' => ['budget' => 'Closed for today.']]);
        $this->spent($version, 1.0);

        $admission = $this->plexus()->admission('decide');

        $this->assertFalse($admission->admitted);
        $this->assertSame('budget', $admission->reason);
        $this->assertSame('Closed for today.', $admission->text);
    }

    public function test_a_limit_held_is_refused_with_its_words()
    {
        $version = $this->imported([
            'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]],
            'refused' => ['rate' => 'Slow down.'],
        ]);
        $this->ran($version, 'user-42');

        $admission = $this->plexus()->admission('decide', null, 'user-42');

        $this->assertFalse($admission->admitted);
        $this->assertSame('rate', $admission->reason);
        $this->assertSame('Slow down.', $admission->text);
        $this->assertSame(1, $admission->limits[0]['used']);
        $this->assertSame(0, $admission->limits[0]['left']);
    }

    public function test_a_budget_refusal_says_which_period_refused()
    {
        $this->travelTo(now('UTC')->startOfMonth()->addDays(2)->addHours(12));
        $version = $this->imported(['budget' => $this->budget(['day' => 1.0, 'month' => 5.0])]);

        $this->spent($version, 1.0);
        $admission = $this->plexus()->admission('decide');
        $this->assertSame('budget', $admission->reason);
        $this->assertSame('day', $admission->period);

        // Spent on an earlier day: the day is clear, the month is not.
        Run::query()->delete();
        $this->travelTo(now('UTC')->subDay());
        $this->spent($version, 5.0);
        $this->travelTo(now('UTC')->addDay());
        $admission = $this->plexus()->admission('decide');
        $this->assertSame('budget', $admission->reason);
        $this->assertSame('month', $admission->period);

        // Another reason, and an admission, have none.
        Run::query()->delete();
        $this->assertNull($this->plexus()->admission('decide')->period);
        $version->flow->update(['settings' => ['limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]]);
        $this->ran($version, 'user-42');
        $rate = $this->plexus()->admission('decide', null, 'user-42');
        $this->assertSame('rate', $rate->reason);
        $this->assertNull($rate->period);
    }

    public function test_a_refusal_for_budget_still_lists_the_limits_counts()
    {
        $version = $this->imported([
            'budget' => $this->budget(),
            'limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 3, 'per_hours' => 1]],
        ]);
        $this->spent($version, 1.0);
        $this->ran($version, 'user-42');

        $admission = $this->plexus()->admission('decide', null, 'user-42');

        $this->assertSame('budget', $admission->reason);
        $this->assertSame(1, $admission->limits[0]['used']);
        $this->assertSame(2, $admission->limits[0]['left']);
    }

    public function test_a_host_fences_overriding_the_two_argument_refuse_keeps_its_words_and_the_period()
    {
        $version = $this->imported(['budget' => $this->budget()]);
        $this->spent($version, 1.0);
        $this->app->bind(Fences::class, fn ($app) => new class($app->make(Registry::class), $app->make(Breaker::class)) extends Fences
        {
            protected function refuse(Flow $flow, string $reason): Refusal
            {
                return new Refusal($reason, 'Host words for '.$reason.'.');
            }
        });

        $admission = $this->plexus()->admission('decide');

        $this->assertSame('budget', $admission->reason);
        $this->assertSame('day', $admission->period);
        $this->assertSame('Host words for budget.', $admission->text);
    }

    public function test_the_verdict_is_the_bound_fences_own()
    {
        $this->imported();
        $this->app->bind(Fences::class, fn ($app) => new class($app->make(Registry::class), $app->make(Breaker::class)) extends Fences
        {
            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                return new Refusal('rate', 'Bound.');
            }
        });

        $admission = $this->plexus()->admission('decide');

        $this->assertSame('Bound.', $admission->text);
        $this->assertSame('rate', $admission->reason);
    }

    public function test_an_unknown_flow_a_flow_with_no_active_version_and_another_flows_thread_or_version_throw()
    {
        $plexus = $this->plexus();

        try {
            $plexus->admission('nowhere');
            $this->fail('An unknown flow should throw.');
        } catch (UnknownFlow) {
            $this->assertTrue(true);
        }

        $a = $plexus->import($this->file());
        try {
            $plexus->admission('decide');
            $this->fail('A flow with no active version should throw.');
        } catch (NoActiveVersion) {
            $this->assertTrue(true);
        }

        $a->flow->update(['active_version_id' => $a->getKey()]);
        $other = $this->file();
        $other['flow'] = ['slug' => 'other', 'name' => 'Other'];
        $b = $plexus->import($other);
        $this->app->bind(Fences::class, fn ($app) => new class($app->make(Registry::class), $app->make(Breaker::class)) extends Fences
        {
            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                throw new \LogicException('The fences are not asked about another flow\'s version or thread.');
            }

            public function limits(Flow $flow, ?Thread $thread, ?string $caller, ?string $tag): array
            {
                throw new \LogicException('The fences are not asked about another flow\'s version or thread.');
            }
        });

        try {
            $plexus->admission('decide', null, null, null, $b);
            $this->fail('A version of another flow should throw.');
        } catch (NotOfThisFlow $error) {
            $this->assertStringContainsString('other', $error->getMessage());
        }

        $this->expectException(NotOfThisFlow::class);
        $plexus->admission('decide', $plexus->thread('other'));
    }

    public function test_a_version_given_is_the_one_asked()
    {
        $this->imported(['budget' => $this->budget(), 'refused' => ['unpriced' => 'Not priced.']]);
        $draft = $this->file();
        $draft['version']['graph']['nodes'][1]['config']['model'] = 'nameless';
        $draft = $this->plexus()->import($draft);

        $asked = $this->plexus()->admission('decide', version: $draft);
        $this->assertSame('unpriced', $asked->reason);

        $this->assertTrue($this->plexus()->admission('decide')->admitted);
    }

    public function test_asking_stores_nothing_touches_no_thread_and_tells_the_breaker_nothing()
    {
        $version = $this->imported([
            'breaker' => ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10],
            'limits' => [['name' => 'ip', 'by' => 'thread', 'max' => 1, 'per_hours' => 1]],
        ]);
        $thread = $this->plexus()->thread('decide', 'user-42');
        $this->ran($version, null, $thread);
        $key = 'plexus:breaker:'.$version->flow_id;
        Cache::put($key, ['failures' => [now()->getTimestamp() - 30], 'until' => null], 600);
        $updated = $thread->fresh()->updated_at;
        $this->travelTo(now()->addHour());
        $breaker = \Mockery::mock(Breaker::class, [$this->app->make('cache.store')])->makePartial();
        $breaker->shouldNotReceive('report');
        $this->app->instance(Breaker::class, $breaker);
        $before = [Run::count(), Message::count(), Thread::count(), Cache::get($key)];

        $this->plexus()->admission('decide', $thread, 'user-42');

        $this->assertSame($before, [Run::count(), Message::count(), Thread::count(), Cache::get($key)]);
        $this->assertEquals($updated, $thread->fresh()->updated_at);
    }

    public function test_asking_takes_no_lock_even_for_a_flow_with_a_limit()
    {
        $this->imported(['limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]);
        $this->app->instance(Lock::class, new class extends Lock
        {
            public function hold(string $what, \Closure $then): mixed
            {
                throw new \LogicException('Asking must not take a lock.');
            }
        });

        $admission = $this->plexus()->admission('decide', null, 'user-42');

        $this->assertTrue($admission->admitted);
    }

    public function test_to_array_is_the_five_keys()
    {
        $this->imported();

        $this->assertSame(
            ['admitted' => true, 'reason' => null, 'period' => null, 'text' => '', 'limits' => []],
            $this->plexus()->admission('decide')->toArray(),
        );
    }
}
