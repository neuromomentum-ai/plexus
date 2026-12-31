<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Offers\Offer;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A flow's offer to outside agents as a key of its settings: its shape, one name for one flow, and a flow file. */
class OfferTest extends TestCase
{
    use RefreshDatabase;

    private const SHAPE = "A tool's name must be 1 to 64 small letters, digits or underscores.";

    private function tool(array $over = []): array
    {
        $tool = ['name' => 'morning_stories', 'text' => 'Tells the morning news.'];

        return $over + $tool + ['since' => '2026-12-30T08:00:00Z', 'by' => 'Ona'];
    }

    private function flow(string $slug, array $settings = []): Flow
    {
        return Flow::create(['slug' => $slug, 'name' => ucfirst($slug), 'settings' => $settings]);
    }

    /** The sentences a save is refused with; [] when it is stored. */
    private function refusals(\Closure $save): array
    {
        try {
            $save();
        } catch (InvalidSettings $invalid) {
            return $invalid->problems();
        }

        return [];
    }

    // Fails without: Offer::faults as the check of the settings' key `tool`, with each rule's own sentence.
    public function test_the_settings_name_what_is_wrong_with_a_tool(): void
    {
        $cases = [
            [self::SHAPE, ['name' => 'Morning']],
            [self::SHAPE, ['name' => str_repeat('a', 65)]],
            [self::SHAPE, ['name' => 7]],
            ['run_result is the name of a tool Plexus adds itself.', ['name' => 'run_result']],
            ['Say what the flow does.', ['text' => '']],
            ['Say what the flow does.', ['text' => null]],
            ['What it does must be at most 1000 characters.', ['text' => str_repeat('ą', 1001)]],
            ['settings.tool.since must be an ISO 8601 time', ['since' => 'yesterday']],
            ['settings.tool.by must be a string', ['by' => 7]],
            ['settings.tool.note is not a known key', ['note' => 'x']],
        ];
        foreach ($cases as [$sentence, $over]) {
            $this->assertSame([$sentence], Settings::problems(['tool' => $this->tool($over)]));
        }

        $longest = ['name' => str_repeat('a', 64), 'text' => str_repeat('ą', 1000), 'by' => null];
        $this->assertSame([], Settings::problems(['tool' => $this->tool($longest)]));
    }

    // Fails without: a guard that takes a `tool` of any shape, leaving the sentence to the settings' own check.
    public function test_a_tool_that_is_a_text_is_refused_by_the_shapes_sentence(): void
    {
        $text = $this->refusals(fn () => $this->flow('decide', ['tool' => 'news']));
        $this->assertSame(['settings.tool must be an object'], $text);
        $listed = $this->refusals(fn () => $this->flow('other', ['tool' => ['name' => ['x']]]));
        $this->assertContains(self::SHAPE, $listed);
    }

    // Fails without: Offer::guard registered at the flow's save, for a flow being made and one that exists.
    public function test_another_flows_name_is_refused_however_the_settings_are_written(): void
    {
        $this->flow('decide', ['tool' => $this->tool()]);
        $other = $this->flow('other');
        $taken = ['Another flow is offered as morning_stories.'];

        $this->assertSame($taken, $this->refusals(fn () => $other->update(['settings' => ['tool' => $this->tool()]])));
        $this->assertSame($taken, $this->refusals(fn () => $this->flow('third', ['tool' => $this->tool()])));
        $this->assertNull(Offer::of($other->fresh()));
    }

    // Fails without: the guard leaving out the flow being saved and a name it did not change.
    public function test_a_flow_keeps_its_own_name_through_an_edit(): void
    {
        $flow = $this->flow('decide', ['tool' => $this->tool()]);

        $edited = ['tool' => $this->tool(['text' => 'Other words.'])];
        $this->assertSame([], $this->refusals(fn () => $flow->update(['settings' => $edited])));
        $this->assertSame('Other words.', Offer::of($flow->fresh())->text);
    }

    // Fails without: the guard behind plexus:settings, which saves through the model.
    public function test_the_command_refuses_a_file_that_holds_another_flows_name(): void
    {
        $this->flow('decide', ['tool' => $this->tool()]);
        $other = $this->flow('other');
        $file = tempnam(sys_get_temp_dir(), 'offer');
        file_put_contents($file, json_encode(['tool' => $this->tool()]));

        $code = Artisan::call('plexus:settings', ['flow' => 'other', 'file' => $file]);
        unlink($file);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Another flow is offered as morning_stories.', Artisan::output());
        $this->assertSame([], $other->fresh()->settings);
    }

    // Fails without: Offer::of, flows and shown reading the key and the active version.
    public function test_the_offered_flows_are_those_whose_settings_hold_an_offer(): void
    {
        $offered = $this->flow('decide', ['tool' => $this->tool()]);
        $this->flow('other', ['time_limit' => 30]);
        $offer = Offer::of($offered);

        $this->assertSame(
            ['morning_stories', 'Tells the morning news.', '2026-12-30T08:00:00Z', 'Ona'],
            [$offer->name, $offer->text, $offer->since, $offer->by],
        );
        $this->assertSame(['decide'], Offer::flows()->pluck('slug')->all());
        $this->assertArrayNotHasKey('cases', Offer::flows()->first()->getAttributes());
        $this->assertFalse(Offer::shown($offered));
        $offered->active_version_id = 1;
        $this->assertTrue(Offer::shown($offered));
    }

    private function imported(): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow']['settings'] = ['time_limit' => 20, 'tool' => $this->tool()];

        return $this->app->make(Plexus::class)->import($file);
    }

    // Fails without: Offer::without on the settings an import reads.
    public function test_an_import_offers_nothing(): void
    {
        $this->assertSame(['time_limit' => 20], $this->imported()->flow->settings);
    }

    // Fails without: Offer::without on the settings an export writes and on those an import compares them with.
    public function test_an_offered_flows_file_holds_no_tool_and_says_nothing_of_it_when_read_back(): void
    {
        $version = $this->imported();
        $version->flow->update(['settings' => ['time_limit' => 20, 'tool' => $this->tool()]]);
        $plexus = $this->app->make(Plexus::class);
        $file = json_decode(json_encode($plexus->export($version->fresh())), true);

        $this->assertSame(['time_limit' => 20], $file['flow']['settings']);
        $this->assertSame([], $plexus->importReport($file)[2]);
        $this->assertSame('morning_stories', Offer::of($version->flow->fresh())->name);
    }
}
