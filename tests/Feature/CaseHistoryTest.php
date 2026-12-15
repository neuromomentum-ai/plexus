<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Models\CaseChange;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tests\Support\RecordsChecks;
use NeuroMomentum\Plexus\Tests\TestCase;

class CaseHistoryTest extends TestCase
{
    use RecordsChecks;
    use RefreshDatabase;

    /** The fixture's set, with $change over its top level. */
    private function set(array $change = []): array
    {
        return $change + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
    }

    /** The fixture's set with its first case changed so that the rules refuse it. */
    private function refused(): array
    {
        $set = $this->set();
        $set['cases'][0] = ['group' => 'ghost'] + $set['cases'][0];

        return $set;
    }

    private function normal(array $set): CaseSet
    {
        return CaseSet::fromArray($set, $this->app->make(Registry::class));
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    private function flow(string $slug = 'support'): Flow
    {
        return Flow::create(['slug' => $slug, 'name' => ucfirst($slug)]);
    }

    public function test_a_host_s_update_of_cases_is_normalised_and_hashed_as_plexus_cases_does()
    {
        $this->flow('support');
        $this->flow('other');
        $normal = $this->normal($this->set());
        // The set as written differs from the set as stored: defaults are filled in.
        $this->assertNotSame($this->set(), $normal->toArray());

        $this->plexus()->cases('support', $this->set());
        Flow::bySlug('other')->update(['cases' => $this->set()]);
        Flow::create(['slug' => 'made', 'name' => 'Made', 'cases' => $this->set()]);

        foreach (['support', 'other', 'made'] as $slug) {
            $flow = Flow::bySlug($slug);
            $this->assertSameStored($normal->toArray(), $flow->cases, $slug);
            $this->assertSame($normal->hash(), $flow->cases_hash, $slug);
        }
    }

    public function test_a_set_the_rules_refuse_throws_and_nothing_is_stored_or_recorded()
    {
        $this->flow();
        $this->plexus()->cases('support', $this->set());
        $stored = fn () => DB::connection(config('plexus.connection'))->table('plexus_flows')->where('slug', 'support')->first(['cases', 'cases_hash', 'updated_at']);
        $before = $stored();

        try {
            Flow::bySlug('support')->update(['cases' => $this->refused()]);
            $this->fail('A set the rules refuse was stored.');
        } catch (InvalidCases $error) {
            $this->assertStringContainsString('ghost', $error->getMessage());
        }

        try {
            Flow::create(['slug' => 'made', 'name' => 'Made', 'cases' => $this->refused()]);
            $this->fail('A flow was made with a set the rules refuse.');
        } catch (InvalidCases) {
        }

        // A set that is no object at all is refused as well, and never handed on to be read.
        try {
            Flow::bySlug('support')->update(['cases' => 'every case']);
            $this->fail('A string was stored as the cases.');
        } catch (InvalidCases $error) {
            $this->assertSame(['cases must be an object'], $error->problems());
        }

        $this->assertEquals($before, $stored());
        $this->assertNull(Flow::bySlug('made'));
        $this->assertSame(1, CaseChange::query()->count());
    }

    public function test_plexus_cases_records_one_change_with_hashes_and_the_sets()
    {
        $flow = $this->flow();
        $first = $this->normal($this->set());
        $second = $this->normal($this->set(['runs' => 1]));

        $this->plexus()->cases('support', $this->set());
        $this->plexus()->cases('support', $this->set(['runs' => 1]));

        $changes = $flow->caseChanges()->get();
        $this->assertCount(2, $changes);
        // Newest first.
        $this->assertSameStored([$first->toArray(), $second->toArray()], [$changes[0]->before, $changes[0]->after]);
        $this->assertSame([$first->hash(), $second->hash()], [$changes[0]->hash_before, $changes[0]->hash_after]);
        $this->assertSame([null, $first->toArray()], [$changes[1]->before, $changes[1]->after]);
        $this->assertSame([null, $first->hash()], [$changes[1]->hash_before, $changes[1]->hash_after]);
        foreach ($changes as $change) {
            $this->assertSame(['code', null], [$change->via, $change->actor]);
            $this->assertNotNull($change->created_at);
            $this->assertSame($flow->getKey(), $change->flow_id);
        }
    }

    public function test_clearing_the_cases_clears_their_hash_and_is_recorded()
    {
        $flow = $this->flow();
        $set = $this->normal($this->set());
        $this->plexus()->cases('support', $this->set());

        Flow::bySlug('support')->update(['cases' => null]);

        $this->assertNull(Flow::bySlug('support')->cases);
        $this->assertNull(Flow::bySlug('support')->cases_hash);
        $change = $flow->caseChanges()->first();
        $this->assertSameStored([$set->toArray(), null], [$change->before, $change->after]);
        $this->assertSame([$set->hash(), null], [$change->hash_before, $change->hash_after]);
        $this->assertSame(2, $flow->caseChanges()->count());
    }

    public function test_a_flow_made_by_an_import_with_cases_records_one_change_from_none()
    {
        $portable = $this->app->make(Portable::class);
        $version = $portable->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->plexus()->cases('decide', $this->set());
        $file = json_decode(json_encode($portable->export($version->fresh())), true);
        $this->assertArrayHasKey('cases', $file);
        Flow::bySlug('decide')->delete();

        $portable->import($file);

        $flow = Flow::bySlug('decide');
        $set = $this->normal($this->set());
        $this->assertSame($set->hash(), $flow->cases_hash);
        $change = $flow->caseChanges()->sole();
        $this->assertSameStored([null, $set->toArray()], [$change->before, $change->after]);
        $this->assertSame([null, $set->hash()], [$change->hash_before, $change->hash_after]);
        $this->assertSame(1, CaseChange::query()->count());
    }

    public function test_storing_the_same_set_again_records_nothing()
    {
        $flow = $this->flow();
        $this->plexus()->cases('support', $this->set());
        $this->plexus()->cases('support', $this->set());
        // As written, not as stored, and with its keys in another order: the same set once read.
        Flow::bySlug('support')->update(['cases' => array_reverse($this->set(), true)]);
        Flow::bySlug('support')->update(['cases' => $this->normal($this->set())->toArray()]);

        $this->assertSame(1, $flow->caseChanges()->count());

        // A flow made with no set records nothing either.
        $this->assertSame(0, $this->flow('other')->caseChanges()->count());
    }

    public function test_the_marks_credit_the_change()
    {
        $flow = $this->flow();

        SettingsAuthor::as('dashboard', 'ada@example.com', fn () => $this->plexus()->cases('support', $this->set()));
        SettingsAuthor::as('console', null, fn () => $this->plexus()->cases('support', $this->set(['runs' => 1])));
        $flow->update(['cases' => $this->set(['runs' => 2])]);

        $changes = $flow->caseChanges()->get();
        $this->assertSame(['code', null], [$changes[0]->via, $changes[0]->actor]);
        $this->assertSame(['console', null], [$changes[1]->via, $changes[1]->actor]);
        $this->assertSame(['dashboard', 'ada@example.com'], [$changes[2]->via, $changes[2]->actor]);
    }

    public function test_a_failed_history_insert_leaves_the_cases_as_they_were()
    {
        $this->flow();
        $this->plexus()->cases('support', $this->set());
        $before = Flow::bySlug('support')->only(['cases', 'cases_hash']);
        CaseChange::creating(fn () => throw new \RuntimeException('x'));

        try {
            $this->plexus()->cases('support', $this->set(['runs' => 1]));
            $this->fail('The save did not fail with its history row.');
        } catch (\RuntimeException $e) {
            $this->assertSame('x', $e->getMessage());
        }

        $this->assertSame($before, Flow::bySlug('support')->only(['cases', 'cases_hash']));
        $this->assertSame(1, CaseChange::query()->count());
    }

    public function test_a_save_inside_an_outer_transaction_that_the_rules_refuse_rolls_back_only_itself()
    {
        $flow = $this->flow();
        $other = $this->flow('other');
        $this->plexus()->cases('support', $this->set());
        $before = Flow::bySlug('support')->only(['cases', 'cases_hash']);

        DB::connection(config('plexus.connection'))->transaction(function () use ($other) {
            $other->update(['name' => 'Other, renamed']);
            try {
                Flow::bySlug('support')->update(['cases' => $this->refused()]);
                $this->fail('The refused set was saved.');
            } catch (InvalidCases) {
            }
            $other->update(['cases' => $this->set()]);
        });

        $this->assertSame('Other, renamed', $other->fresh()->name);
        $this->assertSame($this->normal($this->set())->hash(), $other->fresh()->cases_hash);
        $this->assertSame($before, Flow::bySlug('support')->only(['cases', 'cases_hash']));
        $this->assertSame(1, $flow->caseChanges()->count());
        $this->assertSame(1, $other->caseChanges()->count());
    }

    public function test_deleting_a_flow_deletes_its_case_changes()
    {
        $flow = $this->flow();
        $other = $this->flow('other');
        $this->plexus()->cases('support', $this->set());
        $this->plexus()->cases('other', $this->set());

        $flow->delete();

        $this->assertSame(0, CaseChange::query()->where('flow_id', $flow->getKey())->count());
        $this->assertSame(1, $other->caseChanges()->count());
    }

    public function test_a_save_that_does_not_touch_cases_does_not_read_them()
    {
        $flow = $this->flow();
        $this->plexus()->cases('support', $this->set());
        // A stored set that no longer validates here, as one whose check was unregistered: written around the model.
        DB::connection(config('plexus.connection'))->table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => json_encode($this->refused())]);
        $hash = Flow::bySlug('support')->cases_hash;
        $this->assertTrue(Flow::bySlug('support')->casesUnreadable($this->app->make(Registry::class)));

        Flow::bySlug('support')->update(['settings' => ['time_limit' => 30]]);
        Flow::bySlug('support')->update(['name' => 'Help desk']);
        $loaded = Flow::bySlug('support');
        $loaded->name = 'Front desk';
        $loaded->save();

        $stored = Flow::bySlug('support');
        $this->assertSame(['Front desk', ['time_limit' => 30]], [$stored->name, $stored->settings]);
        $this->assertSameStored($this->refused(), $stored->cases);
        $this->assertSame($hash, $stored->cases_hash);
        $this->assertSame(1, $flow->caseChanges()->count());
    }

    // Fails without: the model's saving hook taking the kept read, or storeCases() letting go of it after its save
    public function test_a_set_already_read_is_stored_with_no_second_reading_and_serves_that_one_save()
    {
        $flow = $this->flow();
        $set = $this->recording($this->set());
        $read = $this->normal($set);

        $this->assertSame([], $this->checkLevelsOf(fn () => $flow->storeCases($read)));

        $stored = Flow::bySlug('support');
        $this->assertSameStored($read->toArray(), $stored->cases);
        $this->assertSame($read->hash(), $stored->cases_hash);
        $change = $flow->caseChanges()->sole();
        $this->assertSame([null, $read->hash()], [$change->hash_before, $change->hash_after]);

        $flow->update(['cases' => null]);
        $this->assertNotSame([], $this->checkLevelsOf(fn () => $flow->update(['cases' => $read->toArray()])));
    }

    // Fails without: storeCases() letting go of the read when its save throws
    public function test_a_save_that_fails_keeps_no_read_for_the_next()
    {
        $flow = $this->flow();
        $read = $this->normal($this->recording($this->set()));
        $fails = true;
        CaseChange::creating(function () use (&$fails) {
            if ($fails) {
                throw new \RuntimeException('x');
            }
        });

        try {
            $flow->storeCases($read);
            $this->fail('The save did not fail with its history row.');
        } catch (\RuntimeException $e) {
            $this->assertSame('x', $e->getMessage());
        }
        $this->assertNull(Flow::bySlug('support')->cases);

        $fails = false;
        $this->assertNotSame([], $this->checkLevelsOf(fn () => $flow->save()));
        $this->assertSame($read->hash(), Flow::bySlug('support')->cases_hash);
    }

    // Fails without: the saving hook comparing the kept read's array with the cases about to be stored
    public function test_cases_a_hosts_saving_hook_changes_are_read_and_hashed_though_a_read_is_kept()
    {
        // Registered before the model is first made, so it is asked before the package's own hook.
        Flow::saving(function (Flow $flow) {
            if (is_array($flow->cases)) {
                $flow->cases = ['runs' => 2] + $flow->cases;
            }
        });
        $flow = $this->flow();

        $flow->storeCases($this->normal($this->set()));

        $expected = $this->normal($this->set(['runs' => 2]));
        $stored = Flow::bySlug('support');
        $this->assertSameStored($expected->toArray(), $stored->cases);
        $this->assertSame($expected->hash(), $stored->cases_hash);
        $this->assertSame($expected->hash(), $flow->caseChanges()->sole()->hash_after);
    }
}
