<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\OrderPaid;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** What a flow's trigger caught, and the fields of an event it caught, as the dashboard reads them. */
class StartsEndpointTest extends TestCase
{
    use ListeningFlow;
    use ReadsStoredJson;
    use RefreshDatabase;
    use WithoutChainMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('runPlexus', fn (?Authenticatable $user) => true);
        Queue::fake();
        $this->travelTo('2026-12-17 08:00:00');
    }

    /** @return list<array<string, mixed>> */
    private function starts(string $slug): array
    {
        return $this->getJson("/plexus/api/flows/{$slug}/starts")->assertOk()->json('starts');
    }

    /** @return list<array<string, mixed>> */
    private function eventFields(string $slug, string $name): array
    {
        return $this->getJson("/plexus/api/flows/{$slug}/event-fields/{$name}")->assertOk()->json('fields');
    }

    /** A run of the flow's version, stored at this moment. */
    private function ran(string $by, array $input, string $status = 'done'): Run
    {
        return Run::create([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => $by,
            'status' => $status, 'input' => $input, 'started_at' => now(),
        ]);
    }

    /** A firing as a trigger in trial keeps it, stored at this moment. */
    private function kept(string $kind, string $source, ?string $event, ?string $subject, string $input): void
    {
        Firing::query()->insert([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'kind' => $kind, 'source' => $source,
            'event' => $event, 'subject' => $subject, 'input' => $input, 'state' => Firing::TRIAL, 'created_at' => now(),
        ]);
    }

    // Fails without: StartsResource::fromRun() answering a record's run with its input whole, and the newest first.
    public function test_a_listening_flow_answers_the_runs_it_started_with_their_inputs_whole_the_newest_first(): void
    {
        $this->listening(fields: ['id', 'status', 'note']);
        $order = Order::create(['status' => 'new', 'total' => 10, 'note' => str_repeat('n', 300)]);
        $this->travel(5)->seconds();
        $order->update(['status' => 'paid']);

        $starts = $this->starts('follow-up');

        $this->assertCount(2, $starts);
        $key = (string) $order->getKey();
        $this->assertSame(['at', 'by', 'version', 'source', 'event', 'subject', 'input'], array_keys($starts[0]));
        $this->assertSame(['2026-12-17T08:00:05+00:00', 'record', 1, 'orders', 'updated', $key], array_slice(array_values($starts[0]), 0, 6));
        $this->assertSame(['2026-12-17T08:00:00+00:00', 'record', 1, 'orders', 'created', $key], array_slice(array_values($starts[1]), 0, 6));
        $this->assertSame(['status'], $starts[0]['input']['changed']);
        $this->assertSame(str_repeat('n', 300), $starts[1]['input']['fields']['note']);
        $this->assertEquals(Run::query()->orderBy('id')->pluck('input')->reverse()->values()->all(), array_column($starts, 'input'));
    }

    // Fails without: StartsResource::fromFiring() and the firings a trial kept, `by` their kind and `version` null.
    public function test_a_flow_in_trial_answers_the_firings_it_kept(): void
    {
        $this->listeningToEvent(mode: 'trial');
        event(new OrderPaid(Order::create(['status' => 'paid', 'total' => 58]), 58.5));

        $this->assertSame([[
            'at' => '2026-12-17T08:00:00+00:00', 'by' => 'event', 'version' => null, 'source' => 'order-paid', 'event' => null,
            'subject' => null, 'input' => ['event' => 'order-paid', 'fields' => ['order' => 1, 'total' => 58.5]],
        ]], $this->starts('paid'));
    }

    // Fails without: the runs that a flow's end started, and the ending and the ended run's id of a run and of a kept firing
    public function test_a_run_and_a_kept_firing_of_a_flow_trigger_are_starts_to_fill_from(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'first');
        $after = $this->listeningToFlow(fields: ['text']);
        $caused = $this->app->make(Plexus::class)->run('first', [])->getKey();
        $this->travel(1)->seconds();
        $this->giveMode($after->activeVersion, 'trial');
        $kept = $this->app->make(Plexus::class)->run('first', [])->getKey();

        $start = fn (int $second, ?int $version, int $run) => [
            'at' => "2026-12-17T08:00:0{$second}+00:00", 'by' => 'flow', 'version' => $version, 'source' => 'first', 'event' => 'done', 'subject' => (string) $run,
            'input' => ['flow' => 'first', 'run' => $run, 'status' => 'done', 'failure' => null, 'fields' => ['text' => 'Kept.']],
        ];
        $this->assertSameStored([$start(1, null, $kept), $start(0, 1, $caused)], $this->starts('after'));
    }

    // Fails without: the newest 20 of the runs and of the firings, merged by time and cut to 20.
    public function test_runs_and_firings_are_merged_by_time_and_twenty_of_them_are_answered(): void
    {
        $this->listening();
        for ($start = 0; $start < 25; $start++) {
            $this->travel(1)->seconds();
            if ($start % 2 === 0) {
                $this->ran('record', ['record' => 'orders', 'event' => 'created', 'key' => (string) $start, 'fields' => ['id' => $start], 'changed' => []]);
            } else {
                $this->kept('record', 'orders', 'created', (string) $start, '{"record":"orders","event":"created","key":"'.$start.'","fields":{"id":'.$start.'},"changed":[]}');
            }
        }

        $starts = $this->starts('follow-up');

        $this->assertSame(array_map('strval', range(24, 5)), array_column($starts, 'subject'));
        $this->assertSame([1, null], [$starts[0]['version'], $starts[1]['version']]);
    }

    // Fails without: the runs started by hand, at a time or by a webhook for a flow that starts so, a refused one too.
    public function test_a_flow_started_by_hand_answers_its_runs_by_hand_at_a_time_and_by_a_webhook(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'by-hand');
        $this->ran('manual', ['topic' => 'first']);
        $this->travel(1)->seconds();
        $this->ran('schedule', ['topic' => 'refused'], 'refused');
        $this->travel(1)->seconds();
        $this->ran('webhook', ['topic' => 'hooked', 'tags' => []]);
        $this->travel(1)->seconds();
        $this->ran('evaluation', ['topic' => 'played']);
        $this->ran('chat', ['text' => 'Hi']);
        $null = $this->ran('manual', ['topic' => 'none']);
        DB::table('plexus_runs')->where('id', $null->getKey())->update(['input' => 'null']);

        $starts = $this->starts('by-hand');

        $this->assertSameStored([
            ['at' => '2026-12-17T08:00:02+00:00', 'by' => 'webhook', 'version' => 1, 'source' => null, 'event' => null, 'subject' => null, 'input' => ['topic' => 'hooked', 'tags' => []]],
            ['at' => '2026-12-17T08:00:01+00:00', 'by' => 'schedule', 'version' => 1, 'source' => null, 'event' => null, 'subject' => null, 'input' => ['topic' => 'refused']],
            ['at' => '2026-12-17T08:00:00+00:00', 'by' => 'manual', 'version' => 1, 'source' => null, 'event' => null, 'subject' => null, 'input' => ['topic' => 'first']],
        ], $starts);
    }

    // Fails without: a draft's run offered among the earlier starts of a flow started by hand.
    public function test_a_flow_started_by_hand_answers_the_runs_of_a_draft(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'by-hand');
        $this->ran('draft', ['topic' => 'tried']);

        $starts = $this->starts('by-hand');

        $this->assertSame(['draft'], array_column($starts, 'by'));
    }

    // Fails without: StartedBy::MCP among the kinds a flow started by hand lists
    public function test_a_flow_started_by_hand_answers_the_runs_of_an_outside_agent(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'by-hand');
        $this->ran('mcp', ['topic' => 'asked']);

        $this->assertSameStored([
            [
                'at' => '2026-12-17T08:00:00+00:00', 'by' => 'mcp', 'version' => 1,
                'source' => null, 'event' => null, 'subject' => null, 'input' => ['topic' => 'asked'],
            ],
        ], $this->starts('by-hand'));
    }

    // Fails without: StartedBy::MCP among the runs a listening flow lists, beside its trigger's own runs and firings
    public function test_a_listening_flow_answers_an_outside_agents_runs_beside_its_own(): void
    {
        $this->listeningToEvent(mode: 'trial');
        $this->kept('event', 'order-paid', null, null, '{"event":"order-paid"}');
        $this->travel(1)->seconds();
        $this->ran('event', ['event' => 'order-paid']);
        $this->travel(1)->seconds();
        $this->ran('mcp', ['event' => 'order-paid']);
        $this->ran('manual', ['event' => 'order-paid']);

        $this->assertSame(['mcp', 'event', 'event'], array_column($this->starts('paid'), 'by'));
    }

    // Fails without: the runs a call started, each with the flow that called it, read for all of them together
    public function test_the_earlier_runs_of_a_flow_started_by_hand_hold_the_runs_a_call_started(): void
    {
        $caller = $this->flowAt(['type' => 'trigger.manual'], null, 'paid-order-thanks');
        $calling = $this->ran('manual', []);
        $gone = $this->ran('manual', []);
        $this->flowAt(['type' => 'trigger.manual'], null, 'customer-note');
        $this->ran('manual', ['topic' => 'by hand']);
        // The first read of all asks the schema for the waits' table, and it is remembered.
        $this->starts('customer-note');
        $byHand = count($this->statementsOf(fn () => $this->starts('customer-note')));
        foreach ([$gone, $calling] as $origin) {
            $this->travel(1)->seconds();
            $this->ran('subflow', ['order' => $origin->getKey()])->update(['origin_run_id' => $origin->getKey()]);
        }
        $gone->delete();

        $starts = $this->starts('customer-note');

        $start = fn (int $second, ?string $source, Run $origin): array => [
            'at' => "2026-12-17T08:00:0{$second}+00:00", 'by' => 'subflow', 'version' => 1, 'source' => $source, 'event' => null, 'subject' => null,
            'input' => ['order' => $origin->getKey()],
        ];
        $this->assertSameStored([$start(2, $caller->slug, $calling), $start(1, null, $gone)], array_slice($starts, 0, 2));
        $this->assertSame(['manual', null], [$starts[2]['by'], $starts[2]['source']]);
        $this->assertCount($byHand + 1, $this->statementsOf(fn () => $this->starts('customer-note')));
    }

    // Fails without: an input's empty object answered as an object, read from the stored text.
    public function test_an_empty_object_in_an_input_is_answered_as_an_object(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'by-hand');
        $this->ran('manual', ['topic' => 'first', 'extra' => new \stdClass]);

        $this->assertStringContainsString('"extra":{}', $this->get('/plexus/api/flows/by-hand/starts')->assertOk()->getContent());
    }

    // Fails without: an empty list for a chat flow and for a flow with no version.
    public function test_a_chat_flow_and_a_flow_with_no_version_answer_no_starts(): void
    {
        $this->flowAt(['type' => 'trigger.chat'], null, 'chat');
        $this->ran('chat', ['text' => 'Hi']);
        $this->ran('manual', ['text' => 'By hand']);
        Flow::create(['slug' => 'no-version', 'name' => 'No version']);

        $this->assertSame([], $this->starts('chat'));
        $this->assertSame([], $this->starts('no-version'));
        $this->getJson('/plexus/api/flows/missing/starts')->assertNotFound();
        $this->getJson('/plexus/api/flows/missing/event-fields/order-paid')->assertNotFound();
    }

    // Fails without: the controller's ask for runPlexus or casePlexus before `starts`, and none before `event-fields`.
    public function test_starts_need_running_or_cases_and_event_fields_need_viewing_alone(): void
    {
        $this->listeningToEvent();
        Gate::define('runPlexus', fn (?Authenticatable $user) => false);
        Gate::define('casePlexus', fn (?Authenticatable $user) => false);

        $this->getJson('/plexus/api/flows/paid/starts')->assertForbidden();
        $this->getJson('/plexus/api/flows/missing/starts')->assertForbidden();
        $this->getJson('/plexus/api/flows/paid/event-fields/order-paid')->assertOk();

        Gate::define('casePlexus', fn (?Authenticatable $user) => true);
        $this->getJson('/plexus/api/flows/paid/starts')->assertOk();
    }

    // Fails without: the names and types of the newest kept start of the event asked for, and of no other event.
    public function test_event_fields_answer_the_names_and_types_of_the_newest_start_of_that_event(): void
    {
        $this->listeningToEvent();
        event(new OrderPaid(Order::create(['status' => 'paid', 'total' => 58]), 58.5));
        $this->travel(1)->seconds();
        $this->ran('event', ['event' => 'order-shipped', 'fields' => ['carrier' => 'post']]);
        $this->travel(1)->seconds();
        $this->kept('event', 'order-shipped', null, null, '{"event":"order-shipped","fields":{"tags":["a","b"],"counts":[1,2],'
            .'"rates":[1.5],"flags":[true],"mixed":[1,"a"],"empty":[],"group":{"a":1},"none":null,"sent":false,"12":"x"}}');

        $this->assertSame([
            ['name' => 'order', 'type' => 'integer', 'list' => false],
            ['name' => 'total', 'type' => 'number', 'list' => false],
        ], $this->eventFields('paid', 'order-paid'));
        $this->assertSame([
            ['name' => '12', 'type' => 'string', 'list' => false],
            ['name' => 'counts', 'type' => 'integer', 'list' => true],
            ['name' => 'empty', 'type' => 'any', 'list' => false],
            ['name' => 'flags', 'type' => 'boolean', 'list' => true],
            ['name' => 'group', 'type' => 'any', 'list' => false],
            ['name' => 'mixed', 'type' => 'any', 'list' => false],
            ['name' => 'none', 'type' => 'any', 'list' => false],
            ['name' => 'rates', 'type' => 'number', 'list' => true],
            ['name' => 'sent', 'type' => 'boolean', 'list' => false],
            ['name' => 'tags', 'type' => 'string', 'list' => true],
        ], $this->eventFields('paid', 'order-shipped'));
        $this->assertSame([], $this->eventFields('paid', 'never-caught'));
        $this->assertStringNotContainsString('58.5', $this->get('/plexus/api/flows/paid/event-fields/order-paid')->getContent());
    }

    // Fails without: event-fields reading runs started by an event alone, so a record's run of `updated` is not one.
    public function test_a_record_run_is_no_start_of_an_event_named_as_its_record_event(): void
    {
        $this->listening();
        $this->ran('record', ['record' => 'orders', 'event' => 'updated', 'key' => '1', 'fields' => ['id' => 1], 'changed' => []]);
        $this->kept('record', 'updated', 'updated', '1', '{"record":"updated","event":"updated","key":"1","fields":{"id":1},"changed":[]}');

        $this->assertSame([], $this->eventFields('follow-up', 'updated'));
    }

    // Fails without: a kept mail's `subject` column, which holds the hashed key, left out of the start.
    public function test_a_kept_mail_is_handed_with_its_input_and_no_subject(): void
    {
        $this->listeningToMail(mode: null);
        $this->handOver();

        $answer = $this->getJson('/plexus/api/flows/mailed/starts')->assertOk();

        $this->assertSameStored([[
            'at' => '2026-12-17T08:00:00+00:00', 'by' => 'mail', 'version' => null, 'source' => 'support', 'event' => null, 'subject' => null,
            'input' => ['mailbox' => 'support', 'fields' => ['from' => 'ann@example.com', 'to' => 'support@example.com', 'subject' => 'Invoice 1042 is wrong', 'text' => 'Hello']],
        ]], $answer->json('starts'));
        $this->assertNoHashedKey((string) $answer->getContent());
    }

    // Fails without: the mail's arm of fromRun(), where the run's start names no source.
    public function test_a_mails_run_is_a_start_of_its_mailbox(): void
    {
        $this->listeningToMail();
        $this->handOver();

        $start = $this->starts('mailed')[0];

        $this->assertSame(['mail', 'support', null, null], [$start['by'], $start['source'], $start['event'], $start['subject']]);
    }
}
