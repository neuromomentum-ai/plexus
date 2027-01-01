<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\EventTrigger;
use NeuroMomentum\Plexus\Nodes\OutputNode;
use NeuroMomentum\Plexus\Nodes\RecordTrigger;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The two trigger nodes that start a flow at a record's event or at a Laravel event. */
class TriggerNodesTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function registered(): void
    {
        $this->registry()->record('orders', 'App\\Order', ['id', 'total']);
        $this->registry()->event('order-paid', 'App\\OrderPaid', fn () => []);
    }

    /** @return array<string, mixed> */
    private function graphOf(array $trigger, array $middle = []): array
    {
        return [
            'schema' => 1,
            'nodes' => [
                ['id' => 'start'] + $trigger,
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'Total {{ input.fields.total }}']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ] + $middle;
    }

    private function recordTrigger(array $config = []): array
    {
        return ['type' => 'trigger.record', 'config' => $config + ['record' => 'orders', 'on' => ['created', 'updated']]];
    }

    private function eventTrigger(array $config = []): array
    {
        return ['type' => 'trigger.event', 'config' => $config + ['event' => 'order-paid']];
    }

    /** @return list<string> */
    private function problemsOf(array $graph, ?Registry $registry = null): array
    {
        try {
            Graph::fromArray($graph, $registry ?? $this->registry());
        } catch (InvalidGraph $error) {
            return $error->problems();
        }
        $this->fail('The graph should have been refused.');
    }

    private function flow(): Flow
    {
        return Flow::create(['slug' => 'orders-flow', 'name' => 'Orders']);
    }

    // Fails without: the type trigger.record being registered, and it being a trigger.
    public function test_a_graph_that_starts_at_a_registered_record_is_sound(): void
    {
        $this->registered();

        $graph = Graph::fromArray($this->graphOf($this->recordTrigger()), $this->registry());

        $this->assertSame('trigger.record', $graph->trigger()['type']);
        $this->assertContains('record:orders', $graph->uses());
        $this->assertFalse($graph->callsModel());
    }

    // Fails without: the type trigger.event being registered, and it being a trigger.
    public function test_a_graph_that_starts_at_a_registered_event_is_sound(): void
    {
        $this->registered();

        $graph = Graph::fromArray($this->graphOf($this->eventTrigger()), $this->registry());

        $this->assertSame('trigger.event', $graph->trigger()['type']);
        $this->assertContains('event:order-paid', $graph->uses());
    }

    // Fails without: RecordTrigger::problems() asking the registry for the record.
    public function test_a_record_that_is_not_registered_is_the_nodes_problem(): void
    {
        $graph = $this->graphOf($this->recordTrigger());

        $this->assertSame(['start: no record is registered as "orders"'], $this->problemsOf($graph));
        $this->assertSame(['start: no record is registered as ""'], $this->problemsOf($this->graphOf($this->recordTrigger(['record' => 5]))));
    }

    // Fails without: EventTrigger::problems() asking the registry for the event.
    public function test_an_event_that_is_not_registered_is_the_nodes_problem(): void
    {
        $this->assertSame(['start: no event is registered as "order-paid"'], $this->problemsOf($this->graphOf($this->eventTrigger())));
        $this->assertSame(['start: no event is registered as ""'], $this->problemsOf($this->graphOf($this->eventTrigger(['event' => ['x']]))));
    }

    // Fails without: the problem reaching a draft, which names the node's id.
    public function test_a_draft_with_an_unregistered_record_is_refused(): void
    {
        try {
            Version::draft($this->flow(), Graph::fromArray($this->graphOf($this->recordTrigger(['record' => 'orders'])), $this->registry()));
            $this->fail('The draft should have been refused.');
        } catch (InvalidGraph $error) {
            $this->assertSame(['start: no record is registered as "orders"'], $error->problems());
        }
    }

    // Fails without: the problem reaching an import of a file.
    public function test_an_import_of_a_file_with_an_unregistered_source_is_refused(): void
    {
        $file = [
            'plexus' => 1,
            'flow' => ['slug' => 'orders-flow', 'name' => 'Orders'],
            'version' => ['graph' => $this->graphOf($this->recordTrigger()), 'knowledge' => []],
        ];

        try {
            $this->app->make(Portable::class)->import($file);
            $this->fail('The import should have been refused.');
        } catch (InvalidGraph $error) {
            $this->assertSame(['start: no record is registered as "orders"'], $error->problems());
        }

        $this->assertSame(0, Version::count());
    }

    /** @return array<string, array{0: bool, 1: mixed}> */
    public static function badOn(): array
    {
        return [
            'absent' => [false, null],
            'empty' => [true, []],
            'an unknown event' => [true, ['saved']],
            'one twice' => [true, ['created', 'created']],
            'a string' => [true, 'created'],
            'an object' => [true, ['created' => true]],
            'an object of events' => [true, ['first' => 'created']],
            'a non-string in the list' => [true, ['created', 3]],
            'four entries' => [true, ['created', 'updated', 'deleted', 'created']],
        ];
    }

    // Fails without: the check that on lists one to three of the three events, each once, and not failing on a bad shape.
    #[DataProvider('badOn')]
    public function test_on_must_list_one_to_three_of_the_three_events(bool $present, mixed $on): void
    {
        $this->registered();
        $trigger = $this->recordTrigger();
        if ($present) {
            $trigger['config']['on'] = $on;
        } else {
            unset($trigger['config']['on']);
        }

        $this->assertSame(
            ['start: on must list one to three of created, updated and deleted, each once'],
            $this->problemsOf($this->graphOf($trigger)),
        );
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function goodOn(): array
    {
        return [
            'one' => [['deleted']],
            'two' => [['updated', 'created']],
            'three' => [['created', 'updated', 'deleted']],
        ];
    }

    // Fails without: on accepting a list of one to three of the events in any order.
    #[DataProvider('goodOn')]
    public function test_on_takes_one_to_three_events_in_any_order(array $on): void
    {
        $this->registered();

        $graph = Graph::fromArray($this->graphOf($this->recordTrigger(['on' => $on])), $this->registry());

        $this->assertSame($on, $graph->trigger()['config']['on']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badSourceNames(): array
    {
        return ['absent' => [null], 'an array' => [['orders']], 'a number' => [7]];
    }

    // Fails without: problems() and uses() reading a source that is no string without a PHP error.
    #[DataProvider('badSourceNames')]
    public function test_a_source_that_is_no_string_is_a_problem_and_never_an_error(mixed $name): void
    {
        $this->registered();
        $record = $this->recordTrigger();
        $event = $this->eventTrigger();
        $record['config']['record'] = $name;
        $event['config']['event'] = $name;

        $this->assertSame(['start: no record is registered as ""'], $this->problemsOf($this->graphOf($record)));
        $this->assertSame(['start: no event is registered as ""'], $this->problemsOf($this->graphOf($event)));
        $this->assertSame([], (new RecordTrigger($this->registry()))->uses($record['config']));
        $this->assertSame([], (new EventTrigger($this->registry()))->uses($event['config']));
    }

    // Fails without: RecordTrigger::problems() giving the conditions the record's registered fields and the node's events.
    public function test_a_record_trigger_with_conditions_and_a_window_is_sound(): void
    {
        $this->registered();
        $more = ['when' => [['field' => 'total', 'changed' => true], ['field' => 'total', 'not_equals' => null]], 'coalesce_seconds' => 3600];

        $version = Version::draft($this->flow(), Graph::fromArray($this->graphOf($this->recordTrigger($more)), $this->registry()))->fresh();

        $this->assertEquals(
            $more + ['record' => 'orders', 'on' => ['created', 'updated']],
            collect($version->graph['nodes'])->firstWhere('id', 'start')['config'],
        );
    }

    // Fails without: EventTrigger::problems() judging the conditions without a list of fields, which are the closure's.
    public function test_an_event_trigger_with_conditions_and_a_window_is_sound(): void
    {
        $this->registered();
        $more = ['when' => [['field' => 'anything', 'in' => [100, '100']]], 'coalesce_seconds' => 1];

        $version = Version::draft($this->flow(), Graph::fromArray($this->graphOf($this->eventTrigger($more)), $this->registry()))->fresh();

        $this->assertEquals($more + ['event' => 'order-paid'], collect($version->graph['nodes'])->firstWhere('id', 'start')['config']);
    }

    // Fails without: RecordTrigger::problems() giving the conditions the record's registered fields.
    public function test_a_condition_on_a_field_the_record_does_not_register_is_the_nodes_problem(): void
    {
        $this->registered();
        $trigger = $this->recordTrigger(['when' => [['field' => 'total', 'equals' => 1], ['field' => 'status', 'equals' => 'paid']]]);

        $this->assertSame(
            ['start: condition 2: "status" is not among the record\'s registered fields'],
            $this->problemsOf($this->graphOf($trigger)),
        );
    }

    // Fails without: a record that is not registered being asked for no field, and its conditions still for their shape.
    public function test_the_conditions_of_a_record_that_is_not_registered_are_judged_for_their_shape(): void
    {
        $trigger = $this->recordTrigger(['when' => [['field' => 'status', 'equals' => 'paid'], ['field' => 'status']]]);

        $this->assertSame([
            'start: no record is registered as "orders"',
            'start: condition 2 needs exactly one of changed, equals, not_equals, in, contains and not_contains',
        ], $this->problemsOf($this->graphOf($trigger)));
    }

    // Fails without: the record's node giving the conditions its events, and the event's node giving none.
    public function test_changed_is_a_problem_for_an_event_and_for_a_record_that_does_not_list_updated(): void
    {
        $this->registered();
        $when = ['when' => [['field' => 'total', 'changed' => true]]];
        $problem = 'start: condition 1: changed needs a record whose events list updated';

        $this->assertSame([$problem], $this->problemsOf($this->graphOf($this->eventTrigger($when))));
        $this->assertSame([$problem], $this->problemsOf($this->graphOf($this->recordTrigger($when + ['on' => ['created', 'deleted']]))));
    }

    // Fails without: RecordTrigger::problems() giving the conditions no events where `on` is no array.
    public function test_an_on_that_is_a_string_beside_conditions_is_a_problem_and_never_an_error(): void
    {
        $this->registered();
        $trigger = $this->recordTrigger(['on' => 'updated', 'when' => [['field' => 'total', 'equals' => 1]]]);

        $this->assertSame(
            ['start: on must list one to three of created, updated and deleted, each once'],
            $this->problemsOf($this->graphOf($trigger)),
        );
    }

    /** @return array<string, array{mixed}> */
    public static function badWindows(): array
    {
        return ['nothing' => [0], 'too many' => [3601], 'a fraction' => [1.5], 'a string' => ['30'], 'null' => [null], 'true' => [true]];
    }

    // Fails without: both nodes judging `coalesce_seconds` wherever the config holds the key, a null too.
    #[DataProvider('badWindows')]
    public function test_a_window_must_be_a_whole_number_from_1_to_3600(mixed $seconds): void
    {
        $this->registered();

        foreach ([$this->recordTrigger(['coalesce_seconds' => $seconds]), $this->eventTrigger(['coalesce_seconds' => $seconds])] as $trigger) {
            $this->assertSame(
                ['start: coalesce_seconds must be a whole number from 1 to 3600, or be left out'],
                $this->problemsOf($this->graphOf($trigger)),
            );
        }
    }

    /** @return array<string, array{mixed}> */
    public static function noConditions(): array
    {
        return ['an empty list' => [[]], 'null' => [null], 'a string' => ['status'], 'an object' => [['field' => 'total', 'equals' => 1]]];
    }

    // Fails without: both nodes judging `when` wherever the config holds the key, an empty list and a null too.
    #[DataProvider('noConditions')]
    public function test_an_empty_list_of_conditions_is_refused(mixed $when): void
    {
        $this->registered();

        foreach ([$this->recordTrigger(['when' => $when]), $this->eventTrigger(['when' => $when])] as $trigger) {
            $this->assertSame(['start: when must list one to ten conditions, or be left out'], $this->problemsOf($this->graphOf($trigger)));
        }
    }

    // Fails without: graph() judging the stored conditions against the fields the record is registered with then.
    public function test_a_stored_version_whose_record_lost_a_conditions_field_does_not_validate(): void
    {
        $this->registered();
        $trigger = $this->recordTrigger(['when' => [['field' => 'total', 'equals' => 100]]]);
        $version = Version::draft($this->flow(), Graph::fromArray($this->graphOf($trigger), $this->registry()))->fresh();
        $version->graph($this->registry());

        $this->registry()->record('orders', 'App\\Order', ['id']);

        try {
            $version->graph($this->registry());
            $this->fail('The stored graph should have been refused.');
        } catch (InvalidGraph $error) {
            $this->assertSame(['start: condition 1: "total" is not among the record\'s registered fields'], $error->problems());
        }
    }

    // Fails without: graph() building the stored graph again against the registry that is there.
    public function test_a_stored_version_whose_source_is_gone_does_not_validate(): void
    {
        $this->registered();
        $version = Version::draft($this->flow(), Graph::fromArray($this->graphOf($this->recordTrigger()), $this->registry()));

        $fresh = new Registry;
        $fresh->node(new RecordTrigger($fresh));
        $fresh->node(new OutputNode);

        $this->expectException(InvalidGraph::class);
        $version->graph($fresh);
    }

    // Fails without: Registry::versionsFor() being asked for the uses of the trigger.
    public function test_the_sources_version_is_among_the_versions_components(): void
    {
        $this->registry()->record('orders', 'App\\Order', ['id', 'total']);

        $version = Version::draft($this->flow(), Graph::fromArray($this->graphOf($this->recordTrigger()), $this->registry()));

        $this->assertSame('App\\Order|id,total', $version->host['record:orders']);
    }

    // Fails without: the uses of the trigger reaching the hash through the source's version.
    public function test_other_registered_fields_change_the_versions_components(): void
    {
        $this->registry()->record('orders', 'App\\Order', ['id', 'total']);
        $version = Version::draft($this->flow(), Graph::fromArray($this->graphOf($this->recordTrigger()), $this->registry()));
        $this->assertFalse($version->fresh()->componentsChanged());

        $this->registry()->record('orders', 'App\\Order', ['id', 'total', 'status']);

        $this->assertTrue($version->fresh()->componentsChanged());
        $this->assertSame(ComponentsChanged::SENTENCE, $version->fresh()->whyNotActivatable());
    }

    // Fails without: Registry::versionsFor() leaving out a source that no node of the graph uses.
    public function test_a_version_of_a_manual_trigger_does_not_take_the_sources_into_its_components(): void
    {
        $graph = ['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'Hi']]], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]];
        $before = Version::draft($this->flow(), Graph::fromArray($graph, $this->registry()));

        $this->registered();

        $this->assertFalse($before->fresh()->componentsChanged());
        $this->assertArrayNotHasKey('record:orders', $before->host);
    }

    // Fails without: callsModel() answering no for the two nodes: a version that calls a model is evaluated first.
    public function test_a_flow_of_such_a_trigger_and_a_tool_needs_no_evaluation(): void
    {
        $this->registered();
        $this->registry()->tool('notify', fn () => null);
        foreach ([$this->recordTrigger(), $this->eventTrigger()] as $number => $trigger) {
            $graph = [
                'schema' => 1,
                'nodes' => [['id' => 'start'] + $trigger, ['id' => 'act', 'type' => 'tool', 'config' => ['tool' => 'notify']]],
                'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'act']],
            ];
            $version = Version::draft(Flow::create(['slug' => "flow-{$number}", 'name' => 'Flow']), Graph::fromArray($graph, $this->registry()));

            $this->assertNull($version->whyNotActivatable());
            $version->activate();
            $this->assertNotNull($version->flow->fresh()->active_version_id);
        }
    }

    // Fails without: run() putting out the run's input.
    public function test_the_trigger_puts_out_the_runs_input(): void
    {
        $this->registered();
        $input = ['record' => 'orders', 'event' => 'updated', 'key' => '4711', 'fields' => ['id' => 4711, 'total' => 129.5], 'changed' => ['total']];

        $record = Version::draft($this->flow(), Graph::fromArray($this->graphOf($this->recordTrigger()), $this->registry()));
        $event = Version::draft(Flow::create(['slug' => 'paid', 'name' => 'Paid']), Graph::fromArray($this->graphOf($this->eventTrigger()), $this->registry()));

        $this->assertSame('Total 129.5', $this->app->make(Interpreter::class)->run($record, $input)->output['text']);
        $this->assertSame('Total 129.5', $this->app->make(Interpreter::class)->run($event, ['event' => 'order-paid', 'fields' => ['total' => 129.5]])->output['text']);
    }

    // Fails without: trigger() being true for the new types, so a second trigger is counted.
    public function test_a_graph_still_takes_one_trigger(): void
    {
        $this->registered();
        $graph = $this->graphOf($this->recordTrigger());
        $graph['nodes'][] = ['id' => 'other', 'type' => 'trigger.manual'];
        $graph['edges'][] = ['from' => 'other', 'port' => 'out', 'to' => 'end'];

        $this->assertContains('a graph needs exactly one trigger, found 2', $this->problemsOf($graph));
    }

    // Fails without: the two types being listed by the registry endpoint with their forms.
    public function test_the_registry_endpoint_lists_both_types_with_their_forms(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        $nodes = collect($this->getJson('/plexus/api/registry')->assertOk()->json('nodes'))->keyBy('type');

        $this->assertSame([true, false], [$nodes['trigger.record']['trigger'], $nodes['trigger.record']['calls_model']]);
        $this->assertSame([true, false], [$nodes['trigger.event']['trigger'], $nodes['trigger.event']['calls_model']]);
        $this->assertSame(
            [
                ['key' => 'record', 'label' => 'Record', 'kind' => 'choice', 'help' => 'The record whose changes start the flow. The list holds the records your application registered in its code. Required.', 'options' => 'records'],
                ['key' => 'on', 'label' => 'Events', 'kind' => 'names', 'help' => 'At least one.', 'options' => ['created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted']],
                ['key' => 'when', 'label' => 'Conditions', 'kind' => 'conditions', 'help' => 'At most ten, all of which must hold. With none, every event counts.'],
                ['key' => 'coalesce_seconds', 'label' => 'One run for the events of', 'kind' => 'number', 'help' => 'How many seconds events are gathered for, from 1 to 3600: events of one subject within that time make one run, with the fields of the latest. Left empty, each event makes a run.'],
            ],
            $nodes['trigger.record']['form'],
        );
        $this->assertSame(
            [
                ['key' => 'event', 'label' => 'Event', 'kind' => 'choice', 'help' => 'The event that starts the flow. The list holds the events your application registered in its code. Required.', 'options' => 'events'],
                ['key' => 'when', 'label' => 'Conditions', 'kind' => 'conditions', 'help' => 'At most ten, all of which must hold. With none, every event counts.'],
                ['key' => 'coalesce_seconds', 'label' => 'One run for the events of', 'kind' => 'number', 'help' => 'How many seconds events are gathered for, from 1 to 3600: events of one subject within that time make one run, with the fields of the latest. It gathers only when your application\'s code gives the event a subject. Left empty, each event makes a run.'],
            ],
            $nodes['trigger.event']['form'],
        );
    }

    private function mailProblems(array $config): array
    {
        $this->registry()->mailbox('support');

        return $this->problemsOf($this->mailGraph($config));
    }

    private function mailGraph(array $config): array
    {
        return [
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.mail', 'config' => $config],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'About {{ input.fields.subject }}']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ];
    }

    // Fails without: MailTrigger::uses() giving mailbox:<name>, and problems() letting a registered mailbox through.
    public function test_a_mail_trigger_names_a_registered_mailbox(): void
    {
        $this->registry()->mailbox('support');

        $graph = Graph::fromArray($this->mailGraph(['mailbox' => 'support']), $this->registry());

        $this->assertContains('mailbox:support', $graph->uses());
    }

    // Fails without: a mail trigger with no mailbox chosen being a problem.
    public function test_a_mail_trigger_with_no_mailbox_says_so(): void
    {
        $this->assertSame(['start: no mailbox is registered as ""'], $this->mailProblems([]));
    }

    // Fails without: the mailbox being the first of the node's problems.
    public function test_a_mail_trigger_of_an_unregistered_mailbox_says_so(): void
    {
        $problems = $this->mailProblems(['mailbox' => 'sales', 'when' => []]);

        $this->assertSame('start: no mailbox is registered as "sales"', $problems[0]);
    }

    // Fails without: the conditions checked against MailTrigger::FIELDS, with no list of events.
    public function test_a_mail_triggers_conditions_are_checked_against_the_four_fields(): void
    {
        $when = [['field' => 'body', 'equals' => 'x'], ['field' => 'subject', 'changed' => true]];

        $this->assertSame([
            'start: condition 1: "body" is not among the mail\'s fields',
            'start: condition 2: changed needs a record whose events list updated',
        ], $this->mailProblems(['mailbox' => 'support', 'when' => $when]));
    }

    // Fails without: MailTrigger::gives() listing the mailbox and the four texts under fields.
    public function test_a_mail_trigger_gives_its_mailbox_and_four_texts(): void
    {
        $this->registry()->mailbox('support');

        $this->assertSame([
            ['path' => 'mailbox', 'type' => 'string'],
            ['path' => 'fields', 'type' => 'group'],
            ['path' => 'fields.from', 'type' => 'string'],
            ['path' => 'fields.to', 'type' => 'string'],
            ['path' => 'fields.subject', 'type' => 'string'],
            ['path' => 'fields.text', 'type' => 'string'],
        ], $this->registry()->nodeType('trigger.mail')->gives(['mailbox' => 'support']));
    }

    // Fails without: gives() answering null for a mailbox nobody registered.
    public function test_a_mail_trigger_of_an_unregistered_mailbox_gives_nothing(): void
    {
        $this->assertNull($this->registry()->nodeType('trigger.mail')->gives(['mailbox' => 'sales']));
    }

    private function mailOutput(array $input): array
    {
        return $this->registry()->nodeType('trigger.mail')->run(['mailbox' => 'support'], new RunContext($input))->output;
    }

    // Fails without: run() putting out the four fields alone, each that the input holds no text for as ''.
    public function test_a_mail_trigger_puts_out_four_texts_whatever_it_is_given(): void
    {
        $empty = ['from' => '', 'to' => '', 'subject' => '', 'text' => ''];

        $this->assertSame(
            ['mailbox' => 'support', 'fields' => ['from' => 'ann@example.com'] + $empty],
            $this->mailOutput(['mailbox' => 'support', 'fields' => ['from' => 'ann@example.com', 'subject' => 1042, 'cc' => 'x']]),
        );
        $this->assertSame(['mailbox' => 'support', 'fields' => $empty], $this->mailOutput(['mailbox' => 'support']));
    }

    // Fails without: run() filling the mailbox the input does not hold.
    public function test_a_mail_trigger_puts_out_an_empty_mailbox_where_it_is_given_none(): void
    {
        $this->assertSame('', $this->mailOutput(['text' => 'Hello'])['mailbox']);
    }
}
