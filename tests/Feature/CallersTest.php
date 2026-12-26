<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\DraftsCallers;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Versions\Pins;

class CallersTest extends TestCase
{
    use DraftsCallers;
    use RefreshDatabase;
    use WithoutForeignKeys;

    // Fails without: callers read by the state, by another flow and by the called flow's name, in this order
    public function test_the_active_and_the_passed_versions_of_other_flows_that_call_a_flow_are_its_callers(): void
    {
        $note = $this->flow('customer-note');
        $called = $this->active($note);
        $this->active($this->flow('customer-notes'));
        $welcome = $this->flow('welcome');
        $retired = $this->active($welcome, ['customer-note'], 'first');
        $passed = $this->passed($this->draft($welcome, ['customer-note'], 'second'));
        $alsoPassed = $this->passed($this->draft($welcome, ['customer-note'], 'third'));
        $active = $this->active($welcome, ['customer-note'], 'fourth');
        $thanks = $this->active($this->flow('thanks'), ['customer-notes', 'customer-note']);
        $asks = $this->flow('asks');
        $asksPassed = $this->passed($this->draft($asks, ['customer-note']));
        $this->draft($asks, ['customer-note'], 'drafted');
        $this->active($this->flow('billing'), ['customer-notes']);
        // No graph calls its own flow, so a row that would is written past the model.
        DB::table('plexus_versions')->where('id', $called->getKey())->update([
            'graph' => json_encode($thanks->graph),
            'host' => json_encode(['flow:customer-note' => $called->hash]),
        ]);

        $callers = $this->pins()->callers($note);

        $this->assertSame('retired', $retired->fresh()->state);
        $this->assertSame(
            [$thanks->getKey(), $active->getKey(), $asksPassed->getKey(), $passed->getKey(), $alsoPassed->getKey()],
            $callers->modelKeys(),
        );
    }

    // Fails without: the callers read with their pins, whatever version is active now
    public function test_a_caller_is_listed_with_the_version_it_calls(): void
    {
        $note = $this->flow('customer-note');
        $first = $this->active($note);
        $this->active($this->flow('thanks'), ['customer-note']);
        $this->active($note, step: 'later');

        $caller = $this->pins()->callers($note)->sole();

        $this->assertSame([$first->hash, 'Thanks'], [Pins::of($caller)['customer-note'], $caller->flow->name]);
    }

    // Fails without: the graph asked whether it calls the flow, where the host's components hold the key
    public function test_a_global_of_a_flows_name_makes_no_caller(): void
    {
        $this->app->make(Plexus::class)->version('flow:customer-note', '3');
        $note = $this->flow('customer-note');
        $global = $this->active($this->flow('thanks'));

        $this->assertSame('3', $global->host['flow:customer-note']);
        $this->assertCount(0, $this->pins()->callers($note));
    }

    // Fails without: the callers of its flow asked before a version is deleted
    public function test_a_version_that_is_called_cannot_be_deleted(): void
    {
        $note = $this->flow('customer-note');
        $called = $this->active($note);
        $caller = $this->active($this->flow('thanks'), ['customer-note']);
        $this->active($note, step: 'later');

        try {
            $called->fresh()->delete();
            $this->fail('The version was deleted.');
        } catch (\RuntimeException $refused) {
            $this->assertSame('Version 1 is called by a version of another flow and cannot be deleted.', $refused->getMessage());
        }

        $this->assertTrue($called->is($this->pins()->called($caller, 'customer-note')));
    }

    // Fails without: only a caller that is active or passed, and pins this version, keeping it
    public function test_one_only_a_draft_calls_can(): void
    {
        $note = $this->flow('customer-note');
        $first = $this->active($note);
        $this->draft($this->flow('thanks'), ['customer-note']);
        $this->active($note, step: 'later');
        $this->active($this->flow('welcome'), ['customer-note']);

        $this->assertTrue($first->fresh()->delete());
        $this->assertNull($first->fresh());
    }

    // Fails without: a flow that is not found passed over, where a version is deleted
    public function test_a_version_whose_flow_is_gone_can_be_deleted(): void
    {
        $version = $this->active($this->flow('customer-note'));

        $this->withoutForeignKeys(function () use ($version) {
            DB::table('plexus_versions')->where('id', $version->getKey())->update(['flow_id' => 999999]);

            $this->assertTrue($version->fresh()->delete());
        });
    }

    // Fails without: prune leaving every version stored
    public function test_prune_leaves_a_version_that_is_called(): void
    {
        $note = $this->flow('customer-note');
        $called = $this->active($note);
        $this->active($this->flow('thanks'), ['customer-note']);
        $this->active($note, step: 'later');

        $this->travel(400)->days();
        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertNotNull($called->fresh());
    }

    // Fails without: Version::draftAgain() reading the active versions afresh, and drafting only where a pin differs
    public function test_a_draft_again_takes_the_version_active_now(): void
    {
        $note = $this->flow('customer-note');
        $this->active($note);
        $thanks = $this->flow('thanks');
        $version = $this->active($thanks, ['customer-note']);
        $version->update(['layout' => ['call-0' => ['x' => 40, 'y' => 80]]]);
        $this->draft($thanks, ['customer-note'], 'other');
        $later = $this->draft($note, step: 'later');
        // Another process activates it: the version read here is still the one before.
        DB::table('plexus_flows')->where('id', $note->getKey())->update(['active_version_id' => $later->getKey()]);

        $draft = $version->draftAgain('ann');

        $this->assertSame(
            [3, 'draft', 'ann', 'Version 1 again, with the versions it calls as they are now.', $later->hash],
            [$draft->number, $draft->state, $draft->author, $draft->note, $draft->host['flow:customer-note']],
        );
        $this->assertSameStored([$version->graph, ['call-0' => ['x' => 40, 'y' => 80]]], [$draft->graph, $draft->fresh()->positions()]);
        $this->assertTrue($draft->is($draft->fresh()->draftAgain()));
        $this->assertTrue($draft->is($version->draftAgain()));
        $this->assertSame(3, $thanks->versions()->count());
    }

    // Fails without: only the versions called deciding whether there is something to draft
    public function test_a_draft_again_makes_nothing_for_another_component_that_changed(): void
    {
        $this->active($this->flow('customer-note'));
        $version = $this->active($this->flow('thanks'), ['customer-note']);
        $this->app->make(Plexus::class)->version('node:output', 'changed-for-this-test');

        $this->assertTrue($version->is($version->draftAgain()));
    }

    private function pins(): Pins
    {
        return $this->app->make(Pins::class);
    }
}
