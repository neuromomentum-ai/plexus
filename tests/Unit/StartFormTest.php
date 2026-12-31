<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\StartForm;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class StartFormTest extends TestCase
{
    use RefreshDatabase;

    /** What InputFields::taken() answers for a version whose one trigger is the given. */
    private function taken(?string $trigger, array $config = []): array
    {
        $nodes = $trigger === null ? [] : [['id' => 'start', 'type' => $trigger, 'config' => $config]];

        $version = new Version(['number' => 1, 'graph' => ['nodes' => $nodes, 'edges' => []]]);

        return InputFields::taken($version, app(Registry::class));
    }

    /** @return array<string, array{array<string, mixed>, list<array<string, mixed>>}> */
    public static function shared(): array
    {
        $file = dirname(__DIR__, 2).'/resources/dashboard/src/startForms.fixture.json';
        $cases = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['cases'];

        $named = fn (array $case) => [$case['name'], [$case['takes'], $case['rows']]];

        return array_column(array_map($named, $cases), 1, 0);
    }

    // Fails without: the server naming the fields of a start otherwise than the form of Run now draws them.
    #[DataProvider('shared')]
    public function test_the_rows_are_those_the_dashboard_draws(array $takes, array $rows): void
    {
        $this->assertSame($rows, StartForm::rows($takes));
    }

    /** The dashboard draws a text box here and no rows, so the shared cases cannot hold it. */
    // Fails without: a flow that declares no field offered as one that takes nothing, or a chat's text left optional.
    public function test_a_trigger_that_declares_no_field_takes_one_text_a_chat_requires(): void
    {
        $text = [['name' => 'text', 'type' => 'string']];

        foreach (['trigger.manual', 'trigger.schedule', 'trigger.webhook', null] as $trigger) {
            $this->assertSame($text, StartForm::rows($this->taken($trigger)), (string) $trigger);
        }
        $this->assertSame([$text[0] + ['required' => true]], StartForm::rows($this->taken('trigger.chat')));
    }

    /** The dashboard reads the newest kept start here, which what a version takes does not hold. */
    // Fails without: an event nobody names the fields of offered with no place for them.
    public function test_an_event_that_names_no_field_takes_a_group_of_any(): void
    {
        $taken = $this->taken('trigger.event', ['event' => 'unregistered']);

        $this->assertSame([['name' => 'fields', 'type' => 'group']], StartForm::rows($taken));
    }

    // Fails without: a stored trigger whose source is not chosen read with an error.
    public function test_a_trigger_that_names_no_source_still_has_the_rows_of_its_kind(): void
    {
        $names = [
            'trigger.record' => ['event', 'key', 'fields', 'changed'],
            'trigger.event' => ['fields'],
            'trigger.flow' => ['run', 'status', 'failure', 'fields'],
            'trigger.mail' => ['fields'],
        ];

        foreach ($names as $trigger => $expected) {
            $this->assertSame($expected, array_column(StartForm::rows($this->taken($trigger)), 'name'), $trigger);
        }
    }

    // Fails without: rows() reading what InputFields::taken() answers of a flow trigger under keys it no longer has.
    public function test_the_rows_of_a_flow_trigger_are_read_from_what_a_version_takes(): void
    {
        $config = ['flow' => 'orders', 'on' => ['done'], 'fields' => ['order.id', 'summary']];

        $rows = StartForm::rows($this->taken('trigger.flow', $config));

        $this->assertSame(['name' => 'status', 'type' => 'string', 'one_of' => ['done']], $rows[1]);
        $order = ['name' => 'order', 'type' => 'group', 'fields' => [['name' => 'id', 'type' => 'any']]];
        $this->assertSame([$order, ['name' => 'summary', 'type' => 'any']], $rows[3]['fields']);
    }

    // Fails without: an outside agent choosing the record, event, flow or mailbox its call is taken to come from.
    public function test_the_sources_name_is_written_over_the_agents(): void
    {
        $keys = ['record' => 'record', 'event' => 'event', 'flow' => 'flow', 'mail' => 'mailbox'];

        foreach ($keys as $kind => $key) {
            $taken = $this->taken("trigger.{$kind}", [$key => 'own']);

            $input = StartForm::input($taken, ['fields' => [], $key => 'forged']);

            $this->assertSame([$key => 'own', 'fields' => []], $input);
        }
    }

    // Fails without: a record's `event`, which says what happened to it, lost or taken for the source's name.
    public function test_a_records_event_stays_the_agents(): void
    {
        $taken = $this->taken('trigger.record', ['record' => 'orders']);

        $input = StartForm::input($taken, ['event' => 'updated']);

        $this->assertSame(['record' => 'orders', 'event' => 'updated'], $input);
    }

    // Fails without: a name the agent made up let into a run where the version's trigger names no source.
    public function test_a_source_no_trigger_names_is_left_out(): void
    {
        $keys = ['record' => 'record', 'event' => 'event', 'flow' => 'flow', 'mail' => 'mailbox'];

        foreach ($keys as $kind => $key) {
            $input = StartForm::input($this->taken("trigger.{$kind}"), [$key => 'forged', 'fields' => []]);

            $this->assertSame(['fields' => []], $input, $kind);
        }
    }

    // Fails without: the arguments of a flow that listens to nothing changed on their way into its run.
    public function test_the_arguments_of_a_trigger_that_does_not_listen_are_the_input(): void
    {
        $arguments = ['text' => 'hello', 'record' => 'mine', 'flow' => 'mine'];

        $this->assertSame($arguments, StartForm::input($this->taken('trigger.webhook'), $arguments));
    }

    // Fails without: arguments checked at every depth, with a field of any type and an open group let through.
    public function test_arguments_that_do_not_fit_the_rows_are_refused_by_their_paths(): void
    {
        $named = [
            ['name' => 'order.id', 'type' => 'integer', 'list' => false],
            ['name' => 'order.note', 'type' => 'any', 'list' => false],
        ];
        $taken = [
            'version' => 3, 'trigger' => 'trigger.flow', 'source' => 'first', 'on' => ['done'], 'named' => $named,
            'fields' => null,
        ];
        $open = ['named' => []] + $taken;

        StartForm::check($taken, ['run' => 5, 'status' => 'done', 'fields' => ['order' => ['id' => 7, 'note' => [1]]]]);
        StartForm::check($open, ['fields' => ['anything' => 'goes']]);

        try {
            StartForm::check($taken, ['status' => 'failed', 'fields' => ['order' => ['id' => 'x']]]);
            $this->fail('The arguments were let through.');
        } catch (InputDoesNotFit $misfit) {
            $this->assertSame([
                'status' => ['status must be one of done'],
                'fields.order.id' => ['fields.order.id must be a whole number'],
            ], $misfit->problems());
        }
    }

    // Fails without: the look for problems ended at the twentieth, where all of these take over a hundred megabytes.
    public function test_a_check_ends_at_twenty_problems(): void
    {
        $field = fn (int $number) => ['name' => "f{$number}", 'type' => 'string', 'required' => true];
        $items = ['name' => 'items', 'type' => 'group', 'list' => true, 'fields' => array_map($field, range(1, 50))];
        $taken = ['version' => 3, 'trigger' => 'trigger.manual', 'source' => null, 'on' => [], 'named' => []];
        $arguments = ['items' => array_fill(0, 5000, [])];
        memory_reset_peak_usage();
        $before = memory_get_usage();

        try {
            StartForm::check($taken + ['fields' => [$items]], $arguments);
            $this->fail('The arguments were let through.');
        } catch (InputDoesNotFit $misfit) {
            $this->assertCount(20, $misfit->problems());
        }
        $this->assertLessThan(2 ** 21, memory_get_peak_usage() - $before);
    }

    // Fails without: each item of a list held to the names the row allows, the first other one said.
    public function test_the_changed_fields_are_names_the_record_holds(): void
    {
        $field = fn (string $name) => ['name' => $name, 'type' => 'any', 'list' => false];
        $taken = [
            'version' => 3, 'trigger' => 'trigger.record', 'source' => 'orders', 'on' => ['updated'],
            'named' => [$field('id'), $field('total')], 'fields' => null,
        ];

        StartForm::check($taken, ['changed' => ['total', 'id']]);

        $this->expectExceptionMessage('changed.1 must be one of id, total');
        StartForm::check($taken, ['changed' => ['total', 'price', 'note']]);
    }
}
