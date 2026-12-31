<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Dashboard\OfferWriting;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Offers\Calls;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutAgentTokensMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A flow as a tool for outside agents, as its page reads it and saves its offer. */
class OfferEndpointTest extends TestCase
{
    use HookedFlow;
    use RefreshDatabase;
    use WithoutAgentTokensMigration;

    private const TOOL = ['name' => 'morning_stories', 'text' => 'Tells the morning news.'];

    private const STORED = self::TOOL + ['since' => '2026-12-30T09:00:00Z', 'by' => 'Ona'];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        Queue::fake();
    }

    private function read(string $slug = 'decide'): array
    {
        return $this->getJson("/plexus/api/flows/{$slug}")->assertOk()->json('tool');
    }

    private function offer(mixed $tool, ?string $stamp = null, string $slug = 'decide'): TestResponse
    {
        $stamp ??= OfferWriting::stamp(Flow::bySlug($slug));

        return $this->putJson("/plexus/api/flows/{$slug}/tool", ['tool' => $tool, 'stamp' => $stamp]);
    }

    // Fails without: `tool` in the flow's answer, with the offer, its stamp, the day's calls and what the flow takes.
    public function test_a_flows_page_says_the_flow_as_a_tool(): void
    {
        $this->hooked(['tool' => self::STORED], 'trigger.manual');
        config(['plexus.mcp.wait' => 20]);
        $agent = $this->app->make(Tokens::class)->make('desk', null)[0];
        foreach (range(1, 2) as $call) {
            $this->app->make(Calls::class)->record($agent, $this->queued());
        }

        $tool = $this->read();

        $keys = ['offer', 'stamp', 'calls', 'shown', 'off', 'wait', 'takes'];
        $this->assertSame($keys, array_keys($tool));
        $this->assertSame(self::STORED, $tool['offer']);
        $this->assertSame(
            [OfferWriting::stamp($this->flow->fresh()), 2, true, 20],
            [$tool['stamp'], $tool['calls'], $tool['shown'], $tool['wait']],
        );
        $this->assertSame([1, 'trigger.manual', null], [
            $tool['takes']['version'], $tool['takes']['trigger'], $tool['takes']['fields'],
        ]);
    }

    // Fails without: what the newest version takes where none is active, and null for a flow with no version.
    public function test_a_flow_with_no_active_version_is_not_shown_and_takes_what_its_newest_takes(): void
    {
        $this->hooked([], 'trigger.manual')->update(['active_version_id' => null]);
        Flow::create(['slug' => 'empty', 'name' => 'Empty']);

        $tool = $this->read();
        $empty = $this->read('empty');

        $this->assertSame([null, false, 1], [$tool['offer'], $tool['shown'], $tool['takes']['version']]);
        $this->assertSame([null, false, 0, null], [$empty['offer'], $empty['shown'], $empty['calls'], $empty['takes']]);
    }

    // Fails without: the sentence of why no address answers, by its three reasons, and null where one does.
    public function test_the_tool_says_why_no_address_answers(): void
    {
        $this->hooked();
        $start = 'No address answers on this host: ';

        $this->assertSame($start.'its configuration names no path for outside agents.', $this->read()['off']);

        config(['plexus.mcp.path' => 7]);
        $this->assertSame($start.'plexus.mcp.path must be a string.', $this->read()['off']);

        config(['plexus.mcp.path' => 'agents']);
        $this->assertSame($start.'its cached routes hold none; cache them again.', $this->read()['off']);

        Route::post('agents', fn () => '')->name('plexus-mcp');
        Route::getRoutes()->refreshNameLookups();
        $this->assertNull($this->read()['off']);
    }

    // Fails without: the read given to one the triggerPlexus gate does not allow.
    public function test_one_who_may_not_offer_still_reads_the_tool(): void
    {
        $this->hooked(['tool' => self::STORED]);
        $this->app->make(Tokens::class)->make('desk', null);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => false);

        $this->assertSame(self::STORED, $this->read()['offer']);
        $this->assertSame('desk', $this->getJson('/plexus/api/triggers')->assertOk()->json('agents.tokens.0.name'));
    }

    // Fails without: the tables asked for before the calls of a flow are counted, and null for a count there is none of.
    public function test_without_the_agents_tables_the_flows_page_still_answers(): void
    {
        $this->withoutAgentTokensMigration(function () {
            $this->hooked(['tool' => self::STORED]);

            $tool = $this->read();

            $this->assertSame([self::STORED, null, true], [$tool['offer'], $tool['calls'], $tool['shown']]);
        });
    }

    // Fails without: PUT api/flows/{slug}/tool offering, rewording and ending an offer, credited to the reader.
    public function test_the_page_offers_a_flow_and_ends_the_offer(): void
    {
        $this->travelTo('2026-12-30 09:00:00');
        $this->hooked(['time_limit' => 30]);

        $saved = $this->offer(self::TOOL)->assertOk();

        $this->assertSame(['saved' => true, 'stamp' => OfferWriting::stamp($this->flow->fresh())], $saved->json());
        $this->assertSameStored(
            self::TOOL + ['since' => '2026-12-30T09:00:00Z', 'by' => 'ada@example.com'],
            $this->flow->fresh()->settings['tool'],
        );

        $this->offer(null)->assertOk();
        $this->assertSame(['time_limit' => 30], $this->flow->fresh()->settings);
    }

    // Fails without: a fault of the name or the text, a taken name too, answered under its own field.
    public function test_a_fault_is_answered_beside_its_field_and_a_stale_stamp_is_refused(): void
    {
        $this->hooked(['tool' => self::STORED]);
        $this->hooked([], 'trigger.manual', 'other');

        $faults = $this->offer(['name' => 'No Name', 'text' => ' '], slug: 'other')->assertStatus(422);
        $this->assertSame([
            'name' => ["A tool's name must be 1 to 64 small letters, digits or underscores."],
            'text' => ['Say what the flow does.'],
        ], $faults->json('problems'));

        $taken = $this->offer(self::TOOL, slug: 'other')->assertStatus(422);
        $this->assertSame(['name' => ['Another flow is offered as morning_stories.']], $taken->json('problems'));

        $this->offer(self::TOOL, str_repeat('0', 64))->assertStatus(409)
            ->assertExactJson(['message' => OfferWriting::STALE]);

        $unstamped = $this->offer(['name' => 'news', 'text' => ''], 'x')->assertStatus(422);
        $this->assertSame(['text', 'stamp'], array_keys($unstamped->json('problems')));
        $this->assertSameStored(self::STORED, Flow::bySlug('decide')->settings['tool']);
    }

    // Fails without: a body with no `tool` key told apart from `tool: null`, which ends the offer.
    public function test_a_body_that_names_no_tool_ends_no_offer(): void
    {
        $this->hooked(['tool' => self::STORED]);

        $answer = $this->putJson('/plexus/api/flows/decide/tool', ['stamp' => OfferWriting::stamp($this->flow)]);

        $this->assertSame(['name', 'text'], array_keys($answer->assertStatus(422)->json('problems')));
        $this->assertSameStored(self::STORED, Flow::bySlug('decide')->settings['tool']);
    }

    // Fails without: the flow looked for by its slug.
    public function test_an_offer_of_no_flow_is_not_found(): void
    {
        $this->putJson('/plexus/api/flows/nothing/tool', ['tool' => self::TOOL, 'stamp' => str_repeat('0', 64)])
            ->assertNotFound();
    }
}
