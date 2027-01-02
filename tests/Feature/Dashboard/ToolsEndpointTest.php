<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Models\OptionChange;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\ToolLimit;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\RecordedLock;
use NeuroMomentum\Plexus\Tests\Support\WithoutToolTablesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The page Tools: every registered tool with its limits, and the save of one tool's. */
class ToolsEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WithoutToolTablesMigration;

    private const NOTHING = ['most_calls' => null, 'call_usd' => null, 'evaluated' => true, 'instead' => null];

    private const ALL = ['most_calls' => 2, 'call_usd' => 0.002, 'evaluated' => false, 'instead' => 'Sent.'];

    private bool $configures = true;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'testing';
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('configurePlexus', fn (?Authenticatable $user) => $this->configures);
        $plexus = $this->app->make(Plexus::class);
        $plexus->actor(fn () => 'ada@example.com');
        $plexus->tool('send', LookupTool::class);
        $plexus->tool('look/up', LookupTool::class);
    }

    /** What the page reads of one tool. */
    private function read(string $tool = 'send'): array
    {
        return array_column($this->getJson('/plexus/api/tools')->assertOk()->json('tools'), null, 'name')[$tool];
    }

    private function save(array $limits, string $tool = 'send', ?string $stamp = null): TestResponse
    {
        return $this->putJson("/plexus/api/tools/{$tool}", $limits + ['stamp' => $stamp ?? $this->read($tool)['stamp']]);
    }

    // Fails without: each registered tool with what the registry says of it, its limits and a stamp
    public function test_the_page_reads_every_tool_with_its_limits(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        ToolLimit::query()->create(['tool' => 'send', 'via' => 'code'] + self::ALL);
        Skill::query()->create(['name' => 'plain', 'description' => 'Plain.', 'instructions' => 'Say it.', 'tools' => ['send']]);

        $answer = $this->getJson('/plexus/api/tools')->assertOk();

        $this->assertSame([true, ['configure' => true]], [$answer->json('migrated'), $answer->json('can')]);
        [$look, $send] = $answer->json('tools');
        $this->assertSame(['look/up', null, []], [$look['name'], $look['limits'], $look['brought_by']]);
        $this->assertSame(self::ALL + ['set_at' => '2026-12-30T08:00:00Z'], $send['limits']);
        $this->assertSame(['send', 'Looks a word up.', ['plain'], 'q'], [
            $send['name'], $send['description'], $send['brought_by'], $send['arguments'][0]['name'],
        ]);
        $registry = array_column($this->getJson('/plexus/api/registry')->json('tool_details'), 'limits', 'name');
        $this->assertSame(['look/up' => null, 'send' => $send['limits']], $registry);
    }

    // Fails without: the save of the four, its change with who and how, and the row removed with nothing left set
    public function test_a_save_stores_the_limits_and_nothing_set_removes_them(): void
    {
        $answer = $this->save(self::ALL)->assertOk();

        $this->assertTrue($answer->json('saved'));
        $this->assertSame($this->read(), $answer->json('tool'));
        $this->assertSame(self::ALL, array_diff_key($answer->json('tool.limits'), ['set_at' => 1]));
        $this->assertSame(['ada@example.com', 'dashboard'], [ToolLimit::query()->sole()->actor, ToolLimit::query()->sole()->via]);
        // Saved as it stands, it is no change.
        $this->save(self::ALL)->assertOk();

        // The text is not kept while the tool is called.
        $this->save(['evaluated' => true, 'most_calls' => null, 'call_usd' => null] + self::ALL, stamp: $answer->json('tool.stamp'))
            ->assertOk()->assertJsonPath('tool.limits', null);
        $this->assertSame(0, ToolLimit::query()->count());
        $changes = OptionChange::query()->orderBy('id')->get()
            ->map(fn (OptionChange $change) => [$change->subject, $change->before, $change->after, $change->actor, $change->via])->all();
        $this->assertSameStored([
            ['Tool send', null, self::ALL, 'ada@example.com', 'dashboard'],
            ['Tool send', self::ALL, null, 'ada@example.com', 'dashboard'],
        ], $changes);
    }

    // Fails without: `.+` in the route, for a tool whose name holds a slash
    public function test_a_tool_whose_name_holds_a_slash_is_saved(): void
    {
        $this->save(['call_usd' => 0] + self::NOTHING, 'look/up')->assertOk()->assertJsonPath('tool.limits.call_usd', 0);
    }

    public static function unsound(): array
    {
        $calls = 'most_calls must be a whole number from 1 to 1000000, or null.';
        $usd = 'call_usd must be a number from 0 to 1000 with at most six decimals, or null.';
        $instead = 'instead must be the text a step is given while the tool is not called, of at most 20000 characters.';

        return [
            'no call' => [['most_calls' => 0], 'most_calls', $calls],
            'a part of a call' => [['most_calls' => 1.5], 'most_calls', $calls],
            'too many calls' => [['most_calls' => 1_000_001], 'most_calls', $calls],
            'below nothing' => [['call_usd' => -0.1], 'call_usd', $usd],
            'too much' => [['call_usd' => 1000.1], 'call_usd', $usd],
            'seven decimals' => [['call_usd' => 0.0000001], 'call_usd', $usd],
            'a price in words' => [['call_usd' => '1'], 'call_usd', $usd],
            'no text' => [['evaluated' => false], 'instead', $instead],
            'a blank text' => [['evaluated' => false, 'instead' => " \n"], 'instead', $instead],
            'a long text' => [['evaluated' => false, 'instead' => str_repeat('a', 20_001)], 'instead', $instead],
            'no tick' => [['evaluated' => null], 'evaluated', 'evaluated must be true or false.'],
            'another key' => [['more' => 1], 'more', 'more is not a known key.'],
        ];
    }

    // Fails without: each refusal under its own field, with nothing stored
    #[DataProvider('unsound')]
    public function test_a_value_that_is_not_sound_is_refused_under_its_field(array $values, string $field, string $sentence): void
    {
        $this->save($values + self::NOTHING)->assertStatus(422)
            ->assertExactJson(['message' => 'The limits have problems.', 'problems' => [$field => [$sentence]]]);

        $this->assertSame(0, ToolLimit::query()->count() + OptionChange::query()->count());
    }

    // Fails without: a key left out told from one sent empty
    public function test_every_key_must_be_given(): void
    {
        $this->putJson('/plexus/api/tools/send', ['stamp' => 'x'])->assertStatus(422)->assertJsonPath('problems', [
            'most_calls' => ['most_calls must be given.'],
            'call_usd' => ['call_usd must be given.'],
            'evaluated' => ['evaluated must be given.'],
            'instead' => ['instead must be given.'],
            'stamp' => ['stamp must be the stamp the page read.'],
        ]);
    }

    // Fails without: a stamp of each tool's own row, under the lock `tools`
    public function test_a_save_from_an_old_page_is_refused_and_another_tools_is_not(): void
    {
        $send = $this->read()['stamp'];
        $look = $this->read('look/up')['stamp'];
        $lock = new RecordedLock;
        $this->app->instance(Lock::class, $lock);
        $this->save(self::ALL, stamp: $send)->assertOk();

        $this->save(self::NOTHING, stamp: $send)->assertStatus(409)
            ->assertJsonPath('message', 'The limits of this tool have been changed since the page read them: read them again.');
        $this->save(self::ALL, 'look/up', $look)->assertOk();
        $this->assertSame(2, ToolLimit::query()->count());
    }

    // Fails without: a tool's changes left out of the last change the settings' stamp reads
    public function test_a_save_leaves_an_open_page_of_settings_as_it_was(): void
    {
        $before = (new Options)->stamp();

        $this->save(self::ALL)->assertOk();

        $this->assertSame($before, (new Options)->stamp());
        OptionChange::query()->create(['subject' => 'Model m1', 'via' => 'code']);
        $this->assertNotSame($before, (new Options)->stamp());
    }

    // Fails without: configurePlexus in front of the save, and the page told whether it may
    public function test_one_who_may_not_configure_reads_and_does_not_save(): void
    {
        $this->configures = false;

        $this->assertFalse($this->getJson('/plexus/api/tools')->assertOk()->json('can.configure'));
        $this->save(self::ALL)->assertForbidden();
    }

    // Fails without: the refusal in words of a name the tables cannot hold, where the database would answer 500
    public function test_a_tool_whose_name_is_over_255_characters_is_refused_in_words(): void
    {
        [$long, $fits] = [str_repeat('n', 256), str_repeat('n', 255)];
        foreach ([$long, $fits] as $name) {
            $this->app->make(Plexus::class)->tool($name, LookupTool::class);
        }
        $limits = ['most_calls' => 2, 'call_usd' => null, 'evaluated' => true, 'instead' => null];

        $this->save($limits, $long)->assertStatus(422)
            ->assertExactJson(['message' => 'Limits cannot be set for a tool whose name is longer than 255 characters.']);
        $this->assertSame(0, ToolLimit::query()->count());
        $this->save($limits, $fits)->assertOk();
    }

    // Fails without: the name asked of the registry before anything is stored under it
    public function test_a_tool_that_is_not_registered_is_not_found(): void
    {
        $this->save(self::ALL, 'gone', str_repeat('a', 64))->assertNotFound();
    }

    // Fails without: the tables asked for before anything is read of them or written
    public function test_with_no_tables_the_page_says_so_and_a_save_is_refused(): void
    {
        $answers = $this->withoutToolTablesMigration(fn () => [
            $this->getJson('/plexus/api/tools')->assertOk()->json(),
            $this->save(self::ALL, stamp: str_repeat('a', 64))->assertStatus(503)->json('message'),
        ]);

        $this->assertSame([false, null], [$answers[0]['migrated'], $answers[0]['tools'][0]['limits']]);
        $this->assertSame('The limits of tools need tables that are not in this database yet. Run php artisan migrate.', $answers[1]);
    }
}
