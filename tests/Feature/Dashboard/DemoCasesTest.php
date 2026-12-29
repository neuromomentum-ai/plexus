<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/**
 * The demo's flow `cased`, which the browser tests of a flow's cases (resources/dashboard/e2e/cases.spec.ts) stand on:
 * four cases in two groups, played five times and judged, and the two changes of its cases that led to them. It has one
 * run, done, for resources/dashboard/e2e/save-as-case.spec.ts.
 */
class DemoCasesTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(DemoServiceProvider::class);
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    public function test_the_flow_holds_four_cases_in_two_groups_that_read_here(): void
    {
        $answer = $this->getJson('/plexus/api/flows/cased/cases')->assertOk();

        $this->assertSame([], $answer->json('problems'));
        $this->assertSame(Flow::where('slug', 'cased')->firstOrFail()->cases_hash, $answer->json('stamp'));
        $this->assertSame(5, $answer->json('set.runs'));
        // In the order the set holds them, which a server whose JSON type sorts keys does not keep.
        $this->assertSame($this->storedKeyOrderIsKept() ? ['declining', 'answering'] : ['answering', 'declining'], array_keys($answer->json('set.groups')));
        $this->assertSame('demo-judge', $answer->json('set.judge.model'));
        $this->assertSame(['declining-1', 'declining-2', 'answering-1', 'answering-2'], array_column($answer->json('set.cases'), 'id'));
        $this->assertCount(2, $answer->json('set.cases.3.good'));
        $this->assertTrue($answer->json('can_change'));

        $this->assertSame(
            ['count' => 4, 'groups' => 2, 'runs' => 5, 'readable' => true, 'can_read' => true, 'can_change' => true, 'threw' => null],
            $this->getJson('/plexus/api/flows/cased')->assertOk()->json('cases_box'),
        );
    }

    // Fails without: the run that e2e/save-as-case.spec.ts saves as a case.
    public function test_it_has_a_done_run_to_save_as_a_case(): void
    {
        $run = Flow::where('slug', 'cased')->firstOrFail()->runs()->sole();

        $answer = $this->getJson("/plexus/api/flows/cased/runs/{$run->getKey()}/case")->assertOk();

        $this->assertSame([['text' => 'What do you build?']], $answer->json('turns'));
        $this->assertSame('Hello.', $answer->json('answer.text'));
    }

    public function test_its_two_changes_are_read_newest_first_each_by_whom_through_what_and_from_which_set(): void
    {
        $changes = $this->getJson('/plexus/api/flows/cased/case-changes')->assertOk()->assertJsonPath('next_page', null)->json('data');

        $this->assertSame(
            [['2026-12-05T10:12:00Z', 'ada@example.com', 'dashboard'], ['2026-12-04T16:40:00Z', null, 'console']],
            array_map(fn (array $change) => [$change['at'], $change['actor'], $change['via']], $changes),
        );
        $this->assertSame([['what' => 'The case answering-2, its good examples', 'was' => '1', 'became' => '2']], $changes[0]['changes']);
        // The set made says its runs, groups and judge, then its cases once.
        $this->assertSame(['The runs', 'The group declining', 'The group answering', 'The judge', 'The whole set'], array_column($changes[1]['changes'], 'what'));
        $this->assertSame(['what' => 'The whole set', 'was' => '0 cases', 'became' => '4 cases'], $changes[1]['changes'][4]);
        $this->assertNull($changes[1]['hash_before']);
        $this->assertSame($changes[1]['hash_after'], $changes[0]['hash_before']);
        $this->assertSame(Flow::where('slug', 'cased')->firstOrFail()->cases_hash, $changes[0]['hash_after']);

        // The set before the newer change holds answering-2 with its one good example.
        $before = $this->getJson('/plexus/api/flows/cased/case-changes?change='.$changes[0]['id'])->assertOk();
        $this->assertCount(1, $before->json('set.cases.3.good'));

        // The cases' answer carries the same two.
        $this->assertSame($changes, $this->getJson('/plexus/api/flows/cased/cases')->json('changes'));
    }
}
