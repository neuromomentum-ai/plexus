<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The list of what waits: the open waits of every flow, soonest first, with what a person is asked. */
class WaitsEndpointTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    private function waiting(string $slug): Run
    {
        $run = $this->app->make(Plexus::class)->run($slug, ['text' => 'Hi']);
        $this->assertSame('waiting', $run->status);

        return $run;
    }

    // Fails without: the header's count, read as the total of kind=person.
    public function test_the_list_holds_what_waits_soonest_first_with_its_question_and_round(): void
    {
        $this->freezeSecond();
        $this->fake($this->drafted('Draft one.'), $this->drafted('Draft one.'));
        $this->later(['for' => '1 day']);
        $later = $this->waiting('later');
        $this->news(['limit' => '5 hours']);
        $soon = $this->waiting('news');
        $this->news();
        $last = $this->waiting('news');

        $response = $this->getJson('/plexus/api/waits')->assertOk();

        $waits = $response->json('waits');
        $this->assertSame([$soon->getKey(), $later->getKey(), $last->getKey()], array_column($waits, 'run_id'));
        $this->assertSame([1, 1, 3], [$response->json('page'), $response->json('pages'), $response->json('total')]);
        $news = $waits[0];
        $this->assertSame(
            ['Publish this?', 3, 1, 'person', 'Draft one.', ['slug' => 'news', 'name' => 'News'], now()->addHours(5)->utc()->toIso8601String()],
            [$news['question'], $news['rounds'], $news['round'], $news['kind'], $news['shown'], $news['flow'], $news['due_at']],
        );
        $this->assertSame([null, null, null, 'time'], [$waits[1]['question'], $waits[1]['rounds'], $waits[1]['shown'], $waits[1]['kind']]);
        foreach ($waits as $wait) {
            $this->assertArrayNotHasKey('context', $wait);
        }
        $this->assertSame('Publish this?', $this->waitOf($soon)->question());
        $this->assertNull($this->waitOf($later)->question());
        // The newest open wait, though it sorts last by its limit.
        $this->assertSame($waits[2], $response->json('newest'));

        $person = $this->getJson('/plexus/api/waits?kind=person')->assertOk();
        $this->assertSame([$soon->getKey(), $last->getKey()], array_column($person->json('waits'), 'run_id'));
        $this->assertSame(2, $person->json('total'));
        $this->assertSame($last->getKey(), $person->json('newest.run_id'));
        $time = $this->getJson('/plexus/api/waits?flow=later')->assertOk();
        $this->assertSame([$later->getKey()], array_column($time->json('waits'), 'run_id'));
        $this->assertSame($later->getKey(), $time->json('newest.run_id'));
        $none = $this->getJson('/plexus/api/waits?flow=nope')->assertOk();
        $this->assertSame([[], 0, null], [$none->json('waits'), $none->json('total'), $none->json('newest')]);
        $this->getJson('/plexus/api/waits?kind=other')->assertStatus(422)->assertExactJson(['message' => 'kind must be person, time or run.']);

        $this->answeredByHand($this->waitOf($soon));
        $this->assertSame([$later->getKey(), $last->getKey()], array_column($this->getJson('/plexus/api/waits')->assertOk()->json('waits'), 'run_id'));
    }

    // Fails without: the waits list refusing a flow or a page that is none with its sentence, and taking the page asked for.
    public function test_the_list_refuses_a_flow_or_a_page_that_is_none(): void
    {
        $this->getJson('/plexus/api/waits?flow[]=news')->assertStatus(422)->assertExactJson(['message' => 'flow must be a slug.']);
        $this->getJson('/plexus/api/waits?page=0')->assertStatus(422)->assertExactJson(['message' => 'page must be a whole number of 1 or more.']);
        $this->getJson('/plexus/api/waits?flow=&page=2')->assertOk()->assertJsonPath('page', 2);
    }

    // Fails without: `run` among the kinds the list is narrowed to.
    public function test_the_waits_list_takes_the_kind_run(): void
    {
        $this->waits();
        $this->waiting('waits');
        $run = $this->waiting('waits');
        $this->waitOf($run)->update(['kind' => 'run']);

        $response = $this->getJson('/plexus/api/waits?kind=run')->assertOk();

        $this->assertSame([[$run->getKey(), 'run']], array_map(fn (array $wait) => [$wait['run_id'], $wait['kind']], $response->json('waits')));
    }

    // Fails without: the row's question read by the rule of Wait::question(), whatever the node's type.
    public function test_a_hosts_own_wait_for_a_person_shows_its_question_and_no_rounds(): void
    {
        $this->waits([], ['question' => 'Shall it go out?', 'rounds' => 2]);
        $run = $this->waiting('waits');

        $row = $this->getJson('/plexus/api/waits')->assertOk()->json('waits.0');

        $this->assertSame(['Shall it go out?', null], [$row['question'], $row['rounds']]);
        $this->assertSame($row['question'], $this->waitOf($run)->question());
    }

    // Fails without: Abilities::allows() asked for approvePlexus, by the one rule of the dashboard's abilities.
    public function test_can_approve_is_the_gates_answer(): void
    {
        $this->app['env'] = 'local';
        $this->assertTrue($this->getJson('/plexus/api/waits')->assertOk()->json('can.approve'));

        $this->app['env'] = 'production';
        $this->assertFalse($this->getJson('/plexus/api/waits')->assertOk()->json('can.approve'));

        $this->app['env'] = 'local';
        Gate::define('approvePlexus', fn (?Authenticatable $user) => false);
        $this->assertFalse($this->getJson('/plexus/api/waits')->assertOk()->json('can.approve'));
    }
}
