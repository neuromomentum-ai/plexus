<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Queued\NextTimes;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A typed time said in words with its next three times, or what is wrong with it; nothing is written. */
class ScheduleCheckEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const FIVE = 'cron must be five fields with one space between them, at most 100 characters';

    private const ZONE = 'timezone must be a timezone identifier, as Europe/Vilnius or UTC';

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
        $this->travelTo('2026-12-07 06:00:30');
    }

    private function check(array|string $body): TestResponse
    {
        return $this->call('POST', '/plexus/api/schedules/check', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], is_string($body) ? $body : json_encode($body));
    }

    public function test_a_body_over_the_bound_of_the_save_is_refused_with_its_sentence_and_one_at_the_bound_is_read(): void
    {
        $sound = json_encode(['cron' => '0 8 * * 1', 'timezone' => 'Europe/Vilnius']);

        $this->check(str_repeat(' ', 262145).$sound)->assertStatus(413)->assertExactJson(['message' => 'The body is larger than 262144 bytes.']);
        $this->check(str_repeat(' ', 262144 - strlen($sound)).$sound)->assertOk()->assertJsonPath('words', 'Every Monday at 08:00');
    }

    public function test_a_sound_time_is_said_in_words_with_its_next_three_times_and_the_list_of_zones(): void
    {
        $answer = $this->check(['cron' => '0 8 * * 1', 'timezone' => 'Europe/Vilnius'])->assertOk();

        $this->assertSame([
            'words' => 'Every Monday at 08:00',
            // 06:00:30 UTC is 08:00:30 in Vilnius: this Monday's 08:00 has passed, so the first is the next week's.
            'next' => ['2026-12-14T08:00:00+02:00', '2026-12-21T08:00:00+02:00', '2026-12-28T08:00:00+02:00'],
            'problems' => [],
            'timezones' => \DateTimeZone::listIdentifiers(),
        ], $answer->json());
        $this->assertStringContainsString('"problems":{}', $answer->getContent(), 'No problem is an empty object.');
        $this->assertSame(['words', 'next', 'problems', 'timezones'], array_keys($answer->json()));
    }

    public function test_an_expression_outside_the_words_has_no_words_and_its_times(): void
    {
        $answer = $this->check(['cron' => '0 9-17 * * *', 'timezone' => 'America/New_York'])->assertOk();

        $this->assertNull($answer->json('words'));
        $this->assertSame(['2026-12-07T09:00:00-05:00', '2026-12-07T10:00:00-05:00', '2026-12-07T11:00:00-05:00'], $answer->json('next'));
        $this->assertSame([], $answer->json('problems'));
    }

    public function test_the_hour_a_clock_repeats_is_counted_as_the_tick_counts_it(): void
    {
        $this->travelTo('2026-10-24 12:00:00');
        $entry = ['name' => 'x', 'cron' => '30 3 * * *', 'timezone' => 'Europe/Vilnius', 'input' => [], 'on' => true];
        $expected = array_map(fn (\DateTimeImmutable $at) => $at->format('Y-m-d\TH:i:sP'), NextTimes::after($entry, now(), 3));

        $answer = $this->check(['cron' => '30 3 * * *', 'timezone' => 'Europe/Vilnius'])->assertOk();

        $this->assertSame($expected, $answer->json('next'));
        $this->assertCount(3, $answer->json('next'));
        $this->assertSame(1, count(array_filter($answer->json('next'), fn (string $at) => str_starts_with($at, '2026-10-25T03:30'))), 'The repeated 03:30 is one time.');
    }

    public function test_a_time_that_never_comes_has_no_next_time_and_no_problem(): void
    {
        $answer = $this->check(['cron' => '0 0 30 2 *', 'timezone' => 'UTC'])->assertOk();

        $this->assertSame([], $answer->json('next'));
        $this->assertSame([], $answer->json('problems'));
    }

    public function test_each_fault_is_named_under_its_field_without_its_place(): void
    {
        $cases = [
            'four fields' => [['cron' => '0 8 * *', 'timezone' => 'UTC'], ['cron' => [self::FIVE]]],
            'five fields the library refuses' => [['cron' => '0 8 * * 9', 'timezone' => 'UTC'], ['cron' => ['cron is not a cron expression the cron library accepts']]],
            'a zone PHP does not know' => [['cron' => '0 8 * * 1', 'timezone' => 'Europe/Kiev'], ['timezone' => [self::ZONE]]],
            'both' => [['cron' => '0 8 * *', 'timezone' => 'Mars/Olympus'], ['cron' => [self::FIVE], 'timezone' => [self::ZONE]]],
            'a number for a cron' => [['cron' => 7, 'timezone' => 'UTC'], ['cron' => [self::FIVE]]],
            'an empty object' => [[], ['cron' => [self::FIVE], 'timezone' => [self::ZONE]]],
        ];
        foreach ($cases as $name => [$body, $problems]) {
            $answer = $this->check($body === [] ? '[]' : $body)->assertOk();

            $this->assertSame($problems, $answer->json('problems'), $name);
            $this->assertNull($answer->json('words'), $name);
            $this->assertSame([], $answer->json('next'), $name);
            $this->assertSame(\DateTimeZone::listIdentifiers(), $answer->json('timezones'), $name);
        }

        $both = $this->check(['timezone' => 'Mars/Olympus', 'cron' => '0 8 * *'])->assertOk();
        $this->assertSame('{"words":null,"next":[],"problems":{'
            .'"cron":["cron must be five fields with one space between them, at most 100 characters"],'
            .'"timezone":["timezone must be a timezone identifier, as Europe\/Vilnius or UTC"]},'
            .'"timezones":'.json_encode(\DateTimeZone::listIdentifiers()).'}', $both->getContent());
    }

    public function test_it_writes_nothing_and_a_body_that_is_not_json_is_refused(): void
    {
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $this->check(['cron' => '0 8 * * 1', 'timezone' => 'UTC'])->assertOk();
        $this->check(['cron' => '0 8 * *', 'timezone' => 'UTC'])->assertOk();

        $this->assertSame([], $statements, 'No statement at all.');
        $this->call('POST', '/plexus/api/schedules/check', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], 'cron=x')
            ->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
    }

    public function test_a_zone_with_a_nul_byte_is_named_as_no_zone_and_throws_nothing_out(): void
    {
        $answer = $this->check(['cron' => '0 8 * * 1', 'timezone' => "Europe/Vilnius\0"])->assertOk();

        $this->assertSame(['timezone' => [self::ZONE]], $answer->json('problems'));
    }
}
