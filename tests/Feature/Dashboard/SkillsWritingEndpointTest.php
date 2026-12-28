<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The three routes that write the library: a new skill, an edit, a delete; plexus_skills and nothing else. */
class SkillsWritingEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WithoutSkillsMigration;

    private const NAME_RULE = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters';

    private const ROW_TAKEN = 'A skill of that name is in the library already.';

    private const FILE_TAKEN = 'A skill of that name is read from files, and files are edited in the code.';

    private const NO_TABLE = "The library's table is not there yet: run the migrations.";

    private string $base;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Registry::class)->tool('lookup', LookupTool::class);
        $this->base = sys_get_temp_dir().'/plexus-skills-writing-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$this->base]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    private function file(string $directory, string $content): void
    {
        File::ensureDirectoryExists($this->base.'/'.$directory);
        file_put_contents($this->base.'/'.$directory.'/SKILL.md', $content);
    }

    private function row(string $name, array $values = []): Skill
    {
        return Skill::create(['name' => $name, 'description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => [], ...$values]);
    }

    /** @return array<string, mixed> a sound new skill, with what the test changes */
    private function skill(array $values = []): array
    {
        return ['name' => 'draft-message', 'description' => 'Drafts a message to a customer.', 'instructions' => 'Write it short.', 'tools' => ['lookup'], ...$values];
    }

    private function send(string $method, string $uri, string $body, string $type = 'application/json')
    {
        return $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function create(array $body)
    {
        return $this->send('POST', '/plexus/api/skills', json_encode($body));
    }

    /** The fixture imported as a version holding these stored skills as given. */
    private function version(array $skills, string $slug = 'decide'): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow'] = ['slug' => $slug, 'name' => 'Decide, then act'];
        $file['version']['graph']['nodes'][1]['config']['instructions'] .= ' ('.(Version::query()->count() + 1).')';
        $version = $this->app->make(Plexus::class)->import($file);
        DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())->update(['skills' => json_encode($skills)]);

        return $version->fresh();
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table but plexus_skills */
    private function others(): array
    {
        $tables = collect(Schema::connection(config('plexus.connection'))->getTables())->pluck('name')
            ->filter(fn (string $name) => str_starts_with($name, 'plexus_') && $name !== 'plexus_skills')->sort()->values();
        $this->assertNotEmpty($tables);

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::connection(config('plexus.connection'))->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    /** @return list<array<string, mixed>> every row of plexus_skills, by name */
    private function skills(): array
    {
        return DB::connection(config('plexus.connection'))->table('plexus_skills')->orderBy('name')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** How many queries the request made of plexus_skills, its schema's question included. */
    private function libraryReads(callable $request): int
    {
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count) {
            if (str_contains($query->sql, 'plexus_skills')) {
                $count++;
            }
        });
        $request();

        return $count;
    }

    // A new skill

    public function test_a_new_skill_is_saved_and_answered_as_its_own_address_answers_it(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->app->make(Plexus::class)->actor(fn () => '  ada@example.com ');

        $response = $this->create($this->skill(['tools' => ['lookup', 'lookup']]))->assertCreated();

        $this->assertSame(['skill'], array_keys($response->json()));
        $this->assertSame($this->getJson('/plexus/api/skills/draft-message')->json('skill'), $response->json('skill'));
        $this->assertSame(['draft-message', 'Drafts a message to a customer.', 'Write it short.', 'database', 'ada@example.com', '2026-12-03T09:15:42+00:00', null, false], [
            $response->json('skill.name'), $response->json('skill.description'), $response->json('skill.instructions'), $response->json('skill.origin'),
            $response->json('skill.author'), $response->json('skill.saved_at'), $response->json('skill.problem'), $response->json('skill.hidden'),
        ]);
        // A tool named twice is stored once.
        $this->assertSame([['name' => 'lookup', 'description' => 'Looks a word up.', 'registered' => true]], $response->json('skill.tools'));
        $row = Skill::where('name', 'draft-message')->sole();
        $this->assertSame(['lookup'], $row->tools);
        $this->assertSame('ada@example.com', $row->author);
    }

    public function test_tools_are_stored_once_each_in_the_order_given_and_left_out_are_none(): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->tool('search', LookupTool::class);
        $registry->tool('send', LookupTool::class);

        $this->create($this->skill(['tools' => ['send', 'lookup', 'send', 'search', 'lookup']]))->assertCreated();
        $body = $this->skill(['name' => 'plain-words']);
        unset($body['tools']);
        $this->create($body)->assertCreated()->assertJsonPath('skill.tools', []);

        $this->assertSame(['send', 'lookup', 'search'], Skill::where('name', 'draft-message')->sole()->tools);
        $this->assertSame([], Skill::where('name', 'plain-words')->sole()->tools);
    }

    public function test_the_author_is_the_actor_or_the_user_never_the_body_and_none_when_nobody_is_named(): void
    {
        $this->create($this->skill(['name' => 'nobody', 'author' => 'mallory@example.com']))->assertCreated()->assertJsonPath('skill.author', null);

        $this->actingAs(new GenericUser(['id' => 7, 'email' => 'grace@example.com']));
        $this->create($this->skill(['name' => 'the-user', 'author' => 'mallory@example.com']))->assertCreated()->assertJsonPath('skill.author', 'grace@example.com');

        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->create($this->skill(['name' => 'the-actor', 'author' => 'mallory@example.com']))->assertCreated()->assertJsonPath('skill.author', 'ada@example.com');

        $this->assertSame([null, 'ada@example.com', 'grace@example.com'], array_column($this->skills(), 'author'));
    }

    public static function names(): array
    {
        return [
            'over 64 characters' => [str_repeat('a', 65), self::NAME_RULE],
            'digits only' => ['123', 'name must not be digits only'],
            'ending in a newline' => ["draft-message\n", self::NAME_RULE],
            'with a slash' => ['draft/message', self::NAME_RULE],
            'with an upper-case letter' => ['Draft-message', self::NAME_RULE],
            'with two hyphens together' => ['draft--message', self::NAME_RULE],
            'empty' => ['', self::NAME_RULE],
            'a number' => [12, self::NAME_RULE],
            'null' => [null, self::NAME_RULE],
        ];
    }

    #[DataProvider('names')]
    public function test_a_name_that_breaks_the_rule_is_refused_under_name_and_nothing_is_written(mixed $name, string $sentence): void
    {
        $this->create($this->skill(['name' => $name]))->assertStatus(422)
            ->assertExactJson(['message' => 'The skill has problems.', 'problems' => ['name' => [$sentence]]]);

        $this->assertSame([], $this->skills());
    }

    public function test_a_name_of_64_characters_is_made(): void
    {
        $this->create($this->skill(['name' => str_repeat('a', 64)]))->assertCreated()->assertJsonPath('skill.name', str_repeat('a', 64));
    }

    public function test_a_name_left_out_is_refused_under_name(): void
    {
        $body = $this->skill();
        unset($body['name']);

        $this->create($body)->assertStatus(422)->assertJsonPath('problems', ['name' => [self::NAME_RULE]]);
    }

    public function test_every_fields_problems_are_answered_at_once_each_under_its_field(): void
    {
        $this->create(['name' => 'Bad Name', 'description' => '  ', 'tools' => null])->assertStatus(422)->assertExactJson([
            'message' => 'The skill has problems.',
            'problems' => [
                'name' => [self::NAME_RULE],
                'description' => ['description must be a non-empty string'],
                'instructions' => ['instructions must be a non-empty string'],
                'tools' => ['tools must be a list of tool names'],
            ],
        ]);

        $this->create($this->skill(['description' => str_repeat('d', 1025), 'instructions' => 7, 'tools' => ['lookup', 'gone', 'away', 'gone']]))->assertStatus(422)->assertExactJson([
            'message' => 'The skill has problems.',
            'problems' => [
                'description' => ['description must be at most 1024 characters'],
                'instructions' => ['instructions must be a non-empty string'],
                'tools' => ['no tool is registered as "gone"', 'no tool is registered as "away"'],
            ],
        ]);

        $this->assertSame([], $this->skills());
    }

    /** @return array<string, array{string}> */
    public static function bodiesThatAreNoJsonObject(): array
    {
        return [
            'an empty body' => [''],
            'text' => ['not json'],
            'a list' => ['[1]'],
            'a string' => ['"x"'],
            'a number' => ['1'],
            'true' => ['true'],
            'null' => ['null'],
        ];
    }

    #[DataProvider('bodiesThatAreNoJsonObject')]
    public function test_a_body_that_is_no_json_object_is_told_so_and_keeps_its_problems(string $body): void
    {
        // Fails without: the message is "The skill has problems.", as for a body of no fields, and says nothing of the body.
        $this->row('old-pricing');
        $stored = $this->skills();

        foreach ([['POST', '/plexus/api/skills'], ['PUT', '/plexus/api/skills/old-pricing']] as [$method, $uri]) {
            $empty = $this->send($method, $uri, '{}')->assertStatus(422)->json();
            $told = $this->send($method, $uri, $body)->assertStatus(422)->json();

            $this->assertSame('The body must be a JSON object.', $told['message']);
            $this->assertSame('The skill has problems.', $empty['message']);
            $this->assertSame(array_diff_key($empty, ['message' => 0]), array_diff_key($told, ['message' => 0]), "{$method} keeps its problems");
        }

        $this->assertSame($stored, $this->skills());
    }

    public function test_tools_that_are_not_a_list_of_names_are_refused(): void
    {
        foreach ([['a' => 'lookup'], (object) [], 'lookup', [1], [['lookup']]] as $tools) {
            $this->create($this->skill(['tools' => $tools]))->assertStatus(422)
                ->assertJsonPath('problems', ['tools' => ['tools must be a list of tool names']]);
        }

        $this->assertSame([], $this->skills());
    }

    public function test_instructions_of_256_kib_are_made_and_edited_and_a_byte_more_is_refused_under_instructions(): void
    {
        $most = str_repeat('a', 256 * 1024);
        $over = ['instructions' => ['instructions must be at most 256 KiB']];

        $this->create($this->skill(['instructions' => $most]))->assertCreated();
        $this->create($this->skill(['name' => 'plain-words', 'instructions' => $most.'a']))->assertStatus(422)
            ->assertExactJson(['message' => 'The skill has problems.', 'problems' => $over]);
        $this->edit('draft-message', $this->edited(values: ['instructions' => $most.'b']))->assertStatus(422)
            ->assertExactJson(['message' => 'The skill has problems.', 'problems' => $over]);
        $this->edit('draft-message', $this->edited(values: ['instructions' => str_repeat('b', 256 * 1024)]))->assertOk();

        $this->assertSame([str_repeat('b', 256 * 1024)], array_column($this->skills(), 'instructions'));
    }

    public function test_a_description_of_1024_characters_and_instructions_of_200_kib_are_saved_whole(): void
    {
        $description = str_repeat('é', 1024);
        $instructions = str_repeat("Line of the instructions, <b>not</b> markup.\n", intdiv(200 * 1024, 40));
        $this->assertGreaterThan(200 * 1024, strlen($instructions));

        $this->create($this->skill(['description' => $description, 'instructions' => $instructions]))->assertCreated();

        $skill = $this->getJson('/plexus/api/skills/draft-message')->json('skill');
        $this->assertSame([$description, $instructions], [$skill['description'], $skill['instructions']]);
    }

    public function test_a_name_a_row_has_is_refused_and_nothing_is_written(): void
    {
        $this->row('draft-message');
        $before = $this->skills();

        $this->create($this->skill())->assertStatus(409)->assertExactJson(['message' => self::ROW_TAKEN]);
        // The name is answered before the other fields.
        $this->create($this->skill(['description' => '']))->assertStatus(409)->assertExactJson(['message' => self::ROW_TAKEN]);

        $this->assertSame($before, $this->skills());
    }

    public function test_a_name_a_file_has_is_refused_whether_the_file_is_sound_or_not_and_before_a_row_of_it(): void
    {
        $this->file('drafting', "---\nname: draft-message\ndescription: Draft a message.\n---\nWrite briefly.\n");
        // A file without a description, listed under its directory's name with its problem.
        $this->file('plain-words', "---\nname: plain-words\n---\nSay it plainly.\n");
        // A row the file of its name hides.
        $this->row('draft-message');
        $before = $this->skills();

        $this->create($this->skill())->assertStatus(409)->assertExactJson(['message' => self::FILE_TAKEN]);
        $this->create($this->skill(['name' => 'plain-words']))->assertStatus(409)->assertExactJson(['message' => self::FILE_TAKEN]);

        $this->assertSame($before, $this->skills());
        $this->getJson('/plexus/api/skills/draft-message')->assertJsonPath('skill.origin', 'files');
    }

    public function test_a_name_another_request_takes_at_the_same_moment_is_the_rows_refusal_not_an_error(): void
    {
        $taken = false;
        DB::listen(function (QueryExecuted $query) use (&$taken) {
            // Once the library has been read, another request saves the name before this one inserts it.
            if (! $taken && preg_match('/^select \* from [`"]?plexus_skills[`"]?$/i', trim($query->sql)) === 1) {
                $taken = true;
                DB::connection(config('plexus.connection'))->table('plexus_skills')->insert([
                    'name' => 'draft-message', 'description' => 'The other one.', 'instructions' => 'Theirs.', 'tools' => '[]',
                ]);
            }
        });

        $this->create($this->skill())->assertStatus(409)->assertExactJson(['message' => self::ROW_TAKEN]);

        $this->assertTrue($taken);
        $this->assertSame(['The other one.'], array_column($this->skills(), 'description'));
    }

    public function test_a_name_taken_at_the_same_moment_leaves_the_callers_transaction_usable(): void
    {
        $connection = DB::connection(config('plexus.connection'));
        $taken = false;
        DB::listen(function (QueryExecuted $query) use (&$taken, $connection) {
            if (! $taken && preg_match('/^select \* from [`"]?plexus_skills[`"]?$/i', trim($query->sql)) === 1) {
                $taken = true;
                $connection->table('plexus_skills')->insert([
                    'name' => 'draft-message', 'description' => 'The other one.', 'instructions' => 'Theirs.', 'tools' => '[]',
                ]);
            }
        });

        $connection->transaction(function () use ($connection) {
            $this->create($this->skill())->assertStatus(409);

            $this->assertSame(1, $connection->table('plexus_skills')->count(), 'A further query in the same transaction answers.');
        });

        $this->assertTrue($taken);
    }

    public function test_a_new_skill_changes_no_row_of_another_table(): void
    {
        $this->version(['draft-message' => ['description' => 'An older one.', 'instructions' => 'Old.', 'tools' => []]]);
        $before = $this->others();

        $this->create($this->skill())->assertCreated();

        $this->assertSame($before, $this->others());
    }

    public static function notJson(): array
    {
        return [
            'a form' => ['application/x-www-form-urlencoded', 'name=draft-message&description=x&instructions=y'],
            'plain text holding JSON' => ['text/plain', '{"name": "draft-message", "description": "x", "instructions": "y"}'],
            'no type' => ['', '{"name": "draft-message", "description": "x", "instructions": "y"}'],
        ];
    }

    #[DataProvider('notJson')]
    public function test_a_new_skill_not_sent_as_json_is_a_415_and_the_library_is_not_read(string $type, string $body): void
    {
        $reads = $this->libraryReads(fn () => $this->send('POST', '/plexus/api/skills', $body, $type)
            ->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']));

        $this->assertSame(0, $reads);
        $this->assertSame([], $this->skills());
    }

    public function test_a_body_that_is_not_an_object_is_a_skill_of_no_fields(): void
    {
        foreach (['[]', '"draft-message"', 'not json', '[{"name": "draft-message"}]'] as $body) {
            $this->send('POST', '/plexus/api/skills', $body)->assertStatus(422)->assertExactJson([
                'message' => 'The body must be a JSON object.',
                'problems' => [
                    'name' => [self::NAME_RULE],
                    'description' => ['description must be a non-empty string'],
                    'instructions' => ['instructions must be a non-empty string'],
                ],
            ]);
        }
        // A body has no bound: this one is an object, whose name breaks the rule.
        $this->send('POST', '/plexus/api/skills', str_repeat(' ', 262145).'{"name":"No Name"}')->assertStatus(422)->assertJsonPath('message', 'The skill has problems.');

        $this->assertSame([], $this->skills());
    }

    public function test_one_who_may_only_view_is_refused_a_new_skill_and_the_library_is_not_read(): void
    {
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);

        $reads = $this->libraryReads(fn () => $this->create($this->skill())->assertForbidden());

        $this->assertSame(0, $reads);
        $this->assertSame([], $this->skills());
    }

    public function test_a_new_skill_without_the_token_is_a_419_and_nothing_is_written(): void
    {
        // The check of the token comes before the gate: one the gate refuses is answered 419 too.
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        // Laravel skips the CSRF check only in the testing environment.
        $this->app['env'] = 'production';

        $reads = $this->libraryReads(fn () => $this->create($this->skill())->assertStatus(419));

        $this->assertSame(0, $reads);
        $this->assertSame([], $this->skills());
    }

    public function test_without_the_skills_table_a_new_skill_is_refused_with_a_sentence_never_an_error(): void
    {
        $this->file('drafting', "---\nname: draft-message\ndescription: Draft a message.\n---\nWrite briefly.\n");

        $withoutTable = $this->withoutSkillsTable(fn () => $this->create($this->skill(['name' => 'plain-words'])));
        $withoutMigration = $this->withoutSkillsMigration(fn () => $this->create($this->skill()));

        $withoutTable->assertStatus(409)->assertExactJson(['message' => self::NO_TABLE]);
        $withoutMigration->assertStatus(409)->assertExactJson(['message' => self::NO_TABLE]);
    }

    // An edit

    private const FILES_SKILL = 'This skill is read from files: it is edited in the code.';

    private const HIDDEN_ROW = 'A file of this name is read in its place: this one can only be deleted.';

    private const STALE = 'This skill has been saved since you opened it: your text is kept here; read the skill again before you save.';

    private const SAVED_AT = 'saved_at must be the time the skill was read';

    private function edit(string $name, array $body)
    {
        return $this->send('PUT', '/plexus/api/skills/'.$name, json_encode($body));
    }

    /** @return array<string, mixed> an edit of the skill as the page read it, with what the test changes */
    private function edited(string $name = 'draft-message', array $values = []): array
    {
        return [
            'description' => 'Drafts a short message.', 'instructions' => 'Write it shorter.', 'tools' => ['lookup'],
            'saved_at' => $this->getJson('/plexus/api/skills/'.$name)->json('skill.saved_at'), ...$values,
        ];
    }

    public function test_an_edit_is_saved_moves_the_time_and_the_author_and_is_answered_as_the_skills_address_answers_it(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->row('draft-message', ['author' => 'grace@example.com']);
        $body = $this->edited();
        Carbon::setTestNow('2026-12-03 10:00:07');
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');

        $response = $this->edit('draft-message', [...$body, 'tools' => ['lookup', 'lookup'], 'author' => 'mallory@example.com'])->assertOk();

        $this->assertSame(['skill'], array_keys($response->json()));
        $this->assertSame($this->getJson('/plexus/api/skills/draft-message')->json('skill'), $response->json('skill'));
        $this->assertSame(['Drafts a short message.', 'Write it shorter.', 'ada@example.com', '2026-12-03T10:00:07+00:00'], [
            $response->json('skill.description'), $response->json('skill.instructions'), $response->json('skill.author'), $response->json('skill.saved_at'),
        ]);
        $this->assertSame(['lookup'], Skill::where('name', 'draft-message')->sole()->tools);
    }

    public function test_the_name_is_the_addresses_and_a_name_in_the_body_is_not_read(): void
    {
        $this->row('draft-message');

        $this->edit('draft-message', $this->edited(values: ['name' => 'plain-words']))->assertOk()->assertJsonPath('skill.name', 'draft-message');
        $this->edit('draft-message', $this->edited(values: ['name' => 'Not A Name']))->assertOk();

        $this->assertSame(['draft-message'], array_column($this->skills(), 'name'));
    }

    public function test_a_save_that_changes_nothing_still_moves_the_time_and_the_author(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->row('draft-message', ['author' => 'grace@example.com']);
        $body = ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => [], 'saved_at' => '2026-12-03T09:15:42+00:00'];
        Carbon::setTestNow('2026-12-03 09:15:43');

        $this->edit('draft-message', $body)->assertOk()->assertJsonPath('skill.saved_at', '2026-12-03T09:15:43+00:00')->assertJsonPath('skill.author', null);
    }

    /** The stored time is to the second: a save in the second of the stored time takes the next one, so no page that read the old one passes. */
    public function test_two_saves_from_one_reading_in_the_stored_second_do_not_both_pass(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->create($this->skill())->assertCreated()->assertJsonPath('skill.saved_at', '2026-12-03T09:15:42+00:00');
        $pageA = $this->edited(values: ['description' => 'Page A.']);
        $pageB = $this->edited(values: ['description' => 'Page B.']);
        $this->assertSame('2026-12-03T09:15:42+00:00', $pageB['saved_at']);

        $this->edit('draft-message', $pageA)->assertOk()->assertJsonPath('skill.saved_at', '2026-12-03T09:15:43+00:00');
        $stored = $this->skills();
        $this->edit('draft-message', $pageB)->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame($stored, $this->skills());
        $this->assertSame('Page A.', Skill::where('name', 'draft-message')->sole()->description);
    }

    public function test_a_save_that_changes_nothing_in_the_stored_second_still_moves_the_time(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->row('draft-message');
        $body = ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => [], 'saved_at' => '2026-12-03T09:15:42+00:00'];

        $this->edit('draft-message', $body)->assertOk()->assertJsonPath('skill.saved_at', '2026-12-03T09:15:43+00:00');
        $this->edit('draft-message', [...$body, 'saved_at' => '2026-12-03T09:15:43+00:00'])->assertOk()->assertJsonPath('skill.saved_at', '2026-12-03T09:15:44+00:00');
    }

    public function test_saved_at_is_compared_as_an_instant_to_the_second(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->row('draft-message');

        foreach (['2026-12-03T10:15:42+01:00', '2026-12-03T09:15:42Z', '2026-12-03T09:15:42.900+00:00'] as $i => $savedAt) {
            Carbon::setTestNow('2026-12-03 09:15:42');
            Skill::where('name', 'draft-message')->update(['updated_at' => '2026-12-03 09:15:42']);
            $this->edit('draft-message', $this->edited(values: ['saved_at' => $savedAt, 'description' => "Edit {$i}."]))->assertOk();
        }

        $this->assertSame('Edit 2.', Skill::where('name', 'draft-message')->sole()->description);
    }

    public function test_a_save_by_a_page_older_than_the_stored_skill_is_refused_and_writes_nothing(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->row('draft-message');
        $read = $this->edited();
        // Another saves meanwhile.
        Carbon::setTestNow('2026-12-03 09:20:00');
        $this->edit('draft-message', $this->edited(values: ['description' => 'Theirs.']))->assertOk();
        $before = $this->skills();
        Carbon::setTestNow('2026-12-03 09:25:00');

        $this->edit('draft-message', [...$read, 'description' => 'Mine.'])->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        $this->edit('draft-message', [...$read, 'saved_at' => '2026-12-03T09:20:01+00:00'])->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        $this->edit('draft-message', [...$read, 'saved_at' => null])->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame($before, $this->skills());
    }

    /** Written as a time and not one the parser can read: the same refusal, never an error. */
    public function test_a_saved_at_of_the_shape_of_a_time_that_is_none_is_refused_under_saved_at(): void
    {
        $this->row('draft-message');
        $before = $this->skills();

        foreach ([
            '2026-12-03T09:15:42+99:99', '2026-12-03T09:15:42-99:00', '2026-12-03T09:15:42+00:99', '2026-12-03T09:15:42+24:00',
            '2026-13-03T09:15:42Z', '2026-11-31T09:15:42Z', '2026-02-29T09:15:42Z', '2026-12-03T24:00:00Z', '2026-12-03T09:60:42Z',
            '2026-12-03T09:15:60Z', '0000-00-00T00:00:00Z',
        ] as $savedAt) {
            $this->edit('draft-message', $this->edited(values: ['saved_at' => $savedAt]))->assertStatus(422)
                ->assertExactJson(['message' => 'The skill has problems.', 'problems' => ['saved_at' => [self::SAVED_AT]]]);
        }

        $this->assertSame($before, $this->skills());
    }

    /**
     * The far ends of what the shape lets through are each read as the time written: a fraction of at most six digits (a
     * longer one could round into the next second, or be read as another year), an offset to 14:59, the years 0000 and
     * 9999, a 29th of February in a leap year.
     */
    public function test_a_saved_at_at_the_far_ends_of_its_shape_is_read_as_the_time_written(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->row('draft-message');
        $before = $this->skills();

        foreach ([
            '2026-12-03T09:15:41.999999Z', '2026-12-03T09:15:42+14:59', '2026-12-03T09:15:42-14:59',
            '0000-01-01T00:00:00Z', '9999-12-31T23:59:59+00:00', '2024-02-29T09:15:42Z',
        ] as $savedAt) {
            $this->edit('draft-message', $this->edited(values: ['saved_at' => $savedAt]))->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        }
        $this->assertSame($before, $this->skills());

        // Six nines of the second before are that second, not the stored one (above); of the stored second, that second.
        $this->edit('draft-message', $this->edited(values: ['saved_at' => '2026-12-03T09:15:42.999999+00:00']))->assertOk();
    }

    public function test_a_saved_at_with_a_fraction_of_more_than_six_digits_is_refused_under_saved_at(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->row('draft-message');
        $before = $this->skills();

        foreach (['2026-12-03T09:15:42.1234567Z', '2026-12-03T09:15:42.'.str_repeat('9', 18).'Z', '2026-12-03T09:15:42.'.str_repeat('1', 309).'+00:00'] as $savedAt) {
            $this->edit('draft-message', $this->edited(values: ['saved_at' => $savedAt]))->assertStatus(422)
                ->assertExactJson(['message' => 'The skill has problems.', 'problems' => ['saved_at' => [self::SAVED_AT]]]);
        }

        $this->assertSame($before, $this->skills());
    }

    public function test_saved_at_is_required_as_a_time_and_is_said_with_the_other_problems(): void
    {
        $this->row('draft-message');
        $before = $this->skills();
        $body = $this->edited();
        unset($body['saved_at']);

        foreach ([$body, [...$body, 'saved_at' => 'yesterday'], [...$body, 'saved_at' => 1733217342], [...$body, 'saved_at' => '2026-12-03 09:15:42'], [...$body, 'saved_at' => '2026-13-03T09:15:42Z']] as $sent) {
            $this->edit('draft-message', $sent)->assertStatus(422)
                ->assertExactJson(['message' => 'The skill has problems.', 'problems' => ['saved_at' => [self::SAVED_AT]]]);
        }
        $this->edit('draft-message', ['description' => '', 'instructions' => 'Write.', 'tools' => ['gone']])->assertStatus(422)->assertExactJson([
            'message' => 'The skill has problems.',
            'problems' => ['description' => ['description must be a non-empty string'], 'tools' => ['no tool is registered as "gone"'], 'saved_at' => [self::SAVED_AT]],
        ]);

        $this->assertSame($before, $this->skills());
    }

    public function test_a_row_saved_without_a_time_is_edited_by_a_page_that_read_none(): void
    {
        DB::connection(config('plexus.connection'))->table('plexus_skills')->insert([
            'name' => 'draft-message', 'description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => '[]',
        ]);
        $this->getJson('/plexus/api/skills/draft-message')->assertJsonPath('skill.saved_at', null);

        $this->edit('draft-message', $this->edited(values: ['saved_at' => '2026-12-03T09:15:42+00:00']))->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        $this->edit('draft-message', $this->edited())->assertOk()->assertJsonPath('skill.description', 'Drafts a short message.');
    }

    public function test_a_row_whose_stored_time_cannot_be_read_is_edited_by_a_page_that_read_none_and_never_errs(): void
    {
        if (config('database.connections.testing.driver') !== 'sqlite') {
            // MariaDB and MySQL refuse to store such a value in a timestamp column, so no row can hold it there.
            $this->markTestSkipped('Only SQLite stores a timestamp that is no time.');
        }
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->row('draft-message');
        DB::connection(config('plexus.connection'))->table('plexus_skills')->where('name', 'draft-message')->update(['updated_at' => 'not a time']);
        $this->getJson('/plexus/api/skills/draft-message')->assertJsonPath('skill.saved_at', null);

        $this->edit('draft-message', $this->edited(values: ['saved_at' => '2026-12-03T09:15:42+00:00']))->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        $this->edit('draft-message', $this->edited())->assertOk()
            ->assertJsonPath('skill.description', 'Drafts a short message.')->assertJsonPath('skill.saved_at', '2026-12-03T09:15:42+00:00');
    }

    public function test_an_edit_with_problems_is_refused_under_each_field_and_writes_nothing(): void
    {
        $this->row('draft-message');
        $before = $this->skills();

        $this->edit('draft-message', $this->edited(values: ['description' => str_repeat('d', 1025), 'instructions' => ' ', 'tools' => null]))->assertStatus(422)->assertExactJson([
            'message' => 'The skill has problems.',
            'problems' => [
                'description' => ['description must be at most 1024 characters'],
                'instructions' => ['instructions must be a non-empty string'],
                'tools' => ['tools must be a list of tool names'],
            ],
        ]);
        // A tool unregistered since the page read the skill.
        $this->edit('draft-message', $this->edited(values: ['tools' => ['lookup', 'unregistered']]))->assertStatus(422)
            ->assertJsonPath('problems', ['tools' => ['no tool is registered as "unregistered"']]);

        $this->assertSame($before, $this->skills());
    }

    public function test_a_row_whose_stored_values_break_the_rule_is_edited_into_a_sound_one(): void
    {
        $this->row('draft-message', ['description' => '']);
        DB::connection(config('plexus.connection'))->table('plexus_skills')->where('name', 'draft-message')->update(['tools' => '"lookup"']);
        $this->getJson('/plexus/api/skills/draft-message')->assertJsonPath('skill.problem', 'description must be a non-empty string; tools must be a list of tool names');

        $this->edit('draft-message', $this->edited())->assertOk()->assertJsonPath('skill.problem', null)->assertJsonPath('skill.tools.0.name', 'lookup');
    }

    /** Only a host's own code can store such a name: no edit mends it, since a name is fixed, so it is not edited; it can be deleted. */
    public function test_a_row_whose_stored_name_breaks_the_rule_is_not_edited_whatever_the_body_and_can_be_deleted(): void
    {
        $this->row('Draft_Message');
        $this->row('123');
        $before = $this->skills();

        foreach (['Draft_Message' => self::NAME_RULE, '123' => 'name must not be digits only'] as $name => $sentence) {
            foreach ([$this->edited($name), [], $this->edited($name, ['description' => ''])] as $body) {
                $this->edit($name, $body)->assertStatus(422)
                    ->assertExactJson(['message' => 'The skill has problems.', 'problems' => ['name' => [$sentence]]]);
            }
        }
        $this->assertSame($before, $this->skills());

        $this->remove('Draft_Message')->assertOk()->assertExactJson(['deleted' => true]);
        $this->remove('123')->assertOk()->assertExactJson(['deleted' => true]);
        $this->assertSame([], $this->skills());
    }

    public function test_a_files_skill_is_not_edited_and_a_row_a_file_hides_is_not_either(): void
    {
        $this->file('drafting', "---\nname: draft-message\ndescription: Draft a message.\n---\nWrite briefly.\n");
        $this->file('plain-words', "No front matter.\n");
        $this->file('office-hours', "---\nname: office-hours\ndescription: Hours.\n---\nNine to five.\n");
        $this->row('draft-message', ['description' => 'The hidden row.']);
        $before = $this->skills();
        $body = ['description' => 'Mine.', 'instructions' => 'Mine.', 'tools' => [], 'saved_at' => null];

        $this->edit('draft-message', $body)->assertStatus(409)->assertExactJson(['message' => self::HIDDEN_ROW]);
        $this->edit('office-hours', $body)->assertStatus(409)->assertExactJson(['message' => self::FILES_SKILL]);
        $this->edit('plain-words', $body)->assertStatus(409)->assertExactJson(['message' => self::FILES_SKILL]);
        // Refused for what it is before its body is read.
        $this->edit('office-hours', [])->assertStatus(409)->assertExactJson(['message' => self::FILES_SKILL]);

        $this->assertSame($before, $this->skills());
    }

    public function test_an_edit_of_a_name_the_library_does_not_have_is_not_found(): void
    {
        $this->row('draft-message');
        $body = $this->edited();

        $this->edit('plain-words', $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        // Exactly the name: no other case.
        $this->edit('Draft-Message', $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $reads = $this->libraryReads(fn () => $this->edit(str_repeat('a', 256), $body)->assertNotFound()->assertExactJson(['message' => 'Not found.']));

        $this->assertSame(0, $reads);
        $this->assertSame('Drafts a message.', Skill::where('name', 'draft-message')->sole()->description);
    }

    public function test_an_edit_changes_no_row_of_another_table_and_the_versions_keep_their_copies(): void
    {
        $this->row('draft-message');
        $copy = ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []];
        $holder = $this->version(['draft-message' => $copy]);
        $before = $this->others();

        $this->edit('draft-message', $this->edited())->assertOk();

        $this->assertSame($before, $this->others());
        $this->assertSameStored(['draft-message' => $copy], $holder->fresh()->skills);
        $this->getJson('/plexus/api/versions/'.$holder->getKey())->assertJsonPath('version.held_skills.0.library', 'changed');
    }

    /**
     * Runs the request outside the test's own transaction, as a request runs, since a transaction is tried again only
     * when it is not inside another; the test's rows of plexus_skills are deleted after, and its transaction begun again.
     */
    private function atTheTopLevel(callable $request): mixed
    {
        $connection = DB::connection(config('plexus.connection'));
        $levels = $connection->transactionLevel();
        for ($i = 0; $i < $levels; $i++) {
            $connection->commit();
        }

        try {
            return $request();
        } finally {
            $connection->table('plexus_skills')->delete();
            for ($i = 0; $i < $levels; $i++) {
                $connection->beginTransaction();
            }
        }
    }

    /**
     * Throws SQLite's "database is locked" once, after the first statement of plexus_skills that starts with $verb has
     * run inside a transaction, as a second connection's write is refused while another holds the file; then runs
     * $meanwhile once the transaction is rolled back, as the other connection's save lands.
     */
    private function lockedOnce(string $verb, ?callable $meanwhile = null): object
    {
        $state = (object) ['thrown' => 0, 'attempts' => 0];
        $connection = DB::connection(config('plexus.connection'));
        DB::listen(function (QueryExecuted $query) use ($state, $verb, $connection) {
            $sql = strtolower(ltrim($query->sql));
            if (str_contains($sql, 'plexus_skills') && str_starts_with($sql, $verb) && $connection->transactionLevel() > 0) {
                $state->attempts++;
                if ($state->thrown === 0) {
                    $state->thrown++;
                    throw new QueryException($connection->getName(), $query->sql, $query->bindings, new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
                }
            }
        });
        Event::listen(TransactionRolledBack::class, function () use ($state, $meanwhile) {
            if ($state->thrown === 1 && $meanwhile !== null) {
                $state->thrown++;
                $meanwhile();
            }
        });

        return $state;
    }

    public function test_an_edit_refused_by_a_locked_database_is_tried_again_and_saved(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');

        [$response, $state, $stored] = $this->atTheTopLevel(function () {
            $this->row('draft-message');
            $body = $this->edited();
            Carbon::setTestNow('2026-12-03 09:16:00');
            $state = $this->lockedOnce('update');
            $response = $this->edit('draft-message', $body);

            return [$response, $state, $this->skills()];
        });

        $response->assertOk()->assertJsonPath('skill.description', 'Drafts a short message.');
        $this->assertSame([1, 2], [$state->thrown, $state->attempts]);
        $this->assertSame(['Drafts a short message.'], array_column($stored, 'description'));
    }

    public function test_an_edit_refused_by_a_locked_database_while_another_saves_is_tried_again_and_is_stale(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');

        [$response, $state, $stored] = $this->atTheTopLevel(function () {
            $this->row('draft-message');
            $body = $this->edited(values: ['description' => 'Mine.']);
            Carbon::setTestNow('2026-12-03 09:16:00');
            // The other page's save lands while this one waits.
            $state = $this->lockedOnce('update', fn () => DB::connection(config('plexus.connection'))->table('plexus_skills')
                ->where('name', 'draft-message')->update(['description' => 'Theirs.', 'updated_at' => '2026-12-03 09:15:59']));
            $response = $this->edit('draft-message', $body);

            return [$response, $state, $this->skills()];
        });

        $response->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        $this->assertSame(2, $state->thrown);
        $this->assertSame(['Theirs.'], array_column($stored, 'description'));
    }

    public function test_a_delete_refused_by_a_locked_database_is_tried_again(): void
    {
        [$response, $state, $stored] = $this->atTheTopLevel(function () {
            $this->row('draft-message');
            $state = $this->lockedOnce('delete');
            $response = $this->remove('draft-message');

            return [$response, $state, $this->skills()];
        });

        $response->assertOk()->assertExactJson(['deleted' => true]);
        $this->assertSame([1, 2], [$state->thrown, $state->attempts]);
        $this->assertSame([], $stored);
    }

    /** Two saves cannot both pass the time's check: the row is read for update, in the transaction that writes it. */
    public function test_the_check_and_the_write_of_an_edit_read_the_row_for_update_in_one_transaction(): void
    {
        $this->row('draft-message');
        $body = $this->edited();
        $connection = DB::connection(config('plexus.connection'));
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen, $connection) {
            if (str_contains($query->sql, 'plexus_skills')) {
                $seen[] = [$query->sql, $connection->transactionLevel()];
            }
        });
        $level = $connection->transactionLevel();

        $this->edit('draft-message', $body)->assertOk();

        $update = array_values(array_filter($seen, fn (array $one) => str_starts_with(strtolower($one[0]), 'update')));
        $this->assertCount(1, $update);
        $this->assertSame($level + 1, $update[0][1]);
        $locked = array_values(array_filter($seen, fn (array $one) => str_starts_with(strtolower($one[0]), 'select') && $one[1] === $level + 1));
        $this->assertNotEmpty($locked);
        if ($connection->getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', strtolower($locked[0][0]));
        }
    }

    #[DataProvider('notJson')]
    public function test_an_edit_not_sent_as_json_is_a_415_and_the_library_is_not_read(string $type, string $body): void
    {
        $this->row('draft-message');
        $before = $this->skills();

        $reads = $this->libraryReads(fn () => $this->send('PUT', '/plexus/api/skills/draft-message', $body, $type)
            ->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']));

        $this->assertSame(0, $reads);
        $this->assertSame($before, $this->skills());
    }

    public function test_one_who_may_only_view_is_refused_an_edit_and_without_the_token_it_is_a_419(): void
    {
        $this->row('draft-message');
        $before = $this->skills();
        $body = $this->edited();
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);

        $reads = $this->libraryReads(fn () => $this->edit('draft-message', $body)->assertForbidden());
        $this->app['env'] = 'production';
        $reads += $this->libraryReads(fn () => $this->edit('draft-message', $body)->assertStatus(419));

        $this->assertSame(0, $reads);
        $this->assertSame($before, $this->skills());
    }

    public function test_without_the_skills_table_an_edit_is_refused_with_a_sentence_never_an_error(): void
    {
        $response = $this->withoutSkillsTable(fn () => $this->edit('draft-message', ['description' => 'x', 'instructions' => 'y', 'saved_at' => null]));

        $response->assertStatus(409)->assertExactJson(['message' => self::NO_TABLE]);
    }

    // A delete

    private function remove(string $name)
    {
        return $this->deleteJson('/plexus/api/skills/'.$name);
    }

    /** A skill made again under a name in the stored second of the one deleted: the page that read the first holds its id. */
    private function madeAgainInTheSameSecond(): array
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $first = $this->create($this->skill(['description' => 'The first.']))->assertCreated()->json('skill');
        $this->remove('draft-message')->assertOk();
        $second = $this->create($this->skill(['description' => 'The second.']))->assertCreated()->json('skill');

        $this->assertSame($first['saved_at'], $second['saved_at']);
        $this->assertNotSame($first['id'], $second['id']);

        return [$first, $second];
    }

    public function test_the_skill_answer_carries_the_rows_id_and_a_file_skill_has_none(): void
    {
        $this->file('from-file', "---\nname: from-file\ndescription: Read from a file.\n---\nBe brief.\n");
        $answer = $this->create($this->skill())->assertCreated()->json('skill');

        $this->assertSame(Skill::where('name', 'draft-message')->sole()->getKey(), $answer['id']);
        $this->assertSame($answer['id'], $this->getJson('/plexus/api/skills/draft-message')->json('skill.id'));
        $this->getJson('/plexus/api/skills/from-file')->assertOk()->assertJsonPath('skill.id', null);
        $this->assertSame([$answer['id'], null], array_column($this->getJson('/plexus/api/skills')->json('skills'), 'id'));
    }

    public function test_an_edit_with_the_id_of_a_row_made_again_in_the_same_second_is_stale_and_writes_nothing(): void
    {
        [$first, $second] = $this->madeAgainInTheSameSecond();
        $stored = $this->skills();

        $this->edit('draft-message', [...$this->edited(values: ['saved_at' => $first['saved_at']]), 'id' => $first['id']])
            ->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame($stored, $this->skills());
        $this->assertSame('The second.', Skill::where('name', 'draft-message')->sole()->description);
        $this->edit('draft-message', [...$this->edited(), 'id' => $second['id']])->assertOk();
    }

    public function test_an_edit_without_the_id_is_as_it_was_and_passes_in_the_same_second(): void
    {
        $this->madeAgainInTheSameSecond();

        $this->edit('draft-message', $this->edited(values: ['description' => 'Without an id.']))->assertOk();

        $this->assertSame('Without an id.', Skill::where('name', 'draft-message')->sole()->description);
    }

    public function test_a_delete_with_the_id_of_a_row_made_again_in_the_same_second_is_stale_and_deletes_nothing(): void
    {
        [$first, $second] = $this->madeAgainInTheSameSecond();

        $this->deleteJson('/plexus/api/skills/draft-message', ['id' => $first['id']])->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame(['The second.'], array_column($this->skills(), 'description'));
        $this->deleteJson('/plexus/api/skills/draft-message', ['id' => $second['id']])->assertOk()->assertExactJson(['deleted' => true]);
        $this->assertSame([], $this->skills());
    }

    public function test_a_delete_without_the_id_is_as_it_was(): void
    {
        $this->madeAgainInTheSameSecond();

        $this->remove('draft-message')->assertOk()->assertExactJson(['deleted' => true]);

        $this->assertSame([], $this->skills());
    }

    public function test_a_skill_is_deleted_and_the_library_no_longer_lists_it(): void
    {
        $this->row('draft-message');
        $this->row('plain-words');

        $this->remove('draft-message')->assertOk()->assertExactJson(['deleted' => true]);

        $this->assertSame(['plain-words'], array_column($this->skills(), 'name'));
        $this->getJson('/plexus/api/skills/draft-message')->assertNotFound();
        $this->assertSame(['plain-words'], array_column($this->getJson('/plexus/api/skills')->json('skills'), 'name'));
    }

    /** Through the real caller and the SDK's gateway, a fake of the provider's HTTP behind it: no request leaves. */
    public function test_a_version_that_held_a_deleted_skill_runs_and_the_model_is_sent_the_versions_own_text(): void
    {
        config(['ai.providers.anthropic.key' => null]);
        $this->create($this->skill(['instructions' => "The library's text.", 'tools' => []]))->assertCreated();
        $registry = $this->app->make(Registry::class);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'ask', 'type' => 'agent', 'config' => ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'instructions' => 'Be brief.', 'skills' => ['draft-message'], 'max_steps' => 2]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $registry);
        $copy = ['description' => 'Drafts a message to a customer.', 'instructions' => "The version's own text.", 'tools' => []];
        $version = Version::draft(Flow::create(['slug' => 'held', 'name' => 'Held']), $graph, skills: ['draft-message' => $copy]);

        $this->remove('draft-message')->assertOk();
        $this->getJson('/plexus/api/skills/draft-message')->assertNotFound();

        $reply = fn (array $content, string $stop) => [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5-20261001',
            'content' => $content, 'stop_reason' => $stop, 'usage' => ['input_tokens' => 20, 'output_tokens' => 5],
        ];
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($reply([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'LoadSkill', 'input' => ['name' => 'draft-message']]], 'tool_use'))
            ->push($reply([['type' => 'text', 'text' => 'Dear Ann.']], 'end_turn')),
        ]);

        $run = $this->app->make(Interpreter::class)->run($version->fresh(), ['text' => 'Write to Ann.'], null, 'chat');

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSameStored(['draft-message' => $copy], $version->fresh()->skills);
        $bodies = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
        $this->assertCount(2, $bodies);
        $this->assertStringContainsString(
            json_encode("<skill_content name=\"draft-message\">\nThe version's own text.\n</skill_content>", JSON_UNESCAPED_SLASHES),
            json_encode($bodies[1]['messages'], JSON_UNESCAPED_SLASHES),
        );
        $this->assertStringNotContainsString("The library's text.", json_encode($bodies->all()));
    }

    public function test_the_versions_that_held_a_deleted_skill_keep_their_copies_and_say_it_is_missing(): void
    {
        $this->row('draft-message');
        $copy = ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []];
        $holder = $this->version(['draft-message' => $copy]);
        $other = $this->version(['draft-message' => [...$copy, 'instructions' => 'An older text.']], 'other');
        $this->getJson('/plexus/api/versions/'.$holder->getKey())->assertJsonPath('version.held_skills.0.library', 'same');
        $before = $this->others();

        $this->remove('draft-message')->assertOk();

        $this->assertSame($before, $this->others());
        $this->assertSameStored(['draft-message' => $copy], $holder->fresh()->skills);
        foreach ([$holder, $other] as $version) {
            $this->getJson('/plexus/api/versions/'.$version->getKey())->assertJsonPath('version.held_skills.0.library', 'missing');
        }
    }

    public function test_a_row_a_file_hides_is_deleted_and_the_files_skill_is_left_as_it_was(): void
    {
        $this->file('drafting', "---\nname: draft-message\ndescription: Draft a message.\n---\nWrite briefly.\n");
        $this->row('draft-message', ['description' => 'The hidden row.']);
        $file = $this->getJson('/plexus/api/skills/draft-message')->json('skill');

        $this->remove('draft-message')->assertOk()->assertExactJson(['deleted' => true]);

        $this->assertSame([], $this->skills());
        $this->assertSame($file, $this->getJson('/plexus/api/skills/draft-message')->json('skill'));
        $this->assertSame([['draft-message', 'files', false]], array_map(
            fn (array $skill) => [$skill['name'], $skill['origin'], $skill['hidden']],
            $this->getJson('/plexus/api/skills')->json('skills'),
        ));
        // Only a file has the name now.
        $this->remove('draft-message')->assertStatus(409)->assertExactJson(['message' => self::FILES_SKILL]);
    }

    public function test_a_files_skill_is_not_deleted_whether_it_is_sound_or_not(): void
    {
        $this->file('drafting', "---\nname: draft-message\ndescription: Draft a message.\n---\nWrite briefly.\n");
        $this->file('plain-words', "No front matter.\n");
        $this->row('office-hours');

        $this->remove('draft-message')->assertStatus(409)->assertExactJson(['message' => self::FILES_SKILL]);
        $this->remove('plain-words')->assertStatus(409)->assertExactJson(['message' => self::FILES_SKILL]);

        $this->assertSame(['office-hours'], array_column($this->skills(), 'name'));
        $this->assertSame(['draft-message', 'office-hours', 'plain-words'], array_column($this->getJson('/plexus/api/skills')->json('skills'), 'name'));
    }

    public function test_a_row_whose_stored_values_break_the_rule_is_deleted(): void
    {
        $this->row('draft-message', ['description' => '']);

        $this->remove('draft-message')->assertOk()->assertExactJson(['deleted' => true]);

        $this->assertSame([], $this->skills());
    }

    public function test_a_delete_of_a_name_the_library_does_not_have_is_not_found(): void
    {
        $this->row('draft-message');

        $this->remove('plain-words')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->remove('Draft-Message')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $reads = $this->libraryReads(fn () => $this->remove(str_repeat('a', 256))->assertNotFound()->assertExactJson(['message' => 'Not found.']));

        $this->assertSame(0, $reads);
        $this->assertSame(['draft-message'], array_column($this->skills(), 'name'));
    }

    public function test_a_delete_needs_no_body_and_one_sent_as_json_is_not_read(): void
    {
        $this->row('draft-message');
        $this->row('plain-words');

        $this->call('DELETE', '/plexus/api/skills/draft-message', [], [], [], ['HTTP_ACCEPT' => 'application/json'])->assertOk();
        $this->send('DELETE', '/plexus/api/skills/plain-words', '{"name": "other"}')->assertOk();

        $this->assertSame([], $this->skills());
    }

    #[DataProvider('bodiesThatDoNotParse')]
    public function test_a_delete_with_a_body_that_cannot_be_read_as_json_deletes_nothing_and_says_so(string $body): void
    {
        // Fails without: the body is read as one without an id and the row is deleted (200)
        $this->row('draft-message');

        $reads = $this->libraryReads(fn () => $this->send('DELETE', '/plexus/api/skills/draft-message', $body)
            ->assertStatus(422)->assertExactJson(['message' => 'The body could not be read as JSON: nothing was deleted.']));

        $this->assertSame(0, $reads);
        $this->assertSame(['draft-message'], array_column($this->skills(), 'name'));
    }

    public static function bodiesThatDoNotParse(): array
    {
        return [
            'cut short' => ['{"id": 5'],
            'text' => ['not json'],
            'deeper than the routes read' => [str_repeat('{"a":', 65).'1'.str_repeat('}', 65)],
            'a NUL byte' => ["\0"],
            'a NUL byte among spaces' => [" \0 "],
        ];
    }

    #[DataProvider('bodiesThatAreNoObject')]
    public function test_a_delete_with_json_that_is_no_object_deletes_as_before(string $body): void
    {
        // A guard: this passes at once; JSON that is no object is still read as a body without an id.
        $this->row('draft-message');

        $this->send('DELETE', '/plexus/api/skills/draft-message', $body)->assertOk()->assertExactJson(['deleted' => true]);

        $this->assertSame([], $this->skills());
    }

    public static function bodiesThatAreNoObject(): array
    {
        return [
            'a list' => ['[]'],
            'a list of one' => ['[{"id": 5}]'],
            'null' => ['null'],
            'a number' => ['1'],
            'a string' => ['"x"'],
            'true' => ['true'],
            'only whitespace' => ["  \n"],
            'false' => ['false'],
            'an empty object' => ['{}'],
        ];
    }

    public function test_a_delete_with_a_body_that_cannot_be_read_is_refused_before_the_table_is_asked(): void
    {
        // A guard: this passes at once; the body is judged before the table is asked and before the name's length is,
        // so neither the 409 of the missing table nor the 404 of a long name is answered.
        $message = ['message' => 'The body could not be read as JSON: nothing was deleted.'];

        $this->withoutSkillsMigration(fn () => $this->send('DELETE', '/plexus/api/skills/draft-message', '{"id": 5'))
            ->assertStatus(422)->assertExactJson($message);

        $this->send('DELETE', '/plexus/api/skills/'.str_repeat('a', 256), '{"id": 5')
            ->assertStatus(422)->assertExactJson($message);
    }

    #[DataProvider('notJson')]
    public function test_a_delete_with_a_body_not_sent_as_json_is_a_415_and_the_library_is_not_read(string $type, string $body): void
    {
        $this->row('draft-message');

        $reads = $this->libraryReads(fn () => $this->send('DELETE', '/plexus/api/skills/draft-message', $body, $type)
            ->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']));

        $this->assertSame(0, $reads);
        $this->assertSame(['draft-message'], array_column($this->skills(), 'name'));
    }

    public function test_one_who_may_only_view_is_refused_a_delete_and_without_the_token_it_is_a_419(): void
    {
        $this->row('draft-message');
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);

        $reads = $this->libraryReads(fn () => $this->remove('draft-message')->assertForbidden());
        $this->app['env'] = 'production';
        $reads += $this->libraryReads(fn () => $this->remove('draft-message')->assertStatus(419));

        $this->assertSame(0, $reads);
        $this->assertSame(['draft-message'], array_column($this->skills(), 'name'));
    }

    /** The row is read for update and deleted in the one transaction. */
    public function test_a_delete_reads_the_row_for_update_and_deletes_it_in_one_transaction(): void
    {
        $this->row('draft-message');
        $connection = DB::connection(config('plexus.connection'));
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen, $connection) {
            if (str_contains($query->sql, 'plexus_skills')) {
                $seen[] = [strtolower($query->sql), $connection->transactionLevel()];
            }
        });
        $level = $connection->transactionLevel();

        $this->remove('draft-message')->assertOk();

        $inside = array_values(array_filter($seen, fn (array $one) => $one[1] === $level + 1));
        $this->assertStringStartsWith('select', $inside[0][0]);
        if ($connection->getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', $inside[0][0]);
        }
        $this->assertCount(1, array_filter($inside, fn (array $one) => str_starts_with($one[0], 'delete')));
    }

    public function test_without_the_skills_table_a_delete_is_refused_with_a_sentence_never_an_error(): void
    {
        $response = $this->withoutSkillsMigration(fn () => $this->remove('draft-message'));

        $response->assertStatus(409)->assertExactJson(['message' => self::NO_TABLE]);
    }
}
