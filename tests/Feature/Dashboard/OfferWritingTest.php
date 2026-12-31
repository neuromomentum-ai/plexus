<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\OfferWriting;
use NeuroMomentum\Plexus\Dashboard\PageStamp;
use NeuroMomentum\Plexus\Dashboard\Resources\FenceResource;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Dashboard\ScheduleWriting;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class OfferWritingTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = ['name' => 'morning_stories', 'text' => 'Tells the morning news.'];

    private function flow(array $settings = [], string $slug = 'decide'): Flow
    {
        return Flow::create(['slug' => $slug, 'name' => ucfirst($slug), 'settings' => $settings]);
    }

    private function write(Flow $flow, mixed $tool, ?string $by = 'Ona'): array
    {
        return app(OfferWriting::class)->save($flow, $tool, OfferWriting::stamp($flow->fresh()), $by);
    }

    // Fails without: OfferWriting adding `since` and `by` to the name and the text, beside the other settings.
    public function test_the_first_offer_is_stored_with_when_and_who(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        $flow = $this->flow(['time_limit' => 30]);

        [$status, $answer] = $this->write($flow, self::TOOL);

        $this->assertSame([200, ['saved' => true, 'stamp' => OfferWriting::stamp($flow->fresh())]], [$status, $answer]);
        $this->assertSameStored(
            ['time_limit' => 30, 'tool' => self::TOOL + ['since' => '2026-12-30T08:00:00Z', 'by' => 'Ona']],
            $flow->fresh()->settings,
        );
    }

    // Fails without: `since` and `by` taken from the stored offer when one is edited.
    public function test_an_edit_keeps_when_and_who(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        $flow = $this->flow();
        $this->write($flow, self::TOOL);
        $this->travelTo('2026-12-31 09:00:00');

        $this->assertSame(200, $this->write($flow, ['name' => 'news', 'text' => 'Other words.'], 'Jonas')[0]);
        $this->assertSameStored(
            ['name' => 'news', 'text' => 'Other words.', 'since' => '2026-12-30T08:00:00Z', 'by' => 'Ona'],
            $flow->fresh()->settings['tool'],
        );
    }

    // Fails without: a null tool taking the key away and nothing else.
    public function test_null_stops_the_offer(): void
    {
        $flow = $this->flow(['time_limit' => 30]);
        $this->write($flow, self::TOOL);

        $this->assertSame(200, $this->write($flow, null)[0]);
        $this->assertSame(['time_limit' => 30], $flow->fresh()->settings);
    }

    // Fails without: the saves of the fences and of the times keeping the keys that are not theirs.
    public function test_a_save_of_the_fences_and_of_the_times_keeps_the_offer(): void
    {
        $flow = $this->flow();
        $this->write($flow, self::TOOL);
        $tool = $flow->fresh()->settings['tool'];
        $times = [['name' => 'monday', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => [], 'on' => false]];

        $fences = app(FenceWriting::class)->save($flow, ['time_limit' => 30], FenceWriting::stamp($flow->fresh()));
        $this->assertSame(200, $fences[0]);
        $timed = app(ScheduleWriting::class)->save($flow, $times, TriggerResource::stamp($flow->fresh()));
        $this->assertSame(200, $timed[0]);
        $this->assertSameStored($tool, $flow->fresh()->settings['tool']);
    }

    // Fails without: `tool` among the keys FenceResource tells a change of.
    public function test_a_change_of_the_offer_has_its_row(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        $flow = $this->flow();
        $this->write($flow, self::TOOL);

        $change = app(FenceResource::class)->of($flow->fresh())['changes'][0]['changes'];

        $this->assertCount(1, $change);
        $this->assertSame(['tool', null], [$change[0]['key'], $change[0]['was']]);
        $this->assertSameStored(self::TOOL + ['since' => '2026-12-30T08:00:00Z', 'by' => 'Ona'], $change[0]['became']);
    }

    // Fails without: the stamp of the key alone compared under the lock.
    public function test_a_stamp_of_an_older_offer_is_refused_and_the_fences_do_not_move_it(): void
    {
        $flow = $this->flow();
        $stamp = OfferWriting::stamp($flow);
        $flow->update(['settings' => ['time_limit' => 30]]);
        $this->assertSame($stamp, OfferWriting::stamp($flow->fresh()));
        $fences = FenceWriting::stamp($flow);

        $this->assertSame(200, app(OfferWriting::class)->save($flow, self::TOOL, $stamp, null)[0]);
        $this->assertSame($fences, FenceWriting::stamp($flow->fresh()));
        $this->assertSame(
            [409, ['message' => 'The tool of this flow has been changed since the page read it: read it again.']],
            app(OfferWriting::class)->save($flow, self::TOOL, $stamp, null),
        );
    }

    // Fails without: the faults of the name and the text, and of the stamp, answered by field before the row is read.
    public function test_what_is_wrong_is_answered_by_field(): void
    {
        $flow = $this->flow();

        $this->assertSame([422, ['problems' => [
            'name' => ['run_result is the name of a tool Plexus adds itself.'],
            'text' => ['Say what the flow does.'],
        ]]], $this->write($flow, ['name' => 'run_result', 'text' => '  ']));
        $this->assertSame([422, ['problems' => [
            'name' => ["A tool's name must be 1 to 64 small letters, digits or underscores."],
            'text' => ['What it does must be at most 1000 characters.'],
        ]]], $this->write($flow, ['name' => 'No', 'text' => str_repeat('a', 1001)]));
        $this->assertSame(
            [422, ['problems' => ['stamp' => [PageStamp::REFUSED]]]],
            app(OfferWriting::class)->save($flow, self::TOOL, 'old', null),
        );
        $this->assertSame([], $flow->fresh()->settings);
    }

    // Fails without: the guard's refusal of a taken name moved from the settings' problems to the field's.
    public function test_another_flows_name_is_answered_beside_the_name(): void
    {
        $this->write($this->flow(), self::TOOL);
        $other = $this->flow(slug: 'other');

        $this->assertSame(
            [422, ['problems' => ['name' => ['Another flow is offered as morning_stories.']]]],
            $this->write($other, self::TOOL),
        );
        $this->assertSame([], $other->fresh()->settings);
    }

    // Fails without: SettingsRefusals around the save, with the approved sentence of a write that failed.
    public function test_the_applications_own_check_refuses_the_write(): void
    {
        $flow = $this->flow();
        $check = fn (array $settings) => isset($settings['tool']) ? ['No tools here.'] : [];
        $this->app->make(Plexus::class)->settingsCheck($check);

        $this->assertSame(
            [422, ['message' => 'The tool could not be saved.', 'problems' => ['application' => ['No tools here.']]]],
            $this->write($flow, self::TOOL),
        );
    }
}
