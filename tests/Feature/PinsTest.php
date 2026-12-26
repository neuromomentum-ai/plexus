<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Tests\Support\DraftsCallers;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Versions\Pins;

class PinsTest extends TestCase
{
    use DraftsCallers;
    use RefreshDatabase;

    // Fails without: the called flow's active version among the components a draft hashes
    public function test_a_drafted_version_keeps_the_hash_of_the_called_flows_active_version(): void
    {
        $note = $this->flow('customer-note');
        $thanks = $this->flow('thanks');
        $called = $this->active($note);

        $caller = $this->draft($thanks, ['customer-note']);
        $graph = $caller->graph($this->app->make(Registry::class));

        $this->assertSame(['flow:customer-note' => $called->hash, 'node:subflow' => '1'], $caller->host);
        $this->assertSame(hash('sha256', Canonical::json(['graph' => $graph->toArray(), 'knowledge' => [], 'host' => $caller->host])), $caller->hash);
    }

    // Fails without: the pin compared with the version of the called flow that is active now
    public function test_a_new_active_version_of_the_called_flow_makes_the_callers_components_changed(): void
    {
        $note = $this->flow('customer-note');
        $this->active($note);
        $thanks = $this->flow('thanks');
        $active = $this->active($thanks, ['customer-note']);
        $other = $this->draft($thanks, ['customer-note'], 'other');
        $this->assertFalse($other->componentsChanged());

        $this->active($note, step: 'later');

        $this->assertTrue($other->componentsChanged());
        $this->assertSame(ComponentsChanged::SENTENCE, $other->whyNotActivatableAsStored());
        $this->assertNull($active->whyNotActivatableAsStored());
    }

    // Fails without: a draft that takes the version active now, whatever an earlier version of the same graph pins
    public function test_the_same_graph_drafted_again_takes_the_new_pin(): void
    {
        $note = $this->flow('customer-note');
        $this->active($note);
        $thanks = $this->flow('thanks');
        $first = $this->draft($thanks, ['customer-note']);
        $later = $this->active($note, step: 'later');

        $second = $this->draft($thanks, ['customer-note']);

        $this->assertSame([2, $later->hash], [$second->number, $second->host['flow:customer-note']]);
        $this->assertNotSame($first->hash, $second->hash);
    }

    // Fails without: Pins::called() finding the version by the pin and not by what is active
    public function test_the_version_called_is_found_by_its_hash_whatever_is_active(): void
    {
        $note = $this->flow('customer-note');
        $called = $this->active($note);
        $caller = $this->draft($this->flow('thanks'), ['customer-note']);
        $this->active($note, step: 'later');

        $this->assertTrue($called->is($this->pins()->called($caller, 'customer-note')));
        $this->assertNull($this->pins()->called($caller, 'another'));
    }

    // Fails without: null for a pin whose version, or whose flow, is no longer stored, and Pins bound scoped
    public function test_a_pin_whose_version_or_flow_is_gone_finds_none(): void
    {
        $note = $this->flow('customer-note');
        $called = $this->active($note);
        $caller = $this->draft($this->flow('thanks'), ['customer-note']);
        $this->active($note, step: 'later');
        $this->pins()->know([$caller]);

        $called->fresh()->delete();
        // Read afresh, as the next request does.
        $this->app->forgetScopedInstances();
        $this->assertNull($this->pins()->called($caller, 'customer-note'));

        $note->delete();
        $this->app->forgetScopedInstances();
        $this->assertNull($this->pins()->called($caller, 'customer-note'));
    }

    // Fails without: the components of a graph that calls no flow left as the registry gives them, with nothing read
    public function test_a_version_that_calls_no_flow_keeps_its_hash_and_reads_nothing(): void
    {
        $this->app->make(Plexus::class)->version('prompts', '7');
        $registry = $this->app->make(Registry::class);
        $version = $this->draft($this->flow('thanks'));
        $graph = $version->graph($registry);
        $host = $registry->versionsFor($graph->uses());

        $this->assertSame(['prompts' => '7'], $host);
        $this->assertSame(hash('sha256', Canonical::json(['graph' => $graph->toArray(), 'knowledge' => [], 'host' => $host])), $version->hash);
        $this->assertSame(0, $this->statements(function () use ($version, $graph) {
            $this->assertSame([], $this->pins()->now([]));
            $this->assertSame([], $this->pins()->problems($graph->nodes(), null, false));
            $this->assertFalse($version->componentsChangedWith($graph));
        }));
    }

    // Fails without: Version::activate() making Pins forget what it read
    public function test_an_activation_is_seen_in_the_same_process(): void
    {
        $note = $this->flow('customer-note');
        $first = $this->active($note);
        $thanks = $this->flow('thanks');
        $this->assertSame($first->hash, $this->draft($thanks, ['customer-note'])->host['flow:customer-note']);

        $later = $this->draft($note, step: 'later');
        $later->activate();

        $this->assertSame($later->hash, $this->draft($thanks, ['customer-note'])->host['flow:customer-note']);
    }

    // Fails without: a pin read from the version's own nodes, and put over a global of the same name
    public function test_a_global_a_host_named_with_the_prefix_stays_a_global(): void
    {
        $this->app->make(Plexus::class)->version('flow:shared', '3');
        $shared = $this->active($this->flow('shared'));
        $thanks = $this->flow('thanks');

        $callsNothing = $this->draft($thanks);
        $caller = $this->draft($thanks, ['shared']);

        $this->assertSame(['flow:shared' => '3'], $callsNothing->host);
        $this->assertSame([], Pins::of($callsNothing));
        $this->assertSame(['shared' => $shared->hash], Pins::of($caller));
    }

    // Fails without: the memory of now(), which each version's comparison would else ask again
    public function test_the_called_flows_are_read_once_for_many_versions(): void
    {
        $this->active($this->flow('customer-note'));
        $thanks = $this->flow('thanks');
        $versions = array_map(fn (int $n) => $this->draft($thanks, ['customer-note'], "step-{$n}"), range(1, 10));
        $this->pins()->forget();

        $this->assertSame(1, $this->statements(function () use ($versions) {
            foreach ($versions as $version) {
                $this->assertFalse($version->componentsChanged());
            }
        }));
    }

    // Fails without: the active versions a draft is judged by read a level at a time, and pinned from the same memory
    public function test_a_draft_reads_the_versions_it_calls_once_however_many(): void
    {
        $graphs = [];
        foreach ([2, 6] as $many) {
            $slugs = array_map(fn (int $n) => "called-{$many}-{$n}", range(1, $many));
            array_map(fn (string $slug) => $this->active($this->flow($slug)), $slugs);
            $graphs[$many] = [$slugs, $this->draft($this->flow("caller-{$many}"), $slugs)->graph['nodes']];
        }

        foreach ($graphs as [$slugs, $nodes]) {
            $this->pins()->forget();
            $this->assertSame(2, $this->statements(fn () => $this->assertSame([], $this->pins()->problems($nodes, null, false))));
            $this->assertSame(0, $this->statements(fn () => $this->assertCount(count($slugs), $this->pins()->now($slugs))));
        }
    }

    // Fails without: Pins::know() reading a level's flows in one statement and its versions in one, for called() to find
    public function test_the_versions_many_callers_call_are_read_a_level_at_a_time(): void
    {
        $leaf = $this->active($this->flow('leaf'));
        $callers = [];
        $called = [];
        foreach (range(1, 12) as $n) {
            $called[$n] = $this->active($this->flow("middle-{$n}"), ['leaf']);
            $callers[$n] = $this->draft($this->flow("caller-{$n}"), ["middle-{$n}"]);
        }

        foreach ([2, 12] as $many) {
            $this->pins()->forget();
            $asked = array_slice($callers, 0, $many, true);
            $this->assertSame(4, $this->statements(fn () => $this->pins()->know($asked)));
            $this->assertSame(0, $this->statements(function () use ($asked, $called, $leaf) {
                foreach ($asked as $n => $caller) {
                    $middle = $this->pins()->called($caller, "middle-{$n}");
                    $this->assertTrue($called[$n]->is($middle));
                    $this->assertTrue($leaf->is($this->pins()->called($middle, 'leaf')));
                }
            }));
        }
    }

    // Fails without: Pins::problems() reading what all the called versions call before a chat flow asks whether each waits
    public function test_a_chat_draft_reads_what_it_calls_a_level_at_a_time(): void
    {
        $slugs = array_map(fn (int $n) => "middle-{$n}", range(1, 6));
        foreach ($slugs as $slug) {
            $this->active($this->flow("{$slug}-leaf"));
            $this->active($this->flow($slug), ["{$slug}-leaf"]);
        }

        foreach ([2, 6] as $many) {
            $nodes = array_map(fn (string $slug) => ['id' => $slug, 'type' => 'subflow', 'config' => ['flow' => $slug]], array_slice($slugs, 0, $many));
            $this->pins()->forget();
            $this->assertSame(4, $this->statements(fn () => $this->assertSame([], $this->pins()->problems($nodes, null, true))));
        }
    }

    // Fails without: Pins::know() ending where no version pins one
    public function test_versions_that_call_nothing_are_known_with_no_statement(): void
    {
        $thanks = $this->flow('thanks');
        $versions = [$this->draft($thanks), $this->draft($thanks, step: 'other')];

        $this->assertSame(0, $this->statements(fn () => $this->pins()->know($versions)));
    }

    private function pins(): Pins
    {
        return $this->app->make(Pins::class);
    }

    /** How many statements $do asks. */
    private function statements(\Closure $do): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $do();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }
}
