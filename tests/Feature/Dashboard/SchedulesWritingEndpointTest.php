<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Dashboard\ScheduleWriting;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The times of a flow, saved together from the stamp the page read; no other setting and no other row moves. */
class SchedulesWritingEndpointTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;

    private const STALE = 'The times of this flow have been changed since the page read them: read them again.';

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
    }

    private function save(array $body, string $slug = 'decide'): TestResponse
    {
        return $this->putJson("/plexus/api/flows/{$slug}/schedules", $body);
    }

    private function raw(string $body, string $slug = 'decide', array $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json']): TestResponse
    {
        return $this->call('PUT', "/plexus/api/flows/{$slug}/schedules", [], [], [], $server, $body);
    }

    private function stamp(): string
    {
        return $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger.stamp');
    }

    private function stored(): string
    {
        return (string) DB::table('plexus_flows')->where('slug', 'decide')->value('settings');
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table but the named, in primary key order */
    private function rowsBut(string ...$but): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_') && ! in_array($name, $but, true))->sort()->values();
        $this->assertNotEmpty($tables);

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    /** The console replaces the flow's settings from a file, as an operator does. */
    private function console(array $settings): void
    {
        $path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($path, json_encode($settings));
        $this->assertSame(0, Artisan::call('plexus:settings', ['flow' => 'decide', 'file' => $path]));
        unlink($path);
    }

    public function test_a_save_changes_the_times_and_no_other_byte_of_the_settings(): void
    {
        $settings = [
            'limits' => [['name' => 'per-caller', 'max' => 5, 'per_hours' => 1, 'by' => 'caller']],
            'budget' => ['day' => 5.0, 'month' => 50, 'usd_rate' => 0.92, 'currency' => 'EUR'],
            'breaker' => ['failures' => 3, 'window_minutes' => 10, 'rest_minutes' => 30],
            'time_limit' => 120,
            'schedules' => [$this->entry('monday-morning', '0 8 * * 1')],
            'refused' => ['budget' => 'Šiandien – daugiau ne / ačiū'],
        ];
        $this->scheduled($settings['schedules']);
        $this->flow->update(['settings' => $settings]);
        $before = $this->rowsBut('plexus_flows', 'plexus_settings_changes');
        $changes = $this->flow->settingsChanges()->count();
        $stamp = $this->getJson('/plexus/api/flows/decide')->json('trigger.stamp');
        $list = [['name' => 'monday-morning', 'cron' => '0 8 * * 1', 'timezone' => 'Europe/Vilnius', 'input' => ['text' => 'Hello'], 'on' => false], $this->entry('month-end', '0 7 1 * *')];

        $answer = $this->save(['schedules' => $list, 'stamp' => $stamp])->assertOk();

        $raw = DB::table('plexus_flows')->where('slug', 'decide')->value('settings');
        $this->assertSameStored(json_encode(array_replace($settings, ['schedules' => $list]), JSON_PRESERVE_ZERO_FRACTION), $raw, 'Only the times are another text; every other key is the bytes it was, in its place, the 5.0 with its fraction.');
        $this->assertSame($before, $this->rowsBut('plexus_flows', 'plexus_settings_changes'), 'No other table is written.');
        // But the settings' history, with one row: the times' change.
        $this->assertSame($changes + 1, $this->flow->settingsChanges()->count());
        $change = $this->flow->settingsChanges()->first();
        // As decoded, and the history keeps the 5.0 as the row does.
        $this->assertSameStored([$settings, array_replace($settings, ['schedules' => $list])], [$change->before, $change->after]);
        $this->assertMatchesRegularExpression('/"day":\s*5\.0\b/', (string) DB::table('plexus_settings_changes')->where('id', $change->id)->value('after'));
        $this->assertSame(['saved' => true, 'stamp' => $this->getJson('/plexus/api/flows/decide')->json('trigger.stamp')], $answer->json());
        $this->assertNotSame($stamp, $answer->json('stamp'));
    }

    public function test_a_save_writes_the_settings_and_the_updated_at_of_its_flow_and_no_other_column_or_flow(): void
    {
        $this->scheduled([$this->entry('other-time')], slug: 'other');
        $this->scheduled([$this->entry('monday-morning')]);
        $this->travelTo(now()->addMinutes(5));
        $before = DB::table('plexus_flows')->orderBy('id')->get()->keyBy('slug')->map(fn ($row) => (array) $row)->all();

        $this->save(['schedules' => [$this->entry('monday-morning', on: false)], 'stamp' => $this->stamp()])->assertOk();

        $after = DB::table('plexus_flows')->orderBy('id')->get()->keyBy('slug')->map(fn ($row) => (array) $row)->all();
        $this->assertSame($before['other'], $after['other'], 'Another flow is as it was.');
        $changed = array_keys(array_filter($after['decide'], fn ($value, $column) => $value !== $before['decide'][$column], ARRAY_FILTER_USE_BOTH));
        $this->assertEqualsCanonicalizing(['settings', 'updated_at'], $changed);
    }

    public function test_a_list_read_before_another_save_is_refused_and_nothing_is_written(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $stamp = $this->stamp();
        $this->console(['schedules' => [$this->entry('from-the-console')]]);
        $console = $this->stored();
        $before = $this->rowsBut('plexus_flows');

        $this->save(['schedules' => [$this->entry('from-the-page')], 'stamp' => $stamp])
            ->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame($console, $this->stored(), 'The console\'s text stands.');
        $this->assertSame($before, $this->rowsBut('plexus_flows'));

        // Two saves from one stamp, in turn: the second is stale.
        $stamp = $this->stamp();
        $this->save(['schedules' => [$this->entry('first')], 'stamp' => $stamp])->assertOk();
        $first = $this->stored();
        $this->save(['schedules' => [$this->entry('second')], 'stamp' => $stamp])->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        $this->assertSame($first, $this->stored());
    }

    public function test_a_change_to_another_setting_does_not_make_the_times_stale(): void
    {
        $times = [$this->entry('monday-morning')];
        $this->scheduled($times, ['budget' => ['day' => 5, 'month' => 50, 'usd_rate' => 1, 'currency' => 'USD']]);
        $stamp = $this->stamp();
        $this->travelTo(now()->addMinutes(5));
        $this->console(['budget' => ['day' => 9, 'month' => 90, 'usd_rate' => 1, 'currency' => 'USD'], 'schedules' => $times]);
        $this->flow->fresh()->update(['active_version_id' => $this->version->getKey()]);

        $list = [$this->entry('monday-morning', on: false)];
        $this->save(['schedules' => $list, 'stamp' => $stamp])->assertOk();

        $this->assertSameStored(
            json_encode(['budget' => ['day' => 9, 'month' => 90, 'usd_rate' => 1, 'currency' => 'USD'], 'schedules' => $list]),
            $this->stored(),
            'The budget is the console\'s, not the one the page read.',
        );
    }

    /** The row is read again inside the transaction: a flow read before the console wrote its budget does not write the old one back. */
    public function test_a_save_from_a_flow_read_before_another_setting_changed_keeps_the_new_setting(): void
    {
        $times = [$this->entry('monday-morning')];
        $this->scheduled($times, ['budget' => ['day' => 5, 'month' => 50, 'usd_rate' => 1, 'currency' => 'USD']]);
        $stale = Flow::bySlug('decide');
        $this->assertSame(5, $stale->settings['budget']['day']);

        $this->console(['budget' => ['day' => 9, 'month' => 90, 'usd_rate' => 1, 'currency' => 'USD'], 'schedules' => $times]);

        $list = [$this->entry('monday-morning', on: false)];
        [$status] = app(ScheduleWriting::class)->save($stale, $list, TriggerResource::stamp($stale));

        $this->assertSame(200, $status);
        $this->assertSameStored(
            json_encode(['budget' => ['day' => 9, 'month' => 90, 'usd_rate' => 1, 'currency' => 'USD'], 'schedules' => $list]),
            $this->stored(),
            'The budget is the console\'s, not the one the flow was read with.',
        );
    }

    public function test_a_save_the_check_refuses_names_each_fault(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $before = [$this->stored(), $this->rowsBut('plexus_flows')];
        $stamp = $this->stamp();
        $list = [
            $this->entry('monday-morning'),
            ['name' => 'bad-time', 'cron' => '0 8 * *', 'timezone' => 'Mars/Olympus', 'input' => [], 'on' => true],
            ['name' => 'Monday-Morning', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => [], 'on' => true, 'when' => 'monday'],
        ];

        $answer = $this->save(['schedules' => $list, 'stamp' => $stamp])->assertStatus(422);

        $this->assertSame('The times have problems.', $answer->json('message'));
        $this->assertSame(
            '{"1":{"cron":["settings.schedules.1.cron must be five fields with one space between them, at most 100 characters"],"timezone":["settings.schedules.1.timezone must be a timezone identifier, as Europe\/Vilnius or UTC"]},"2":{"when":["settings.schedules.2.when is not a known key"],"name":["settings.schedules.2.name is already the name of settings.schedules.0, whatever the case of its letters"]}}',
            json_encode(json_decode($answer->getContent())->problems),
        );

        $fifty = $this->save(['schedules' => array_map(fn (int $n) => $this->entry("n{$n}"), range(1, 51)), 'stamp' => $stamp])->assertStatus(422);
        $this->assertSame(['schedules' => ['settings.schedules must hold at most 50 entries']], $fifty->json('problems'));

        $missing = $this->save(['stamp' => $stamp])->assertStatus(422);
        $this->assertSame(['schedules' => ['settings.schedules must be a list']], $missing->json('problems'));

        $seven = $this->save(['schedules' => [7], 'stamp' => $stamp])->assertStatus(422);
        $this->assertSame(['0' => ['entry' => ['settings.schedules.0 must be an object']]], $seven->json('problems'));
        $this->assertStringStartsWith('{"0":{', json_encode(json_decode($seven->getContent())->problems), 'Even the place 0 alone is an object.');

        $this->assertSame($before, [$this->stored(), $this->rowsBut('plexus_flows')], 'Nothing is written.');
    }

    // Fails without: each fault of a save under its time and field, an unknown key taken whole whatever it holds
    public function test_faults_of_several_times_and_keys_that_read_like_a_sentence_are_each_under_their_place(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);

        $answer = $this->save(['schedules' => [
            'text',
            ['a.b' => 1, 'a b' => 1, '' => 1, '7' => 1, 'cron must' => 1, 'x is not a known key' => 1, 'name' => 'no name', 'cron' => '0 8 * *', 'timezone' => 'Mars', 'input' => [1], 'on' => 'yes'],
            $this->entry('sound'),
            ['name' => 'SOUND'] + $this->entry(),
        ], 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame('{"message":"The times have problems.","problems":{'
            .'"0":{"entry":["settings.schedules.0 must be an object"]},'
            .'"1":{"a.b":["settings.schedules.1.a.b is not a known key"],'
            .'"a b":["settings.schedules.1.a b is not a known key"],'
            .'"":["settings.schedules.1. is not a known key"],'
            .'"7":["settings.schedules.1.7 is not a known key"],'
            .'"cron must":["settings.schedules.1.cron must is not a known key"],'
            .'"x is not a known key":["settings.schedules.1.x is not a known key is not a known key"],'
            .'"name":["settings.schedules.1.name must be 1 to 64 letters, digits, - or _"],'
            .'"cron":["settings.schedules.1.cron must be five fields with one space between them, at most 100 characters"],'
            .'"timezone":["settings.schedules.1.timezone must be a timezone identifier, as Europe\/Vilnius or UTC"],'
            .'"input":["settings.schedules.1.input must be an object"],'
            .'"on":["settings.schedules.1.on must be true or false"]},'
            .'"3":{"name":["settings.schedules.3.name is already the name of settings.schedules.2, whatever the case of its letters"]}}}', $answer->getContent());
    }

    // Fails without: an off time checked as one that is on in ScheduleWriting::problems(); the model takes it as it is
    public function test_a_time_typed_off_that_cannot_be_read_is_refused_as_one_that_is_on(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $before = $this->stored();
        $typed = $this->entry('month-end', '61 * * * *', 'Mars/Olympus', on: false);

        foreach ([$this->stamp(), 'abc'] as $stamp) {
            $answer = $this->save(['schedules' => [$this->entry('monday-morning'), $typed], 'stamp' => $stamp])->assertStatus(422);

            $this->assertSame([
                'cron' => ['settings.schedules.1.cron is not a cron expression the cron library accepts'],
                'timezone' => ['settings.schedules.1.timezone must be a timezone identifier, as Europe/Vilnius or UTC'],
            ], $answer->json('problems.1'));
        }
        $this->assertSame($before, $this->stored());
    }

    public function test_a_stamp_that_is_no_stamp_is_named_beside_the_lists_problems_and_the_row_is_not_read_for_update(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $before = $this->stored();
        $good = [$this->entry('monday-morning', on: false)];
        $bad = [['name' => 'x', 'cron' => 'nope', 'timezone' => 'UTC', 'input' => [], 'on' => true]];

        $transactions = 0;
        $statements = [];
        Event::listen(TransactionBeginning::class, function () use (&$transactions) {
            $transactions++;
        });
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = $query->sql;
        });

        foreach ([null, 12, 'abc', strtoupper($this->stamp())] as $stamp) {
            $body = ['schedules' => $good] + ($stamp === null ? [] : ['stamp' => $stamp]);

            $answer = $this->save($body)->assertStatus(422);

            $this->assertSame(['stamp' => ['stamp must be the stamp the page read']], $answer->json('problems'));
            $this->assertSame($before, $this->stored());
        }

        $both = $this->save(['schedules' => $bad, 'stamp' => 'abc'])->assertStatus(422);
        $this->assertSame(['0', 'stamp'], array_map('strval', array_keys($both->json('problems'))));
        $this->assertSame(['cron' => ['settings.schedules.0.cron must be five fields with one space between them, at most 100 characters']], $both->json('problems.0'));
        $this->assertSame($before, $this->stored());

        $this->assertSame(0, $transactions, 'No transaction began, so no row was read for update.');
        $this->assertSame([], array_values(array_filter($statements, fn (string $sql) => str_contains($sql, 'for update'))));
    }

    public function test_a_fault_of_another_setting_stored_past_the_check_refuses_the_save_with_its_sentences(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $past = '{"budget":{"day":"lots"},"schedules":'.json_encode([$this->entry('monday-morning')]).'}';
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $past]);

        $answer = $this->save(['schedules' => [$this->entry('monday-morning', on: false)], 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame("The flow's other settings have problems, so no time can be saved: set them right with php artisan plexus:settings.", $answer->json('message'));
        $this->assertContains('settings.budget.day must be a number above 0', $answer->json('problems.settings'));
        $this->assertSameStored($past, $this->stored(), 'Nothing is written.');
    }

    public function test_the_times_and_tokens_of_a_flow_started_by_a_chat_are_written_as_those_of_an_awake_flow(): void
    {
        $this->scheduled([$this->entry('monday-morning')], trigger: 'trigger.chat');
        $asleep = $this->getJson('/plexus/api/flows/decide')->assertOk();
        $this->assertSame('trigger.chat', $asleep->json('trigger.kind'));
        $this->assertCount(1, $asleep->json('trigger.asleep'));

        $off = $this->entry('monday-morning', on: false);
        $this->save(['schedules' => [$off], 'stamp' => $asleep->json('trigger.stamp')])->assertOk()->assertJson(['saved' => true]);
        $this->assertSameStored(json_encode(['schedules' => [$off]]), $this->stored());

        config(['plexus.hooks.path' => null]);
        $this->postJson('/plexus/api/flows/decide/hook-tokens', ['name' => 'crm'])->assertCreated();
        $id = HookToken::query()->sole()->getKey();
        $this->deleteJson("/plexus/api/flows/decide/hook-tokens/{$id}")->assertOk()->assertExactJson(['deleted' => true]);
        $this->assertSame(0, HookToken::query()->count());
    }

    public function test_an_empty_list_is_stored_as_a_list_and_a_flow_without_times_gains_them_last(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $this->save(['schedules' => [], 'stamp' => $this->stamp()])->assertOk();
        $this->assertSameStored('{"schedules":[]}', $this->stored());
        $read = $this->getJson('/plexus/api/flows/decide')->assertOk();
        $this->assertSame([], $read->json('trigger.schedules'));

        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => '{"time_limit":120}']);
        $this->save(['schedules' => [$this->entry('monday-morning')], 'stamp' => $this->stamp()])->assertOk();
        $this->assertSameStored(json_encode(['time_limit' => 120, 'schedules' => [$this->entry('monday-morning')]]), $this->stored());
    }

    public function test_the_tick_reads_what_was_saved(): void
    {
        Queue::fake();
        $this->scheduled([$this->entry('monday-morning', on: false)]);
        $this->assertSame([0, ['No schedule was due.']], $this->tick('2026-12-07 06:00:30'));

        $this->save(['schedules' => [$this->entry('monday-morning')], 'stamp' => $this->stamp()])->assertOk();

        $this->tick('2026-12-07 06:00:30');
        $this->assertSame(1, Run::count(), 'A run was asked for.');
        $this->assertSame('schedule:monday-morning', Run::sole()->caller);
        Queue::assertPushed(RunQueued::class, 1);
    }

    public function test_the_body_is_checked_before_anything_is_asked_of_the_row(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $before = $this->stored();
        $ok = json_encode(['schedules' => [$this->entry('monday-morning', on: false)], 'stamp' => $this->stamp()]);

        $this->raw($ok, 'nope')->assertStatus(404);
        $this->raw($ok, 'DECIDE')->assertStatus(404);
        $this->raw($ok, 'decide', ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'])->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
        $this->raw(str_repeat(' ', 262145).$ok)->assertStatus(413)->assertExactJson(['message' => 'The body is larger than 262144 bytes.']);
        $this->raw('{"a":'.str_repeat('[', 40).str_repeat(']', 40).'}')->assertStatus(422)->assertExactJson(['message' => 'The body may nest at most 32 levels deep.']);
        $this->raw('[1, 2]')->assertStatus(422)->assertExactJson(['message' => 'The body must be a JSON object.']);
        $this->raw('{"schedules": [], "stamp": 1e999}')->assertStatus(422)->assertExactJson(['message' => 'A number in the body is not finite.']);

        $this->assertSame($before, $this->stored());
    }

    public function test_a_body_of_the_biggest_size_is_read(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $list = array_map(fn (int $n) => $this->entry("n{$n}", input: ['text' => str_repeat('x', 4000)]), range(1, 50));
        $body = json_encode(['schedules' => $list, 'stamp' => $this->stamp()]);
        $this->assertLessThan(262144, strlen($body));

        $this->raw($body)->assertOk();
    }

    /**
     * The times stored for the tests of what a save keeps: one to change, one whose input holds a whole number above
     * 2^53 and integer-like keys after a text key, and the site's `morning`, whose input is stored as `[]` (see
     * siteRow()), the only value the settings cast alters. The first test asserts the stored bytes before any save.
     *
     * @return list<array<string, mixed>>
     */
    private function keptTimes(): array
    {
        return [
            $this->entry('monday-morning'),
            $this->entry('account', '0 9 * * *', input: ['n' => 12345678901234567, 'b' => 1, '2' => 2, 'text' => 'Hi']),
            ['name' => 'morning', 'cron' => '0 7 * * *', 'timezone' => 'Europe/Vilnius', 'input' => [], 'on' => true],
        ];
    }

    /** The row as the site holds it, written past the model: the times as given, `morning`'s empty input stored `[]`. */
    private function siteRow(array $times, array $settings = []): void
    {
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => json_encode($settings + ['schedules' => $times])]);
    }

    /**
     * The list as the browser sends it back after reading $this->keptTimes() and switching off `monday-morning`: in the
     * five keys' order of `entriesOf()`, the big number rounded by JSON.parse, the integer-like key put first by
     * JavaScript, and the empty input written as `{}`. Written as text, since PHP's own encoder would keep both.
     */
    private const SENT_BACK = '['
        .'{"name":"monday-morning","cron":"0 8 * * 1","timezone":"Europe/Vilnius","input":{"text":"Summarise last week."},"on":false},'
        .'{"name":"account","cron":"0 9 * * *","timezone":"Europe/Vilnius","input":{"2":2,"n":12345678901234568,"b":1,"text":"Hi"},"on":true},'
        .'{"name":"morning","cron":"0 7 * * *","timezone":"Europe/Vilnius","input":{},"on":true}'
        .']';

    // Fails without the keeping in ScheduleWriting::save: `account` is stored with 12345678901234568 and its "2" first.
    public function test_a_time_sent_back_as_the_page_read_it_is_stored_byte_for_byte_when_another_is_changed(): void
    {
        $times = $this->keptTimes();
        $this->scheduled($times, ['time_limit' => 120]);
        $this->siteRow($times, ['time_limit' => 120]);
        $this->assertSameStored(json_encode(['time_limit' => 120, 'schedules' => $times]), $this->stored(), 'The row holds these values as they are.');
        $this->assertMatchesRegularExpression('/"input":\s*\[\]/', $this->stored(), 'The site\'s empty input is stored as a list.');

        // What the page was given for them: the number whole, `morning`'s input `{}`.
        $read = json_decode($this->getJson('/plexus/api/flows/decide')->assertOk()->getContent());
        $this->assertSame(12345678901234567, $read->trigger->schedules[1]->input->n);
        $this->assertEquals(new \stdClass, $read->trigger->schedules[2]->input);

        $this->raw('{"schedules":'.self::SENT_BACK.',"stamp":"'.$this->stamp().'"}')->assertOk();

        $times[0]['on'] = false;
        $healed = json_encode(['time_limit' => 120, 'schedules' => $times]);
        $this->assertSameStored(str_replace('"input":[]', '"input":{}', $healed), $this->stored());
        $this->assertMatchesRegularExpression('/"n":\s*12345678901234567\b/', $this->stored());
        $this->assertDoesNotMatchRegularExpression('/"input":\s*\[\]/', $this->stored(), 'The save heals the site\'s `morning` input `[]` to `{}`.');
    }

    public function test_the_save_itself_keeps_a_time_sent_back_as_read_and_still_refuses_a_stale_stamp(): void
    {
        $times = $this->keptTimes();
        $this->scheduled($times);
        $this->siteRow($times);
        $sent = json_decode(self::SENT_BACK, true);
        $stamp = TriggerResource::stamp($this->flow);

        [$status] = app(ScheduleWriting::class)->save($this->flow, $sent, $stamp);

        $this->assertSame(200, $status);
        $times[0]['on'] = false;
        $this->assertSameStored(str_replace('"input":[]', '"input":{}', json_encode(['schedules' => $times])), $this->stored());
        $this->assertMatchesRegularExpression('/"input":\s*\{\}/', $this->stored(), 'The save heals the site\'s `morning` input `[]` to `{}`.');
        $this->assertDoesNotMatchRegularExpression('/"input":\s*\[\]/', $this->stored());

        // The stamp the page read before that save is stale now, whatever the list: nothing is written.
        $before = [$this->stored(), $this->rowsBut('plexus_flows')];
        $this->assertSame([409, ['message' => self::STALE]], app(ScheduleWriting::class)->save($this->flow->fresh(), $sent, $stamp));
        $this->assertSame($before, [$this->stored(), $this->rowsBut('plexus_flows')]);
    }

    public function test_a_time_sent_changed_is_stored_as_sent(): void
    {
        $times = $this->keptTimes();
        $this->scheduled($times);
        // `account` sent with another number, its keys in the browser's order; `morning` with a text that reads as a number.
        $sent = '['
            .'{"name":"monday-morning","cron":"0 8 * * 1","timezone":"Europe/Vilnius","input":{"text":"Summarise last week."},"on":true},'
            .'{"name":"account","cron":"0 9 * * *","timezone":"Europe/Vilnius","input":{"2":2,"n":12345678901234570,"b":1,"text":"Hi"},"on":true},'
            .'{"name":"morning","cron":"0 7 * * *","timezone":"Europe/Vilnius","input":{"n":"1"},"on":true}'
            .']';

        $this->raw('{"schedules":'.$sent.',"stamp":"'.$this->stamp().'"}')->assertOk();

        $this->assertSameStored(json_encode(['schedules' => json_decode($sent, true)]), $this->stored());

        // A number sent where the stored input held its text is a change too, and so is the other way round.
        $this->flow->fresh()->update(['settings' => ['schedules' => [$this->entry('a', input: ['n' => '1']), $this->entry('b', input: ['n' => 1])]]]);
        $list = [$this->entry('a', input: ['n' => 1]), $this->entry('b', input: ['n' => '1'])];
        $this->save(['schedules' => $list, 'stamp' => $this->stamp()])->assertOk();
        $this->assertSameStored(json_encode(['schedules' => $list]), $this->stored());
    }

    public function test_a_time_stored_as_no_object_refuses_the_save_and_nothing_is_written(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $past = '{"schedules":['.json_encode($this->entry('monday-morning')).',"x"]}';
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $past]);
        $before = [$this->stored(), $this->rowsBut('plexus_flows')];
        $list = [$this->entry('monday-morning', on: false)];

        $this->save(['schedules' => $list, 'stamp' => $this->stamp()])->assertStatus(422)->assertExactJson([
            'message' => 'A time of this flow is stored as something other than an object, so no time can be saved here: set them right with php artisan plexus:settings.',
        ]);
        $this->assertSame($before, [$this->stored(), $this->rowsBut('plexus_flows')], 'Nothing is written, not even the history.');

        $flow = Flow::bySlug('decide');
        $this->assertSame(422, app(ScheduleWriting::class)->save($flow, $list, TriggerResource::stamp($flow))[0]);
        $this->assertSame($before, [$this->stored(), $this->rowsBut('plexus_flows')]);
    }

    // Fails if keep() hands on what was sent: the unknown key is dropped unseen and the save is 200.
    public function test_a_time_stored_with_a_fault_past_the_check_is_kept_so_the_check_refuses_the_save_until_it_is_edited_or_deleted(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $past = json_encode(['schedules' => [$this->entry('monday-morning'), $this->entry('month-end', '0 7 1 * *') + ['when' => 'x']]]);
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $past]);
        $before = [$this->stored(), $this->rowsBut('plexus_flows')];

        // The page was given `month-end` in its five keys, and sends it back so while switching `monday-morning` off.
        $read = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger.schedules.1');
        $this->assertSame(['name' => 'month-end', 'cron' => '0 7 1 * *', 'timezone' => 'Europe/Vilnius', 'on' => true, 'input' => ['text' => 'Summarise last week.']], array_intersect_key($read, array_flip(['name', 'cron', 'timezone', 'input', 'on'])));
        $switched = [$this->entry('monday-morning', on: false), $this->entry('month-end', '0 7 1 * *')];

        $answer = $this->save(['schedules' => $switched, 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame('The times have problems.', $answer->json('message'));
        $this->assertSame('{"1":{"when":["settings.schedules.1.when is not a known key"]}}', json_encode(json_decode($answer->getContent())->problems));
        $this->assertSame($before, [$this->stored(), $this->rowsBut('plexus_flows')], 'Nothing is written, not even the history.');

        // Edited in the form, it is another entry: stored as sent, and the fault is gone.
        $edited = [$this->entry('monday-morning', on: false), $this->entry('month-end', '0 6 1 * *')];
        $this->save(['schedules' => $edited, 'stamp' => $this->stamp()])->assertOk();
        $this->assertSameStored(json_encode(['schedules' => $edited]), $this->stored());

        // Deleted, it is gone with its fault.
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $past]);
        $this->save(['schedules' => [$this->entry('monday-morning', on: false)], 'stamp' => $this->stamp()])->assertOk();
        $this->assertSameStored(json_encode(['schedules' => [$this->entry('monday-morning', on: false)]]), $this->stored());
    }

    /**
     * Two names that differ only by case cannot be stored through the check; written past it, the check refuses any save
     * that keeps both. A save that renames one keeps the other as stored and the renamed one as sent. Fails if keep()
     * hands on what was sent: `Account` is stored with 12345678901234568 and its "2" first.
     */
    public function test_of_two_times_whose_names_differ_only_by_case_a_save_keeps_the_one_not_changed_byte_for_byte(): void
    {
        $this->scheduled([$this->entry('monday-morning')]);
        $upper = $this->entry('Account', '0 9 * * *', input: ['n' => 12345678901234567, 'b' => 1, '2' => 2]);
        $lower = $this->entry('account', '0 10 * * *', input: ['n' => 12345678901234567, 'b' => 1, '2' => 2]);
        $past = json_encode(['schedules' => [$upper, $lower]]);
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $past]);
        $before = [$this->stored(), $this->rowsBut('plexus_flows')];
        $this->assertSameStored($past, $this->stored(), 'Stored as written: these values are none the cast alters.');

        // As the browser sends them back: the number rounded, "2" first. `account` changed, still named so.
        $upperSent = '{"name":"Account","cron":"0 9 * * *","timezone":"Europe/Vilnius","input":{"2":2,"n":12345678901234568,"b":1},"on":true}';
        $both = $this->raw('{"schedules":['.$upperSent.',{"name":"account","cron":"0 11 * * *","timezone":"Europe/Vilnius","input":{"2":2,"n":12345678901234568,"b":1},"on":true}],"stamp":"'.$this->stamp().'"}')
            ->assertStatus(422);
        $this->assertSame('The times have problems.', $both->json('message'));
        $this->assertSame(['1' => ['name' => ['settings.schedules.1.name is already the name of settings.schedules.0, whatever the case of its letters']]], $both->json('problems'));
        $this->assertSame($before, [$this->stored(), $this->rowsBut('plexus_flows')], 'Nothing is written.');

        // Renamed, the changed one is stored as sent, and `Account` as it was stored.
        $renamed = '{"name":"account-late","cron":"0 11 * * *","timezone":"Europe/Vilnius","input":{"2":2,"n":12345678901234568,"b":1},"on":true}';
        $this->raw('{"schedules":['.$upperSent.','.$renamed.'],"stamp":"'.$this->stamp().'"}')->assertOk();

        $this->assertSameStored(json_encode(['schedules' => [$upper, json_decode($renamed, true)]]), $this->stored());
        $this->assertMatchesRegularExpression('/"name":\s*"Account".*"n":\s*12345678901234567\b/', $this->stored());
    }

    /** The times as a write past every check leaves them. */
    private function storedPast(array ...$times): void
    {
        $this->scheduled([]);
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => json_encode(['schedules' => $times])]);
    }

    // Fails without: the stored time found with `on` turned in ScheduleWriting::keep(); a switch-off is refused as typed
    public function test_a_stored_time_that_cannot_be_read_is_switched_off_when_nothing_else_of_it_is_changed(): void
    {
        $input = '{"2":2,"n":12345678901234568,"b":1}';
        foreach ([['61 * * * *', 'Europe/Vilnius'], ['0 8 * * 1', 'Mars/Olympus'], ['0 8 * * 1', "Europe/Vilnius\0x"], ['', '']] as [$cron, $zone]) {
            $far = $this->entry('far', $cron, $zone, ['n' => 12345678901234567, 'b' => 1, '2' => 2]);
            $this->storedPast($this->entry(), $far);
            $sent = substr(json_encode(['on' => false, 'input' => 0] + $far), 0, -1);
            $sent = str_replace('"input":0', '"input":'.$input, $sent).'}';

            $this->raw('{"schedules":['.json_encode($this->entry()).','.$sent.'],"stamp":"'.$this->stamp().'"}')->assertOk();

            $stored = $this->flow->fresh()->settings['schedules'][1];
            $this->assertSame([$cron, $zone, false], [$stored['cron'], $stored['timezone'], $stored['on']]);
        }
    }

    // Fails without: the stored input put back in ScheduleWriting::keep(); the browser's rounding would be stored with the switch
    public function test_a_time_switched_off_keeps_its_input_as_it_is_stored(): void
    {
        foreach (['Europe/Vilnius', 'Mars/Olympus'] as $zone) {
            $this->storedPast($this->entry('monday', timezone: $zone, input: ['n' => 0]));
            $stored = preg_replace('/"n":\s*0/', '"f":1.0,"n":12345678901234567', $this->stored());
            $this->assertNotSame($stored, $this->stored());
            DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $stored]);

            $sent = '{"name":"monday","cron":"0 8 * * 1","timezone":"'.$zone.'","input":{"n":12345678901234568,"f":1},"on":false}';
            $this->raw('{"schedules":['.$sent.'],"stamp":"'.$this->stamp().'"}')->assertOk();

            $this->assertSame(['f' => 1.0, 'n' => 12345678901234567], $this->flow->fresh()->settings['schedules'][0]['input'], $zone);
            $this->assertFalse($this->flow->fresh()->settings['schedules'][0]['on']);
        }
    }

    // Fails without: the rest of the time compared, its input too; a time changed in the form would be stored unreadable
    public function test_a_stored_time_that_cannot_be_read_is_not_switched_off_with_anything_else_changed(): void
    {
        $far = $this->entry('far', timezone: 'Mars/Olympus');
        $this->storedPast($far);
        $before = $this->stored();
        $zone = ['settings.schedules.0.timezone must be a timezone identifier, as Europe/Vilnius or UTC'];

        foreach ([['name' => 'near'], ['cron' => '0 9 * * 1'], ['timezone' => 'Mars/Elysium'], ['input' => ['text' => 'x']], ['note' => 'x']] as $change) {
            $answer = $this->save(['schedules' => [['on' => false] + $change + $far], 'stamp' => $this->stamp()])->assertStatus(422);
            $this->assertSame($zone, $answer->json('problems.0.timezone'), json_encode($change));
        }
        $this->save(['schedules' => [['on' => false, 'cron' => '61 * * * *'] + $far], 'stamp' => $this->stamp()])->assertStatus(422)
            ->assertJsonPath('problems.0.cron', ['settings.schedules.0.cron is not a cron expression the cron library accepts']);
        $this->assertSame($before, $this->stored());

        $this->save(['schedules' => [['on' => false, 'timezone' => 'UTC'] + $far], 'stamp' => $this->stamp()])->assertOk();
    }

    // Fails without: a time that is on asked to be readable; off and on again, it would be stored so that every tick fails
    public function test_a_time_that_cannot_be_read_is_not_switched_on_and_stays_off(): void
    {
        $far = $this->entry('far', timezone: 'Mars/Olympus');
        $this->storedPast($far);
        $this->save(['schedules' => [['on' => false] + $far], 'stamp' => $this->stamp()])->assertOk();
        $off = $this->stored();

        $answer = $this->save(['schedules' => [$far], 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame(['timezone' => ['settings.schedules.0.timezone must be a timezone identifier, as Europe/Vilnius or UTC']], $answer->json('problems.0'));
        $this->assertSame($off, $this->stored());
    }

    // Fails without: a stored time sent back as it was left out of what a typed one is asked
    public function test_a_stored_time_that_is_off_and_cannot_be_read_holds_no_other_time(): void
    {
        $far = $this->entry('far', '61 * * * *', 'Mars/Olympus', on: false);
        $this->storedPast($far, $this->entry());

        $times = [$far, $this->entry(cron: '0 9 * * 1'), $this->entry('new')];
        $this->save(['schedules' => $times, 'stamp' => $this->stamp()])->assertOk();
        $this->assertSameStored(json_encode(['schedules' => $times]), $this->stored());

        $this->save(['schedules' => [$this->entry(), $far], 'stamp' => $this->stamp()])->assertOk();
        $this->save(['schedules' => [$far], 'stamp' => $this->stamp()])->assertOk();
    }

    // Fails if a stored time that is on were let through with the one switched off
    public function test_two_times_that_are_on_and_cannot_be_read_hold_each_other(): void
    {
        $far = $this->entry('far', timezone: 'Mars/Olympus');
        $odd = $this->entry('odd', '61 * * * *');
        $this->storedPast($far, $odd);
        $before = $this->stored();

        $answer = $this->save(['schedules' => [['on' => false] + $far, $odd], 'stamp' => $this->stamp()])->assertStatus(422);
        $this->assertSame([1 => ['cron' => ['settings.schedules.1.cron is not a cron expression the cron library accepts']]], $answer->json('problems'));
        $this->assertSame($before, $this->stored());

        $this->save(['schedules' => [['on' => false] + $far, ['on' => false] + $odd], 'stamp' => $this->stamp()])->assertOk();
    }

    // Fails if a stored time is let through unasked: the model would refuse it as a fault of the flow's other settings
    public function test_a_stored_time_longer_than_the_setting_takes_is_refused_by_its_place(): void
    {
        $long = $this->entry('long', timezone: str_repeat('z', 101));
        $this->storedPast($long);

        $answer = $this->save(['schedules' => [['on' => false] + $long], 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame('The times have problems.', $answer->json('message'));
        $this->assertSame(['timezone' => ['settings.schedules.0.timezone must be a UTF-8 string of at most 100 characters']], $answer->json('problems.0'));
    }

    /** The flow `decide` with one time stored, its trigger then given a list of one required whole number, `order`. */
    private function takingOrder(array $entry): void
    {
        $this->scheduled([$entry]);
        $this->withInput($this->flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);
    }

    // Fails without: the check of a time that is new against the newest version's list, in ScheduleWriting::save()
    public function test_a_time_whose_input_does_not_fit_the_newest_list_is_refused_by_its_field_and_nothing_is_stored(): void
    {
        $this->takingOrder($this->entry('morning', input: ['order' => 7]));
        $before = $this->stored();

        $answer = $this->save(['schedules' => [$this->entry('morning', input: ['order' => 7]), $this->entry('evening', input: ['text' => 'Hi'])], 'stamp' => $this->stamp()])->assertStatus(422);

        $this->assertSame(['message' => 'The times have problems.', 'problems' => [1 => ['input.order' => ['order is required']]]], $answer->json());
        $this->assertSame($before, $this->stored());
    }

    // Fails without: the times keep() tells apart as stored, left out of the check; a time whose runs are refused could not be left or switched off
    public function test_a_stored_time_that_no_longer_fits_is_saved_as_it_is_or_switched_off_and_is_refused_when_switched_on(): void
    {
        $morning = $this->entry('morning', input: ['text' => 'Hi']);
        $this->takingOrder($morning);
        $evening = $this->entry('evening', input: ['order' => 7]);

        $this->save(['schedules' => [$morning, $evening], 'stamp' => $this->stamp()])->assertOk()->assertJsonMissingPath('warnings');
        $this->save(['schedules' => [['on' => false] + $morning, $evening], 'stamp' => $this->stamp()])->assertOk();

        $answer = $this->save(['schedules' => [$morning, $evening], 'stamp' => $this->stamp()])->assertStatus(422);
        $this->assertSame([0 => ['input.order' => ['order is required']]], $answer->json('problems'));
        $this->assertFalse(Flow::bySlug('decide')->settings['schedules'][0]['on']);
    }

    // Fails without: the warning of a time that fits the newest version's list and not the active one's
    public function test_a_time_that_fits_the_newest_version_and_not_the_active_one_is_stored_with_a_warning(): void
    {
        $this->takingOrder($this->entry('morning', input: ['order' => 7]));
        $this->withInput($this->flow, [['name' => 'note', 'type' => 'string']]);
        $this->flow->update(['active_version_id' => $this->flow->versions()->where('number', 2)->value('id')]);
        $evening = $this->entry('evening', input: ['text' => 'Hi']);

        $answer = $this->save(['schedules' => [$this->entry('morning', input: ['order' => 7]), $evening], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame([1 => ["Version 2, which runs now, does not take this: order is required. This time's runs are refused until version 3 is activated."]], $answer->json('warnings'));
        $this->assertStringContainsString('"warnings":{"1":[', $answer->getContent());
        $this->assertSameStored($evening, Flow::bySlug('decide')->settings['schedules'][1]);
    }

    // Fails if a flow whose versions name no field had its times checked: any object is saved, as it was
    public function test_a_flow_with_no_list_saves_any_object(): void
    {
        $this->scheduled([]);
        $input = ['anything' => 'goes', 'count' => 3];

        $this->save(['schedules' => [$this->entry('morning', input: $input)], 'stamp' => $this->stamp()])->assertOk()->assertJsonMissingPath('warnings');

        $this->assertSameStored($input, Flow::bySlug('decide')->settings['schedules'][0]['input']);
    }

    // Fails without: each entry's `misfit` in TriggerResource::schedules(), read against the newest version's list
    public function test_the_read_says_where_a_stored_time_no_longer_fits(): void
    {
        $this->takingOrder($this->entry('morning', input: ['text' => 'Hi']));
        $this->flow->update(['settings' => ['schedules' => [$this->entry('morning', input: ['text' => 'Hi']), $this->entry('evening', input: ['order' => 7])]]]);

        $answer = $this->getJson('/plexus/api/flows/decide')->assertOk();

        $this->assertSame([['order' => ['order is required']], []], array_column($answer->json('trigger.schedules'), 'misfit'));
        $this->assertStringContainsString('"misfit":{}', $answer->getContent());
    }

    // Fails without: the active version's list read where the newest version names none, in ScheduleWriting::misfits()
    public function test_a_time_the_active_list_refuses_is_stored_with_a_warning_where_the_newest_version_names_no_list(): void
    {
        $this->takingOrder($this->entry('morning', input: ['order' => 7]));
        $this->withInput($this->flow, []);
        $this->flow->update(['active_version_id' => $this->flow->versions()->where('number', 2)->value('id')]);
        $evening = $this->entry('evening', input: ['text' => 'Hi']);

        $answer = $this->save(['schedules' => [$this->entry('morning', input: ['order' => 7]), $evening], 'stamp' => $this->stamp()])->assertOk();

        $this->assertSame([1 => ["Version 2, which runs now, does not take this: order is required. This time's runs are refused until version 3 is activated."]], $answer->json('warnings'));
        $this->assertSameStored($evening, Flow::bySlug('decide')->settings['schedules'][1]);
    }

    // Fails without: the flow looked for before the body is read (SchedulesController)
    public function test_an_unknown_flow_with_a_body_that_is_not_json_is_a_404(): void
    {
        $this->raw('x=1', 'nothing-here', ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'])->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }
}
