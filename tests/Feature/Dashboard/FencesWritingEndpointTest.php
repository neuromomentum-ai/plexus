<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The fences of a flow, saved together from the stamp the page read; the times are never written by it. */
class FencesWritingEndpointTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

    private const A = '{"name":"a","max":5,"per_hours":1,"by":"caller","weight":1.0}';

    private const B = '{"name":"b","max":5,"per_hours":1,"by":"caller","weight":1}';

    private const STALE = 'The fences of this flow have been changed since the page read them: read them again.';

    private const FENCES = [
        'limits' => [['name' => 'per-caller', 'max' => 5, 'per_hours' => 1, 'by' => 'caller']],
        'budget' => ['day' => 5.5, 'month' => 50, 'usd_rate' => 0.92, 'currency' => 'EUR'],
        'breaker' => ['failures' => 3, 'window_minutes' => 10, 'rest_minutes' => 30],
        'time_limit' => 120,
        'refused' => ['budget' => 'Šiandien – daugiau ne'],
    ];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('fencePlexus', fn (?Authenticatable $user) => true);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
    }

    private function save(array $body, string $slug = 'decide'): TestResponse
    {
        return $this->putJson("/plexus/api/flows/{$slug}/fences", $body);
    }

    private function raw(string $body, array $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json']): TestResponse
    {
        return $this->call('PUT', '/plexus/api/flows/decide/fences', [], [], [], $server, $body);
    }

    private function stamp(): string
    {
        return FenceWriting::stamp(Flow::bySlug('decide'));
    }

    private function stored(): array
    {
        return json_decode((string) DB::table('plexus_flows')->where('slug', 'decide')->value('settings'), true);
    }

    private function times(): array
    {
        return [$this->entry('monday-morning', '0 8 * * 1')];
    }

    public function test_one_who_may_change_fences_saves_their_keys_and_the_times_are_kept(): void
    {
        $this->scheduled($this->times());

        $answer = $this->save(['fences' => self::FENCES, 'stamp' => $this->stamp()])->assertOk();

        $this->assertSameStored(['schedules' => $this->times()] + self::FENCES, $this->stored(), 'The times as they were, then the keys sent.');
        $this->assertSame(['saved' => true, 'stamp' => $this->stamp()], $answer->json());
        // The stamp is read from the fences as stored, so it is the hash of the keys as the input wrote them only
        // where the server keeps the keys of an object in order.
        if ($this->storedKeyOrderIsKept()) {
            $this->assertSame(hash('sha256', serialize([
                self::FENCES['limits'], self::FENCES['budget'], null, self::FENCES['breaker'], self::FENCES['time_limit'], self::FENCES['refused'],
            ])), $answer->json('stamp'));
        }
    }

    public function test_a_key_absent_from_the_body_is_removed(): void
    {
        $this->scheduled($this->times(), self::FENCES);

        $this->save(['fences' => ['time_limit' => 30], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSameStored(['time_limit' => 30, 'schedules' => $this->times()], $this->stored());

        $this->save(['fences' => [], 'stamp' => $this->stamp()])->assertOk();
        $this->assertSameStored(['schedules' => $this->times()], $this->stored());
    }

    public function test_the_times_key_or_any_other_key_is_refused_as_not_a_fence(): void
    {
        $this->scheduled($this->times());
        $before = $this->stored();

        $this->save(['fences' => ['schedules' => [], 'colour' => 'red', 'time_limit' => 30], 'stamp' => $this->stamp()])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'The fences have problems.', 'problems' => ['fences' => [
                'settings.schedules is not a fence of the flow',
                'settings.colour is not a fence of the flow',
            ]]]);
        $this->assertSame($before, $this->stored());

        $this->save(['fences' => [1, 2], 'stamp' => $this->stamp()])->assertStatus(422)
            ->assertJsonPath('problems.fences', ['fences must be an object']);
        $this->save(['stamp' => $this->stamp()])->assertStatus(422)
            ->assertJsonPath('problems.fences', ['fences must be an object']);
        $this->assertSame($before, $this->stored());
    }

    public function test_faults_are_answered_by_field_with_the_rules_sentences(): void
    {
        $this->scheduled($this->times());
        $before = $this->stored();

        $this->save(['fences' => [
            'limits' => [self::FENCES['limits'][0], ['name' => 'x', 'max' => 0, 'per_hours' => 1, 'by' => 'caller'], 'text'],
            'budget' => ['day' => 0, 'month' => 5, 'usd_rate' => 1, 'currency' => 'EUR'],
            'breaker' => ['failures' => 'many', 'window_minutes' => 1, 'rest_minutes' => 1],
            'time_limit' => 9000,
            'refused' => ['cold' => 'No.', 'rate' => 5],
        ], 'stamp' => $this->stamp()])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'The fences have problems.', 'problems' => [
                'limits' => [
                    1 => ['max' => ['settings.limits.1.max must be an integer of at least 1']],
                    2 => ['entry' => ['settings.limits.2 must be an object']],
                ],
                'budget' => ['day' => ['settings.budget.day must be a number above 0']],
                'breaker' => ['failures' => ['settings.breaker.failures must be an integer of at least 1']],
                'time_limit' => ['settings.time_limit must be an integer from 1 to 600'],
                'refused' => [
                    'cold' => ['settings.refused.cold is not a known reason'],
                    'rate' => ['settings.refused.rate must be a string'],
                ],
            ]]);
        $this->assertSame($before, $this->stored());

        $this->save(['fences' => ['limits' => 'x', 'budget' => 3], 'stamp' => $this->stamp()])
            ->assertStatus(422)
            ->assertJsonPath('problems.fences', ['settings.limits must be a list', 'settings.budget must be an object']);
    }

    // Fails without: each fault of a save under its own field, the fields in the order the check asks them
    public function test_faults_in_every_place_at_once_are_answered_in_the_order_of_the_check(): void
    {
        $this->scheduled($this->times());

        $answer = $this->save(['fences' => [
            'trigger' => ['mode' => 'loud'],
            'refused' => ['cold' => 'No.', 'rate' => 5],
            'time_limit' => 0,
            'breaker' => ['failures' => 0, 'window_minutes' => 1, 'rest_minutes' => 'x'],
            'chain_budget' => 0,
            'schedules' => [7],
            'budget' => ['day' => 0, 'month' => 5, 'usd_rate' => 1, 'currency' => ''],
            'limits' => [['name' => '', 'max' => 0, 'per_hours' => 1, 'by' => 'all', 'tag' => 3], 'text'],
        ], 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame('{"message":"The fences have problems.","problems":{'
            .'"fences":["settings.trigger is not a fence of the flow","settings.schedules is not a fence of the flow"],'
            .'"limits":{"0":{"name":["settings.limits.0.name must be a non-empty string"],"max":["settings.limits.0.max must be an integer of at least 1"],"by":["settings.limits.0.by must be caller or thread"],"tag":["settings.limits.0.tag must be a string"]},"1":{"entry":["settings.limits.1 must be an object"]}},'
            .'"budget":{"day":["settings.budget.day must be a number above 0"],"currency":["settings.budget.currency must be a non-empty string"]},'
            .'"chain_budget":["settings.chain_budget must be a number above 0"],'
            .'"breaker":{"failures":["settings.breaker.failures must be an integer of at least 1"],"rest_minutes":["settings.breaker.rest_minutes must be an integer of at least 1"]},'
            .'"time_limit":["settings.time_limit must be an integer from 1 to 600"],'
            .'"refused":{"cold":["settings.refused.cold is not a known reason"],"rate":["settings.refused.rate must be a string"]}}}', $answer->getContent());
    }

    // Fails without: a refusal's reason taken whole, whatever it holds, as the key of its fault
    public function test_a_reason_that_reads_like_a_sentence_keeps_its_fault_under_itself(): void
    {
        $this->scheduled($this->times());

        $answer = $this->save(['fences' => ['refused' => ['a.b' => '', 'a b' => '', '' => '', '7' => '', 'x must be a string' => '', 'x is not a known reason' => '']], 'stamp' => $this->stamp()])->assertStatus(422);
        $this->assertSame('{"message":"The fences have problems.","problems":{"refused":{'
            .'"a.b":["settings.refused.a.b is not a known reason"],'
            .'"a b":["settings.refused.a b is not a known reason"],'
            .'"":["settings.refused. is not a known reason"],'
            .'"7":["settings.refused.7 is not a known reason"],'
            .'"x must be a string":["settings.refused.x must be a string is not a known reason"],'
            .'"x is not a known reason":["settings.refused.x is not a known reason is not a known reason"]}}}', $answer->getContent());

        $listed = $this->save(['fences' => ['refused' => ['a']], 'stamp' => $this->stamp()])->assertStatus(422);
        $this->assertSame('{"message":"The fences have problems.","problems":{"refused":[["settings.refused.0 is not a known reason"]]}}', $listed->getContent());
    }

    public function test_the_faults_of_limits_are_an_object_by_index_even_from_the_first(): void
    {
        $this->scheduled($this->times());
        $bad = ['name' => 'x', 'max' => 0, 'per_hours' => 1, 'by' => 'caller'];

        $answer = $this->save(['fences' => ['limits' => [$bad, 'text']], 'stamp' => $this->stamp()])->assertStatus(422);

        $problems = json_decode($answer->getContent())->problems;
        $this->assertIsObject($problems->limits, 'The limits\' faults are an object, as docs/guides/dashboard.md documents, never a list.');
        $this->assertSame(['settings.limits.0.max must be an integer of at least 1'], $problems->limits->{'0'}->max);
        $this->assertSame(['settings.limits.1 must be an object'], $problems->limits->{'1'}->entry);

        $stampless = json_decode($this->save(['fences' => ['limits' => [$bad]]])->assertStatus(422)->getContent())->problems;
        $this->assertIsObject($stampless->limits);
    }

    public function test_a_stale_stamp_is_answered_409_with_its_sentence_and_nothing_written(): void
    {
        $this->scheduled($this->times(), ['time_limit' => 30]);
        $stamp = $this->stamp();
        $this->flow->update(['settings' => ['time_limit' => 40, 'schedules' => $this->times()]]);
        $stored = $this->stored();
        $changes = $this->flow->settingsChanges()->count();

        $this->save(['fences' => self::FENCES, 'stamp' => $stamp])->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame($stored, $this->stored());
        $this->assertSame($changes, $this->flow->settingsChanges()->count());
    }

    public function test_a_times_save_does_not_stale_the_fences_nor_the_fences_the_times(): void
    {
        $budget = ['day' => 1.0, 'month' => 2, 'usd_rate' => 1.0, 'currency' => 'EUR'];
        // What the page sends back of the budget: JavaScript reads 1.0 as 1.
        $sent = ['day' => 1, 'month' => 2, 'usd_rate' => 1, 'currency' => 'EUR'];
        $this->scheduled([$this->entry(input: [])], ['time_limit' => 30, 'budget' => $budget]);
        $fences = $this->stamp();
        $times = TriggerResource::stamp(Flow::bySlug('decide'));

        // The times are saved, and the stamp their answer gives is kept as the page keeps it.
        $times = $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [$this->entry('monday-morning', input: [], on: false)], 'stamp' => $times])
            ->assertOk()->json('stamp');
        $this->assertSame($fences, $this->stamp(), 'A save of the times leaves the fences stamp as it was.');

        // The fences are saved from the stamp read before the times' save, and their answer's stamp is kept.
        $fences = $this->save(['fences' => ['time_limit' => 60, 'budget' => $sent], 'stamp' => $fences])->assertOk()->json('stamp');
        $this->assertSameStored([$this->entry('monday-morning', input: [], on: false)], $this->stored()['schedules']);
        $this->assertSame(1.0, $this->stored()['budget']['day']);
        $this->assertInstanceOf(\stdClass::class, json_decode($this->rawText(), false)->schedules[0]->input);

        // The times' stamp from before the fences' save still saves the times, and the fences' stamp from before that
        // save still saves the fences.
        $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [], 'stamp' => $times])->assertOk();
        $this->save(['fences' => ['time_limit' => 90, 'budget' => $sent], 'stamp' => $fences])->assertOk();
        $this->assertSameStored(['time_limit' => 90, 'budget' => $budget, 'schedules' => []], $this->stored());
    }

    public function test_the_application_s_refusal_is_answered_422_under_application(): void
    {
        $this->scheduled($this->times(), ['time_limit' => 30]);
        $this->app->make(Plexus::class)->settingsCheck(fn (array $settings, Flow $flow) => ['No more than 20 seconds here.']);
        $before = $this->stored();

        $this->save(['fences' => ['time_limit' => 90], 'stamp' => $this->stamp()])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'The application refused these fences.', 'problems' => ['application' => ['No more than 20 seconds here.']]]);

        $this->assertSame($before, $this->stored());
    }

    public function test_the_times_stored_past_the_check_refuse_the_save_in_words_of_the_fences(): void
    {
        $this->scheduled($this->times(), ['time_limit' => 30]);
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => json_encode(['time_limit' => 30, 'schedules' => 'broken'])]);
        $before = $this->stored();

        $answer = $this->save(['fences' => ['time_limit' => 90], 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame(FenceWriting::OTHERS, $answer->json('message'));
        $this->assertNotEmpty($answer->json('problems.settings'));
        $this->assertSame($before, $this->stored());
    }

    public function test_unknown_keys_inside_a_limit_are_kept_as_sent(): void
    {
        $this->scheduled($this->times());
        $limit = ['name' => 'a', 'max' => 2, 'per_hours' => 3, 'by' => 'thread', 'tag' => 'vip', 'note' => ['kept' => true]];

        $this->save(['fences' => ['limits' => [$limit]], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSameStored([$limit], $this->stored()['limits']);
    }

    public function test_the_body_guards(): void
    {
        $this->scheduled($this->times());
        $stamp = $this->stamp();
        $before = $this->stored();

        $this->raw('{"fences":{},"stamp":"'.$stamp.'"}', ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'])
            ->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
        $this->raw(json_encode(['fences' => ['limits' => [['name' => str_repeat('x', 262144)]]], 'stamp' => $stamp]))
            ->assertStatus(413)->assertExactJson(['message' => 'The body is larger than 262144 bytes.']);
        $this->raw('{"fences":'.str_repeat('[', 40).str_repeat(']', 40).',"stamp":"'.$stamp.'"}')
            ->assertStatus(422)->assertExactJson(['message' => 'The body may nest at most 32 levels deep.']);
        $this->raw('{"fences":{"time_limit":1e999},"stamp":"'.$stamp.'"}')
            ->assertStatus(422)->assertExactJson(['message' => 'A number in the body is not finite.']);
        $this->raw('[1,2]')->assertStatus(422)->assertExactJson(['message' => 'The body must be a JSON object.']);
        $this->raw('"x"')->assertStatus(422)->assertExactJson(['message' => 'The body must be a JSON object.']);

        foreach ([null, 5, 'xyz', strtoupper($stamp), substr($stamp, 1)] as $bad) {
            $this->save(['fences' => ['time_limit' => 5], 'stamp' => $bad])
                ->assertStatus(422)
                ->assertExactJson(['message' => 'The fences have problems.', 'problems' => ['stamp' => ['stamp must be the stamp the page read']]]);
        }
        $this->save(['fences' => 'x'])->assertStatus(422)
            ->assertJsonPath('problems.fences', ['fences must be an object'])
            ->assertJsonPath('problems.stamp', ['stamp must be the stamp the page read']);

        $this->assertSame($before, $this->stored());
    }

    public function test_the_gate_is_asked_by_its_own_name(): void
    {
        $this->scheduled($this->times());
        $this->app['env'] = 'testing';
        foreach (['changePlexus', 'editPlexus', 'exportPlexus', 'activatePlexus', 'evaluatePlexus', 'overrulePlexusJudge', 'runPlexus', 'triggerPlexus'] as $other) {
            Gate::define($other, fn (?Authenticatable $user) => true);
        }
        $body = ['fences' => ['time_limit' => 5], 'stamp' => $this->stamp()];
        $before = $this->stored();

        Gate::define('fencePlexus', fn (?Authenticatable $user) => false);
        $this->save($body)->assertForbidden();
        $this->assertSame($before, $this->stored());

        Gate::define('fencePlexus', fn (?Authenticatable $user) => true);
        $this->save($body)->assertOk();
    }

    public function test_a_save_is_credited_to_the_dashboard_and_recorded(): void
    {
        $this->scheduled($this->times(), ['time_limit' => 30]);
        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'ada@example.test']));
        $changes = $this->flow->settingsChanges()->count();

        $this->save(['fences' => ['time_limit' => 90], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame($changes + 1, $this->flow->settingsChanges()->count());
        $change = $this->flow->settingsChanges()->first();
        $this->assertSame(['dashboard', 'ada@example.test'], [$change->via, $change->actor]);
        $this->assertSameStored(['time_limit' => 30, 'schedules' => $this->times()], $change->before);
        $this->assertSameStored(['time_limit' => 90, 'schedules' => $this->times()], $change->after);

        // A save that changes nothing is a save: 200, and no row.
        $this->save(['fences' => ['time_limit' => 90], 'stamp' => $this->stamp()])->assertOk();
        $this->assertSame($changes + 1, $this->flow->settingsChanges()->count());
    }

    /** The row as the site's has it: whole floats and an empty map written as text, past the model. */
    private function holdRaw(string $settings): void
    {
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $settings]);
    }

    private function rawText(): string
    {
        return (string) DB::table('plexus_flows')->where('slug', 'decide')->value('settings');
    }

    /** @return list<string> the keys the newest history row tells of */
    private function lastChangeKeys(): array
    {
        $changes = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('fences.changes');

        return array_map(fn (array $change) => $change['key'], $changes[0]['changes'] ?? []);
    }

    public function test_a_whole_float_the_page_sends_back_as_an_int_stays_a_float_and_the_history_lists_only_what_changed(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"time_limit":30,"budget":{"day":1.0,"month":2.5,"usd_rate":1.0,"currency":"EUR"}}');
        $changes = $this->flow->settingsChanges()->count();

        $this->save(['fences' => ['time_limit' => 60, 'budget' => ['day' => 1, 'month' => 2.5, 'usd_rate' => 1, 'currency' => 'EUR']], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame(1.0, $this->stored()['budget']['day']);
        $this->assertSame(1.0, $this->stored()['budget']['usd_rate']);
        $this->assertSame(60, $this->stored()['time_limit']);
        $this->assertSame($changes + 1, $this->flow->settingsChanges()->count());
        $this->assertSame(['time_limit'], $this->lastChangeKeys());
    }

    public function test_inside_a_key_what_the_page_did_not_change_is_kept_and_what_it_changed_is_stored_as_sent(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"budget":{"day":1.0,"month":2.0,"usd_rate":1.0,"currency":"EUR"},"limits":[{"name":"a","max":5,"per_hours":1,"by":"caller","weight":1.0}]}');

        $this->save(['fences' => [
            'budget' => ['day' => 1, 'month' => 3, 'usd_rate' => 1, 'currency' => 'EUR'],
            'limits' => [['name' => 'a', 'max' => 5, 'per_hours' => 1, 'by' => 'caller', 'weight' => 1]],
        ], 'stamp' => $this->stamp()])->assertOk();

        $budget = $this->stored()['budget'];
        $this->assertSame([1.0, 3, 1.0], [$budget['day'], $budget['month'], $budget['usd_rate']]);
        $this->assertSame(1.0, $this->stored()['limits'][0]['weight']);
    }

    public function test_a_save_that_changes_nothing_in_the_page_s_terms_writes_nothing_and_answers_as_it_always_did(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"budget":{"day":1.0,"month":2.0,"usd_rate":1.0,"currency":"EUR"},"refused":{},"schedules":[]}');
        $stamp = $this->stamp();
        $raw = $this->rawText();
        $changes = $this->flow->settingsChanges()->count();

        $answer = $this->save(['fences' => ['budget' => ['day' => 1, 'month' => 2, 'usd_rate' => 1, 'currency' => 'EUR'], 'refused' => []], 'stamp' => $stamp])->assertOk();

        $this->assertSame(['saved' => true, 'stamp' => $stamp], $answer->json());
        $this->assertSame($raw, $this->rawText(), 'The column is byte for byte as it was.');
        $this->assertSame($changes, $this->flow->settingsChanges()->count());
    }

    public function test_a_number_the_page_changed_is_stored_as_the_page_sent_it(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"budget":{"day":1.0,"month":2.0,"usd_rate":1.0,"currency":"EUR"}}');

        $this->save(['fences' => ['budget' => ['day' => 2, 'month' => 2, 'usd_rate' => 1, 'currency' => 'EUR']], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame(2, $this->stored()['budget']['day']);
        $this->assertSame([2.0, 1.0], [$this->stored()['budget']['month'], $this->stored()['budget']['usd_rate']]);
    }

    public function test_a_key_the_page_removes_is_removed_and_a_key_it_adds_is_added_as_sent(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"time_limit":30,"budget":{"day":1.0,"month":2.0,"usd_rate":1.0,"currency":"EUR"},"breaker":{"failures":3,"window_minutes":10,"rest_minutes":30}}');

        $this->save(['fences' => [
            'budget' => ['day' => 1, 'usd_rate' => 1, 'currency' => 'EUR', 'month' => 2],
            'refused' => ['budget' => 'No more.'],
            'limits' => [['name' => 'a', 'max' => 2, 'per_hours' => 1, 'by' => 'caller']],
        ], 'stamp' => $this->stamp()])->assertOk();

        $stored = $this->stored();
        $this->assertArrayNotHasKey('time_limit', $stored);
        $this->assertArrayNotHasKey('breaker', $stored);
        $this->assertSame(['budget' => 'No more.'], $stored['refused']);
        $this->assertSame(2, $stored['limits'][0]['max']);
        $this->assertSame(1.0, $stored['budget']['day']);
    }

    /** @return array<string, mixed> a limit as the page sends it back */
    private function limit(string $name, int|float $weight, int $max = 5): array
    {
        return ['name' => $name, 'max' => $max, 'per_hours' => 1, 'by' => 'caller', 'weight' => $weight];
    }

    public function test_the_entries_of_a_list_are_paired_whole_so_a_limit_left_in_place_is_kept_whatever_its_index(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"limits":['.self::A.','.self::B.']}');

        $this->save(['fences' => ['limits' => [$this->limit('b', 1)]], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame(1, $this->stored()['limits'][0]['weight'], 'b is kept as stored: an int, not the 1.0 of the entry that stood at its index.');
        $this->assertCount(1, $this->stored()['limits']);
    }

    public function test_limits_that_are_reordered_are_each_kept_as_stored_in_the_order_sent(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"limits":['.self::A.','.self::B.']}');

        $this->save(['fences' => ['limits' => [$this->limit('b', 1), $this->limit('a', 1)]], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame(['b', 'a'], array_column($this->stored()['limits'], 'name'));
        $this->assertSame([1, 1.0], array_column($this->stored()['limits'], 'weight'));
    }

    public function test_an_edited_limit_is_stored_as_sent_with_its_unknown_whole_float_as_the_browser_has_it(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"limits":['.self::A.','.self::B.']}');

        $this->save(['fences' => ['limits' => [$this->limit('a', 1, 9), $this->limit('b', 1)]], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame(9, $this->stored()['limits'][0]['max']);
        $this->assertSame(1, $this->stored()['limits'][0]['weight'], 'An edited entry is stored as sent, so its 1.0 is the browser\'s 1.');
        $this->assertSame(1, $this->stored()['limits'][1]['weight']);
    }

    public function test_a_limit_the_page_adds_to_a_list_and_the_one_that_stood_are_each_what_they_are(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"limits":['.self::A.']}');

        $this->save(['fences' => ['limits' => [$this->limit('c', 1), $this->limit('a', 1)]], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame([1, 1.0], array_column($this->stored()['limits'], 'weight'));
    }

    public function test_a_field_removed_from_and_a_field_added_to_a_budget_a_breaker_and_a_limit_are_as_sent_and_the_rest_is_kept(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"budget":{"day":1.0,"month":2.0,"usd_rate":1.0,"currency":"EUR","old":1.0},"breaker":{"failures":3,"window_minutes":5,"rest_minutes":10,"old":1.0},"limits":['.self::A.']}');

        $this->save(['fences' => [
            'budget' => ['day' => 1, 'month' => 2, 'usd_rate' => 1, 'currency' => 'EUR', 'new' => 1],
            'breaker' => ['failures' => 3, 'window_minutes' => 5, 'rest_minutes' => 10, 'new' => 1],
            'limits' => [['name' => 'a', 'max' => 5, 'per_hours' => 1, 'by' => 'caller', 'new' => 1]],
        ], 'stamp' => $this->stamp()])->assertOk();

        $stored = $this->stored();
        $this->assertSameStored(['day' => 1.0, 'month' => 2.0, 'usd_rate' => 1.0, 'currency' => 'EUR', 'new' => 1], $stored['budget']);
        $this->assertSameStored(['failures' => 3, 'window_minutes' => 5, 'rest_minutes' => 10, 'new' => 1], $stored['breaker']);
        $this->assertSameStored(['name' => 'a', 'max' => 5, 'per_hours' => 1, 'by' => 'caller', 'new' => 1], $stored['limits'][0]);
    }

    public function test_a_whole_float_stored_past_the_check_at_an_integer_only_field_is_kept_and_the_check_refuses_each_fences_save_that_changes_anything(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"time_limit":30,"breaker":{"failures":3.0,"window_minutes":5,"rest_minutes":10}}');
        $raw = $this->rawText();
        $breaker = ['failures' => 3, 'window_minutes' => 5, 'rest_minutes' => 10];

        $this->save(['fences' => ['time_limit' => 30, 'breaker' => $breaker], 'stamp' => $this->stamp()])->assertOk();
        $this->assertSame($raw, $this->rawText(), 'A save that changes nothing writes nothing, and nothing is asked.');

        $answer = $this->save(['fences' => ['time_limit' => 60, 'breaker' => $breaker], 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame(FenceWriting::OTHERS, $answer->json('message'));
        $this->assertSame(['settings.breaker.failures must be an integer of at least 1'], $answer->json('problems.settings'));
        $this->assertSame($raw, $this->rawText());
    }

    public function test_a_change_that_is_only_a_numbers_type_is_listed_with_the_same_value_before_and_after(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"budget":{"day":10,"month":20,"usd_rate":1,"currency":"EUR"}}');
        $this->flow->refresh()->update(['settings' => ['budget' => ['day' => 10.0, 'month' => 20, 'usd_rate' => 1, 'currency' => 'EUR']]]);

        $change = $this->getJson('/plexus/api/flows/decide/settings-changes')->assertOk()->json('data.0');

        $this->assertSame(['budget'], array_column($change['changes'], 'key'));
        $this->assertSame($change['changes'][0]['was'], $change['changes'][0]['became']);
        $this->assertSame(10, $change['changes'][0]['was']['day']);
    }

    public function test_a_stale_stamp_with_floats_stored_is_still_refused_and_nothing_is_written(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"budget":{"day":1.0,"month":2.0,"usd_rate":1.0,"currency":"EUR"}}');
        $stamp = $this->stamp();
        $this->flow->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 9, 'usd_rate' => 1.0, 'currency' => 'EUR']]]);
        $raw = $this->rawText();
        $changes = $this->flow->settingsChanges()->count();

        $this->save(['fences' => ['budget' => ['day' => 1, 'month' => 2, 'usd_rate' => 1, 'currency' => 'EUR']], 'stamp' => $stamp])
            ->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame($raw, $this->rawText());
        $this->assertSame($changes, $this->flow->settingsChanges()->count());
    }

    public function test_a_fences_save_leaves_the_times_byte_for_byte(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"time_limit":30,"schedules":[{"name":"m","cron":"0 8 * * 1","timezone":"UTC","input":{"w":1.0},"on":true}]}');

        $this->save(['fences' => ['time_limit' => 60], 'stamp' => $this->stamp()])->assertOk();

        $stored = json_decode($this->rawText(), false);
        $this->assertSame(60, $stored->time_limit);
        $this->assertSame(1.0, $stored->schedules[0]->input->w);
    }

    // Fails without: `chain_budget` in FenceWriting::KEYS and in FenceResource::KEYS
    public function test_the_fences_save_takes_a_chain_budget_and_reads_it_back(): void
    {
        $this->scheduled($this->times(), ['time_limit' => 30]);
        $stamp = $this->stamp();
        $changes = $this->flow->settingsChanges()->count();

        $answer = $this->save(['fences' => ['time_limit' => 30, 'chain_budget' => 0.5], 'stamp' => $stamp])->assertOk();

        $this->assertNotSame($stamp, $answer->json('stamp'));
        $this->assertSame(0.5, $this->getJson('/plexus/api/flows/decide')->assertOk()->json('fences.settings.chain_budget'));
        $this->assertSame($changes + 1, $this->flow->settingsChanges()->count());
        $this->assertSame(['chain_budget'], $this->lastChangeKeys());
    }

    // Fails without: `chain_budget` in the pattern of FenceWriting::problems() and its sentence put under its own key
    public function test_an_unsound_chain_budget_is_said_under_its_own_key(): void
    {
        $this->scheduled($this->times());
        $before = $this->stored();

        $this->save(['fences' => ['chain_budget' => 0], 'stamp' => $this->stamp()])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'The fences have problems.', 'problems' => ['chain_budget' => ['settings.chain_budget must be a number above 0']]]);

        $this->assertSame($before, $this->stored());
    }

    // Fails without: the stored chain budget kept in FenceWriting::save() where the body has no such key
    public function test_a_save_whose_body_leaves_the_chain_budget_out_keeps_it(): void
    {
        $this->scheduled($this->times(), ['time_limit' => 30, 'chain_budget' => 0.5]);

        $this->save(['fences' => ['refused' => ['rate' => 'Slow down.']], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSameStored(['chain_budget' => 0.5, 'schedules' => $this->times(), 'refused' => ['rate' => 'Slow down.']], $this->stored());
    }

    // Fails without: the null taken out before the check in FenceWriting::problems(), and written by neither loop of save()
    public function test_a_null_in_the_body_takes_the_chain_budget_away(): void
    {
        $this->scheduled($this->times(), ['chain_budget' => 0.5]);

        $this->save(['fences' => ['chain_budget' => null], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSameStored(['schedules' => $this->times()], $this->stored());
        $this->assertSame(['chain_budget'], $this->lastChangeKeys());

        // With none stored, a null is not written either.
        $this->save(['fences' => ['chain_budget' => null], 'stamp' => $this->stamp()])->assertOk();
        $this->assertSameStored(['schedules' => $this->times()], $this->stored());
    }

    // Fails without: `chain_budget` among the keys FenceWriting::stamp() hashes
    public function test_a_stamp_read_before_the_chain_budget_was_set_is_stale(): void
    {
        $this->scheduled($this->times(), ['time_limit' => 30]);
        $stamp = $this->stamp();
        $this->flow->update(['settings' => ['time_limit' => 30, 'chain_budget' => 0.5, 'schedules' => $this->times()]]);

        $this->save(['fences' => ['time_limit' => 30], 'stamp' => $stamp])->assertStatus(409)->assertExactJson(['message' => FenceWriting::STALE]);
    }

    // Fails without: `chain_budget` in FenceWriting::KEYS, through which keep() reads what came back
    public function test_a_chain_budget_that_came_back_retyped_is_no_change(): void
    {
        $this->scheduled($this->times());
        $this->holdRaw('{"chain_budget":1.0}');
        $changes = $this->flow->settingsChanges()->count();

        $this->save(['fences' => ['chain_budget' => 1], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame('{"chain_budget":1.0}', str_replace(' ', '', $this->rawText()));
        $this->assertSame($changes, $this->flow->settingsChanges()->count());
    }

    // Fails without: `chain_budget` as a known key of Settings, which the model's check asks at a save of the times
    public function test_a_save_of_the_times_keeps_the_chain_budget(): void
    {
        $this->scheduled($this->times(), ['chain_budget' => 0.5]);

        $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [$this->entry(on: false)], 'stamp' => TriggerResource::stamp(Flow::bySlug('decide'))])->assertOk();

        $this->assertSame(0.5, $this->stored()['chain_budget']);
    }

    // Fails without: a stored null chain budget dropped by a save that leaves the key out
    public function test_a_null_chain_budget_stored_past_the_check_does_not_block_a_save(): void
    {
        $this->scheduled($this->times(), []);
        $this->holdRaw('{"time_limit":30,"chain_budget":null}');

        $this->save(['fences' => ['time_limit' => 40], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame(['time_limit' => 40], $this->stored());
    }

    public function test_an_unknown_flow_is_404(): void
    {
        $this->scheduled($this->times());

        $this->save(['fences' => [], 'stamp' => $this->stamp()], 'nothing-here')->assertNotFound();
    }

    // Fails without: the flow looked for before the body is read (FencesController)
    public function test_an_unknown_flow_with_a_body_that_is_not_json_is_a_404(): void
    {
        $this->call('PUT', '/plexus/api/flows/nothing-here/fences', [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'text/plain'], 'x=1')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }
}
