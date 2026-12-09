<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\Resources\SkillResource;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\WithoutCopiesMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\VersionCopies;

class SkillsEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WithoutCopiesMigration;
    use WithoutForeignKeys;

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
        $this->base = sys_get_temp_dir().'/plexus-skills-endpoint-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$this->base]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    private function file(string $directory, string $content, ?string $base = null): void
    {
        File::ensureDirectoryExists(($base ?? $this->base).'/'.$directory);
        file_put_contents(($base ?? $this->base).'/'.$directory.'/SKILL.md', $content);
    }

    private function row(string $name, array $values = []): Skill
    {
        return Skill::create(['name' => $name, 'description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => [], ...$values]);
    }

    /** @return array{description: string, instructions: string, tools: list<string>} */
    private function copy(string $instructions = 'Write it short.', array $tools = [], string $description = 'Drafts a message.'): array
    {
        return ['description' => $description, 'instructions' => $instructions, 'tools' => $tools];
    }

    /** The fixture imported as a flow of this slug and name, its version holding these stored skills as given. */
    private function version(mixed $skills, string $slug = 'decide', string $name = 'Decide, then act'): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow'] = ['slug' => $slug, 'name' => $name];
        // Other instructions make another content, so the import drafts the flow's next version.
        $file['version']['graph']['nodes'][1]['config']['instructions'] .= ' ('.(Version::query()->count() + 1).')';
        $version = $this->app->make(Plexus::class)->import($file);
        DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())
            ->update(['skills' => $skills === null || is_string($skills) ? $skills : json_encode($skills)]);
        // The write is by query, so the version's rows are written again.
        VersionCopies::rebuild();

        return $version->fresh();
    }

    /**
     * How many reads of the rows of plexus_skills the request made, of plexus_versions, of plexus_flows and of
     * plexus_version_copies (a join is not a read `from` the table it joins). The schema's question the library asks
     * inside the test's transaction is not a read of the rows.
     */
    private function counted(callable $request): array
    {
        $connection = DB::connection(config('plexus.connection'));
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $request();
        $queries = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();

        return [
            count(array_filter($queries, fn (string $sql) => preg_match('/\bfrom\s+[`"]?plexus_skills\b/i', $sql) === 1)),
            count(array_filter($queries, fn (string $sql) => preg_match('/\bfrom\s+[`"]?plexus_versions\b/i', $sql) === 1)),
            count(array_filter($queries, fn (string $sql) => preg_match('/\bfrom\s+[`"]?plexus_flows\b/i', $sql) === 1)),
            count(array_filter($queries, fn (string $sql) => preg_match('/\bfrom\s+[`"]?plexus_version_copies\b/i', $sql) === 1)),
        ];
    }

    public function test_the_library_lists_every_skill_in_its_order_with_what_the_page_shows(): void
    {
        Carbon::setTestNow('2026-12-02 14:20:00');
        $this->file('drafting', "---\nname: draft-message\ndescription: Draft a message to a customer.\ntools:\n  - send_message\n---\nWrite briefly.\n");
        $this->file('broken', "No front matter.\n");
        // Hidden by the file of its name.
        $this->row('draft-message', ['description' => 'The row of the name.', 'author' => 'ada@example.com']);
        $this->row('plain-words', ['description' => 'Says it plainly.', 'tools' => ['lookup'], 'author' => 'ada@example.com']);
        $this->row('odd-tools', ['author' => null]);
        DB::connection(config('plexus.connection'))->table('plexus_skills')->where('name', 'odd-tools')->update(['tools' => '"lookup"']);

        $response = $this->getJson('/plexus/api/skills')->assertOk();

        $this->assertSame(['skills', 'paths', 'can', 'actor'], array_keys($response->json()));
        $real = realpath($this->base);
        $none = ['versions' => 0, 'flows' => 0, 'flow' => null, 'older' => 0];
        $id = Skill::query()->pluck('id', 'name');
        $this->assertSame([
            [
                'id' => null, 'name' => 'broken', 'description' => '', 'origin' => 'files', 'tools' => [],
                'problem' => 'SKILL.md must begin with front matter between two lines of ---', 'hidden' => false, 'openable' => true,
                'author' => null, 'saved_at' => null, 'path' => $real.'/broken/SKILL.md', 'held' => $none,
            ],
            [
                'id' => null, 'name' => 'draft-message', 'description' => 'Draft a message to a customer.', 'origin' => 'files', 'tools' => ['send_message'],
                'problem' => null, 'hidden' => false, 'openable' => true, 'author' => null, 'saved_at' => null, 'path' => $real.'/drafting/SKILL.md', 'held' => $none,
            ],
            [
                'id' => $id['draft-message'], 'name' => 'draft-message', 'description' => 'The row of the name.', 'origin' => 'database', 'tools' => [],
                'problem' => null, 'hidden' => true, 'openable' => false, 'author' => 'ada@example.com', 'saved_at' => '2026-12-02T14:20:00+00:00', 'path' => null, 'held' => $none,
            ],
            [
                'id' => $id['odd-tools'], 'name' => 'odd-tools', 'description' => 'Drafts a message.', 'origin' => 'database', 'tools' => [],
                'problem' => 'tools must be a list of tool names', 'hidden' => false, 'openable' => true, 'author' => null, 'saved_at' => '2026-12-02T14:20:00+00:00', 'path' => null, 'held' => $none,
            ],
            [
                'id' => $id['plain-words'], 'name' => 'plain-words', 'description' => 'Says it plainly.', 'origin' => 'database', 'tools' => ['lookup'],
                'problem' => null, 'hidden' => false, 'openable' => true, 'author' => 'ada@example.com', 'saved_at' => '2026-12-02T14:20:00+00:00', 'path' => null, 'held' => $none,
            ],
        ], $response->json('skills'));
        $this->assertSame([$this->base], $response->json('paths'));
    }

    public function test_a_directory_whose_name_is_not_utf_8_is_listed_with_its_name_cleaned(): void
    {
        // A Latin-1 é: the directory's name, so the path and the sentence of the later file of its name hold it.
        $this->file("caf\xE9", "---\nname: draft-message\ndescription: The first.\n---\nOne.");
        $this->file('zz', "---\nname: draft-message\ndescription: The second.\n---\nTwo.");
        if (! is_file($this->base."/caf\xE9/SKILL.md")) {
            $this->markTestSkipped('This filesystem cannot hold a name that is not UTF-8.');
        }

        $skills = $this->getJson('/plexus/api/skills')->assertOk()->json('skills');

        $this->assertSame($this->base.'/caf?/SKILL.md', $skills[0]['path']);
        $this->assertSame('name "draft-message" is taken by the SKILL.md in '.$this->base.'/caf?, which is read first', $skills[1]['problem']);
    }

    public function test_a_path_under_the_applications_base_is_shown_relative_to_it(): void
    {
        $directory = 'plexus-skills-endpoint-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [base_path($directory), 7]]);
        $this->file('drafting', "---\nname: draft-message\ndescription: Draft a message.\n---\nWrite briefly.\n", base_path($directory));

        try {
            $response = $this->getJson('/plexus/api/skills')->assertOk();
        } finally {
            File::deleteDirectory(base_path($directory));
        }

        $this->assertSame($directory.'/drafting/SKILL.md', $response->json('skills.0.path'));
        // A path that is not text is not a directory: it is not named.
        $this->assertSame([$directory], $response->json('paths'));
    }

    public function test_a_path_reached_through_a_link_is_shown_as_configured_and_beside_its_directory_the_same_way(): void
    {
        // A link under the application's base to a directory outside it, and a link outside it.
        $this->file('drafting', "---\nname: draft-message\ndescription: Draft a message.\n---\nWrite briefly.\n");
        $link = 'plexus-skills-link-'.bin2hex(random_bytes(4));
        symlink($this->base, base_path($link));
        symlink($this->base, $this->base.'-link');
        config(['plexus.skills.paths' => [base_path($link)]]);

        try {
            $inside = $this->getJson('/plexus/api/skills')->assertOk();
            config(['plexus.skills.paths' => [$this->base.'-link']]);
            $outside = $this->getJson('/plexus/api/skills')->assertOk();
        } finally {
            unlink(base_path($link));
            unlink($this->base.'-link');
        }

        $this->assertSame($link.'/drafting/SKILL.md', $inside->json('skills.0.path'));
        $this->assertSame([$link], $inside->json('paths'));
        $this->assertSame($this->base.'-link/drafting/SKILL.md', $outside->json('skills.0.path'));
        $this->assertSame([$this->base.'-link'], $outside->json('paths'));
    }

    public function test_a_directory_the_config_names_twice_is_named_once(): void
    {
        // Again, with a trailing slash, through a link, as the library reads it once; and one that does not exist, twice.
        File::ensureDirectoryExists($this->base);
        symlink($this->base, $this->base.'-link');
        config(['plexus.skills.paths' => [$this->base, $this->base.'/', $this->base.'-link', $this->base.'-none', $this->base.'-none/']]);

        try {
            $paths = $this->getJson('/plexus/api/skills')->assertOk()->json('paths');
        } finally {
            unlink($this->base.'-link');
        }

        $this->assertSame([$this->base, $this->base.'-none'], $paths);
    }

    public function test_held_counts_the_versions_that_hold_the_name_their_flows_and_the_copies_older_than_the_library(): void
    {
        $this->row('draft-message');
        $this->row('plain-words');
        $this->row('alone');
        $this->version(['draft-message' => $this->copy(), 'plain-words' => $this->copy()]);
        $this->version(['draft-message' => $this->copy('An older text.')]);
        $this->version(['plain-words' => $this->copy(tools: ['lookup'])], 'other', 'Another flow');

        $held = collect($this->getJson('/plexus/api/skills')->assertOk()->json('skills'))->pluck('held', 'name')->all();

        $this->assertSame([
            'alone' => ['versions' => 0, 'flows' => 0, 'flow' => null, 'older' => 0],
            'draft-message' => ['versions' => 2, 'flows' => 1, 'flow' => 'Decide, then act', 'older' => 1],
            'plain-words' => ['versions' => 2, 'flows' => 2, 'flow' => null, 'older' => 1],
        ], $held);
    }

    public function test_a_copy_differing_in_description_or_in_the_order_of_its_tools_is_older(): void
    {
        $this->row('draft-message', ['tools' => ['a', 'b']]);
        $this->version(['draft-message' => $this->copy(tools: ['a', 'b'])]);
        $this->version(['draft-message' => $this->copy(tools: ['b', 'a'])]);
        $this->version(['draft-message' => $this->copy(tools: ['a', 'b'], description: 'Another line.')]);

        $this->getJson('/plexus/api/skills')->assertOk()
            ->assertJsonPath('skills.0.held', ['versions' => 3, 'flows' => 1, 'flow' => 'Decide, then act', 'older' => 2]);
    }

    public function test_an_odd_stored_copy_is_held_and_older_and_odd_stored_skills_hold_nothing(): void
    {
        $this->row('draft-message');
        // A copy that is not an object, and one that lacks its keys: held, and not the library's text.
        $this->version(['draft-message' => 'odd']);
        $this->version(['draft-message' => ['instructions' => 5]]);
        // A list, a string, JSON's null, and an empty map hold no skill.
        $this->version(['draft-message']);
        $this->version('"draft-message"');
        $this->version('null');
        $this->version('{}');

        $this->getJson('/plexus/api/skills')->assertOk()
            ->assertJsonPath('skills.0.held', ['versions' => 2, 'flows' => 1, 'flow' => 'Decide, then act', 'older' => 2]);
    }

    public function test_a_hidden_row_and_a_file_with_a_problem_are_weighed_against_the_first_listed_under_the_name(): void
    {
        $this->file('drafting', "---\nname: draft-message\n---\nThe file's text.");
        $this->row('draft-message', ['description' => 'The row of the name.', 'instructions' => 'The row\'s text.']);
        $this->version(['draft-message' => ['description' => '', 'instructions' => "The file's text.", 'tools' => []]]);
        $this->version(['draft-message' => $this->copy('The row\'s text.', description: 'The row of the name.')]);

        $skills = $this->getJson('/plexus/api/skills')->assertOk()->json('skills');

        $this->assertSame([['files', false], ['database', true]], array_map(fn (array $skill) => [$skill['origin'], $skill['hidden']], $skills));
        $this->assertSame(['versions' => 2, 'flows' => 1, 'flow' => 'Decide, then act', 'older' => 1], $skills[0]['held']);
        $this->assertSame($skills[0]['held'], $skills[1]['held']);
    }

    public function test_an_empty_library_is_no_skill_and_reads_no_version(): void
    {
        $this->version(['draft-message' => $this->copy()]);

        [$skills, $versions, , $copies] = $this->counted(fn () => $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('skills', []));

        $this->assertSame([1, 0, 0], [$skills, $versions, $copies]);
    }

    public function test_names_that_differ_only_by_case_or_a_trailing_blank_are_held_apart(): void
    {
        // Fails without: cast(name as binary) in the grouped join (on MySQL and MariaDB, where the collation joins
        // `FAQ` and `faq ` to `faq`); the PHP re-filter then keeps the rows of exactly the name.
        // A pin, on SQLite and PostgreSQL: their comparison is by bytes, so grouping lower(name) is what would break it.
        $driver = DB::connection(config('plexus.connection'))->getDriverName();
        $this->row('faq');
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            // utf8mb4_unicode_ci: the unique name refuses a name that equals another by case or by a trailing blank, so
            // the library lists `faq` alone; a version's JSON keys are compared by nobody's collation, so versions hold all three.
            foreach (['FAQ', 'faq '] as $name) {
                try {
                    $this->row($name);
                    $this->fail("The row of {$name} was not refused: the collation is not what this test says.");
                } catch (QueryException) {
                    $this->addToAssertionCount(1);
                }
            }
            $listed = ['faq'];
        } else {
            $this->row('FAQ');
            $this->row('faq ');
            $listed = ['FAQ', 'faq', 'faq '];
        }
        // Each name is held by two versions: one with the library's text and one with another.
        $same = $this->version(['faq' => $this->copy(), 'FAQ' => $this->copy(), 'faq ' => $this->copy()]);
        $older = $this->version(['faq' => $this->copy('An older text.'), 'FAQ' => $this->copy('An older text.'), 'faq ' => $this->copy('An older text.')]);

        $skills = $this->getJson('/plexus/api/skills')->assertOk()->json('skills');

        $this->assertEqualsCanonicalizing($listed, array_column($skills, 'name'));
        foreach ($skills as $skill) {
            $this->assertSame(['versions' => 2, 'flows' => 1, 'flow' => 'Decide, then act', 'older' => 1], $skill['held'], $skill['name']);
        }
        $this->getJson('/plexus/api/skills/faq')->assertOk()
            ->assertJsonPath('skill.held', ['versions' => 2, 'flows' => 1, 'flow' => 'Decide, then act', 'older' => 1])
            ->assertJsonPath('skill.versions.0.id', $older->getKey())
            ->assertJsonPath('skill.versions.1.id', $same->getKey())
            ->assertJsonCount(2, 'skill.versions');
    }

    public function test_before_the_copies_migration_no_version_holds_and_the_page_answers(): void
    {
        // Fails without: the here() check before the join
        $this->row('draft-message');
        $this->version(['draft-message' => $this->copy('An older text.')]);

        $this->withoutCopiesMigration(function () {
            $counted = $this->counted(function () use (&$list, &$one) {
                $list = $this->getJson('/plexus/api/skills');
                $one = $this->getJson('/plexus/api/skills/draft-message');
            });

            $list->assertOk()->assertJsonPath('skills.0.held', ['versions' => 0, 'flows' => 0, 'flow' => null, 'older' => 0]);
            $one->assertOk()->assertJsonPath('skill.versions', [])
                ->assertJsonPath('skill.held', ['versions' => 0, 'flows' => 0, 'flow' => null, 'older' => 0]);
            // The library's own two reads, and no other.
            $this->assertSame([2, 0, 0, 0], $counted);
        });
    }

    public function test_a_version_written_by_query_after_the_rows_is_counted_once_plexus_copies_has_run(): void
    {
        // A pin: the pages read the table, not the versions (tried on SQLite by weighing each copy by the version's stored JSON in SkillResource::heldByName() in place of the table's digest: red at the first assertion, older 1 where 0 is said).
        $this->row('draft-message');
        $version = $this->version(['draft-message' => $this->copy()]);
        DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())
            ->update(['skills' => json_encode(['draft-message' => $this->copy('An older text.')])]);

        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('skills.0.held.older', 0);

        $this->artisan('plexus:copies')->assertExitCode(0);

        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('skills.0.held.older', 1);
    }

    public function test_the_list_reads_the_library_once_and_the_copies_once_whatever_the_number_of_versions_or_flows(): void
    {
        // Fails without: the join in SkillResource::heldByName() (the list) and SkillResource::holdersOf() (one skill)
        $this->row('draft-message');
        $this->row('plain-words');
        foreach (range(1, 4) as $i) {
            $this->version(['draft-message' => $this->copy("Text {$i}."), 'plain-words' => $this->copy()], "flow-{$i}", "Flow {$i}");
        }

        // The library once and one read of the copies, joined to the versions and their flows, whatever the number of either:
        // [rows of plexus_skills, `from plexus_versions`, `from plexus_flows`, `from plexus_version_copies`].
        $this->assertSame([1, 0, 0, 1], $this->counted(fn () => $this->getJson('/plexus/api/skills')->assertOk()));
        $this->assertSame([1, 0, 0, 1], $this->counted(fn () => $this->getJson('/plexus/api/skills/draft-message')->assertOk()));
    }

    public function test_the_joins_select_only_the_columns_the_answers_need(): void
    {
        // A pin: the select lists of the two joins, SkillResource::heldByName() (the list) and SkillResource::holdersOf()
        // (one skill); a column more, plexus_versions.* or a version's skills, knowledge or graph, would be read for
        // nothing (tried by hand: plexus_versions.graph added to each select, both seen red).
        $this->row('draft-message');
        $this->version(['draft-message' => $this->copy()]);

        $reads = [];
        $watching = true;
        DB::listen(function ($query) use (&$reads, &$watching) {
            // The schema's question whether the table is there is not a read of its rows: a read of them is a join.
            if ($watching && preg_match('/\bplexus_version_copies\b/i', $query->sql) === 1 && preg_match('/\bjoin\b/i', $query->sql) === 1) {
                $reads[] = $query->sql;
            }
        });
        try {
            $this->getJson('/plexus/api/skills')->assertOk();
            $this->getJson('/plexus/api/skills/draft-message')->assertOk();
        } finally {
            $watching = false;
        }

        // The list's read and the page's, each with its select list as it is, quotes taken away. On MySQL and MariaDB the
        // list selects the name as bytes, `cast(... as binary)`, which the other drivers select as it is.
        $selects = array_map(fn (string $sql) => preg_match('/^select (.+?) from /i', str_replace(['`', '"'], '', $sql), $found) === 1 ? $found[1] : $sql, $reads);
        $bytes = in_array(DB::connection(config('plexus.connection'))->getDriverName(), ['mysql', 'mariadb'], true);
        $this->assertSame([
            ($bytes ? 'cast(plexus_version_copies.name as binary)' : 'plexus_version_copies.name').' as copy_name, plexus_version_copies.digest as copy_digest, plexus_flows.id as flow_id, plexus_flows.name as flow_name, count(*) as copies',
            'plexus_versions.id, plexus_versions.number, plexus_versions.hash, plexus_versions.state, plexus_flows.id as flow_id, plexus_flows.slug as flow_slug, plexus_flows.name as flow_name, plexus_version_copies.name as copy_name, plexus_version_copies.digest as copy_digest',
        ], $selects);
    }

    public function test_a_hundred_and_fifty_versions_are_read_in_one_join_and_answered_the_same(): void
    {
        $this->row('draft-message');
        $first = $this->version(['draft-message' => $this->copy()]);
        // 149 more versions of the same flow, written as rows: 150 in all.
        $connection = DB::connection(config('plexus.connection'));
        $row = (array) $connection->table('plexus_versions')->where('id', $first->getKey())->first();
        unset($row['id']);
        foreach (range(2, 150) as $number) {
            $connection->table('plexus_versions')->insert([
                ...$row,
                'number' => $number,
                'hash' => hash('sha256', (string) $number),
                'skills' => json_encode(['draft-message' => $this->copy($number % 2 === 0 ? 'An older text.' : 'Write it short.')]),
            ]);
        }

        // The 149 were written by query: their rows are written.
        VersionCopies::rebuild();

        [$skills, $versions, $flows, $copies] = $this->counted(function () use (&$listed, &$one) {
            $listed = $this->getJson('/plexus/api/skills')->assertOk()->json('skills.0.held');
            $one = $this->getJson('/plexus/api/skills/draft-message')->assertOk()->json('skill');
        });

        // Two requests: each reads the library once and the copies once, joined to the versions and the flows.
        $this->assertSame([2, 0, 0, 2], [$skills, $versions, $flows, $copies]);
        $this->assertSame(['versions' => 150, 'flows' => 1, 'flow' => 'Decide, then act', 'older' => 75], $listed);
        $this->assertSame($listed, $one['held']);
        $this->assertSame(range(150, 1), array_column($one['versions'], 'number'));
        $this->assertSame(75, count(array_filter($one['versions'], fn (array $version) => $version['same'])));
    }

    public function test_without_the_skills_migration_the_library_is_empty_and_a_skill_is_not_found(): void
    {
        $this->file('drafting', "---\nname: draft-message\ndescription: Draft a message.\n---\nWrite briefly.\n");

        [$list, $one] = $this->withoutSkillsMigration(fn () => [
            $this->getJson('/plexus/api/skills'),
            $this->getJson('/plexus/api/skills/draft-message'),
        ]);

        $list->assertOk()->assertJsonPath('skills', []);
        $one->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    public function test_one_skill_is_read_with_its_instructions_its_tools_described_and_the_versions_that_hold_it(): void
    {
        Carbon::setTestNow('2026-12-02 14:20:00');
        $registry = $this->app->make(Registry::class);
        $registry->tool('lookup', LookupTool::class);
        $registry->tool('broken', fn () => throw new \RuntimeException('cannot be made here'));
        $this->row('draft-message', ['instructions' => "<b>Write</b> it short.\nThen stop.", 'tools' => ['lookup', 'broken', 'gone'], 'author' => 'ada@example.com']);
        $older = $this->version(['draft-message' => $this->copy()]);
        $same = $this->version(['draft-message' => $this->copy("<b>Write</b> it short.\nThen stop.", ['lookup', 'broken', 'gone'])]);
        Flow::where('slug', 'decide')->update(['active_version_id' => $older->getKey()]);
        DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $older->getKey())->update(['state' => 'active']);
        $other = $this->version(['draft-message' => $this->copy()], 'other', 'Another flow');
        $this->version(['plain-words' => $this->copy()]);
        $this->version(null);

        $response = $this->getJson('/plexus/api/skills/draft-message')->assertOk();

        $this->assertSame(['skill', 'can', 'actor'], array_keys($response->json()));
        $skill = $response->json('skill');
        $this->assertSame(['id', 'name', 'description', 'origin', 'tools', 'problem', 'hidden', 'openable', 'author', 'saved_at', 'path', 'held', 'instructions', 'versions'], array_keys($skill));
        $this->assertTrue($skill['openable']);
        $this->assertSame("<b>Write</b> it short.\nThen stop.", $skill['instructions']);
        $this->assertSame(['ada@example.com', '2026-12-02T14:20:00+00:00', null, 'database'], [$skill['author'], $skill['saved_at'], $skill['path'], $skill['origin']]);
        $this->assertSame([
            ['name' => 'lookup', 'description' => 'Looks a word up.', 'registered' => true],
            ['name' => 'broken', 'description' => null, 'registered' => true],
            ['name' => 'gone', 'description' => null, 'registered' => false],
        ], $skill['tools']);
        $this->assertSame(['versions' => 3, 'flows' => 2, 'flow' => null, 'older' => 2], $skill['held']);
        // By the flow's name, then the newest version first.
        $this->assertSame([
            ['id' => $other->getKey(), 'number' => 1, 'hash' => $other->refresh()->hash, 'state' => 'draft', 'flow' => ['slug' => 'other', 'name' => 'Another flow'], 'same' => false],
            ['id' => $same->getKey(), 'number' => 2, 'hash' => $same->refresh()->hash, 'state' => 'draft', 'flow' => ['slug' => 'decide', 'name' => 'Decide, then act'], 'same' => true],
            ['id' => $older->getKey(), 'number' => 1, 'hash' => $older->refresh()->hash, 'state' => 'active', 'flow' => ['slug' => 'decide', 'name' => 'Decide, then act'], 'same' => false],
        ], $skill['versions']);
    }

    public function test_a_skills_page_makes_each_tool_once_a_request_and_again_in_the_next(): void
    {
        // Fails without: the memo of ToolDescriptions::of() (a skill naming one tool twice makes it twice).
        $made = 0;
        $this->app->make(Registry::class)->tool('counted', function () use (&$made) {
            $made++;

            return new LookupTool;
        });
        $this->row('draft-message', ['tools' => ['counted', 'counted']]);

        $this->getJson('/plexus/api/skills/draft-message')->assertOk()
            ->assertJsonPath('skill.tools.0.description', 'Looks a word up.')
            ->assertJsonPath('skill.tools.1.description', 'Looks a word up.');
        $this->assertSame(1, $made);

        // A request is where a scoped instance ends.
        $this->app->forgetScopedInstances();
        $this->getJson('/plexus/api/skills/draft-message')->assertOk();
        $this->assertSame(2, $made);
    }

    public function test_a_tool_that_cannot_be_made_is_asked_once_a_request_and_said_as_null_each_time(): void
    {
        // Fails without: array_key_exists() in ToolDescriptions::of() (isset would not keep the null).
        $made = 0;
        $this->app->make(Registry::class)->tool('broken', function () use (&$made) {
            $made++;
            throw new \RuntimeException('cannot be made here');
        });
        $this->row('draft-message', ['tools' => ['broken', 'broken']]);

        $this->getJson('/plexus/api/skills/draft-message')->assertOk()
            ->assertJsonPath('skill.tools.0.description', null)
            ->assertJsonPath('skill.tools.1.description', null);
        $this->assertSame(1, $made);
    }

    public function test_the_static_reads_a_registry_of_the_callers_own_and_not_the_applications(): void
    {
        // Fails without: the one-off ToolDescriptions for a registry that is not the container's own.
        $own = new Registry;
        $own->tool('own', LookupTool::class);
        $this->app->make(Registry::class)->tool('theirs', LookupTool::class);

        $this->assertSame('Looks a word up.', SkillResource::toolDescription($own, $this->app, 'own'));
        $this->assertNull(SkillResource::toolDescription($own, $this->app, 'theirs'));
    }

    public function test_the_static_answers_null_and_does_not_throw_with_a_bare_container(): void
    {
        // Fails without: the one-off ToolDescriptions for a registry that is not the container's own (the bare container cannot make the scoped class's registry).
        $own = new Registry;
        $own->tool('own', fn () => new LookupTool);
        $bare = new Container;

        $this->assertNull(SkillResource::toolDescription($own, $bare, 'missing'));
        $this->assertSame('Looks a word up.', SkillResource::toolDescription($own, $bare, 'own'));
    }

    public function test_a_skill_held_by_no_version_names_none(): void
    {
        $this->row('draft-message');

        $this->getJson('/plexus/api/skills/draft-message')->assertOk()
            ->assertJsonPath('skill.versions', [])
            ->assertJsonPath('skill.held', ['versions' => 0, 'flows' => 0, 'flow' => null, 'older' => 0]);
    }

    public function test_a_holder_whose_flow_is_not_found_is_passed_over(): void
    {
        $this->row('draft-message');
        $kept = $this->version(['draft-message' => $this->copy()]);
        $orphan = $this->version(['draft-message' => $this->copy('An older text.')], 'other', 'Another flow');
        // A flow's row gone from under its version: only a database not checking its foreign keys can hold such a row.
        $this->withoutForeignKeys(fn () => DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $orphan->getKey())->update(['flow_id' => 999999]));

        $this->getJson('/plexus/api/skills')->assertOk()
            ->assertJsonPath('skills.0.held', ['versions' => 1, 'flows' => 1, 'flow' => 'Decide, then act', 'older' => 0]);
        $this->getJson('/plexus/api/skills/draft-message')->assertOk()
            ->assertJsonPath('skill.held', ['versions' => 1, 'flows' => 1, 'flow' => 'Decide, then act', 'older' => 0])
            ->assertJsonPath('skill.versions', [
                ['id' => $kept->getKey(), 'number' => 1, 'hash' => $kept->refresh()->hash, 'state' => 'draft', 'flow' => ['slug' => 'decide', 'name' => 'Decide, then act'], 'same' => true],
            ]);
    }

    public function test_one_skill_is_the_file_before_the_hidden_row_and_a_skill_with_a_problem_is_answered_with_it(): void
    {
        $this->file('drafting', "---\nname: draft-message\n---\nThe file's text.");
        $this->row('draft-message', ['instructions' => 'The row\'s text.']);
        $this->file('broken', "No front matter.\n");

        $this->getJson('/plexus/api/skills/draft-message')->assertOk()
            ->assertJsonPath('skill.origin', 'files')
            ->assertJsonPath('skill.hidden', false)
            ->assertJsonPath('skill.problem', 'description must be a non-empty string')
            ->assertJsonPath('skill.instructions', "The file's text.")
            ->assertJsonPath('skill.path', realpath($this->base).'/drafting/SKILL.md');
        $this->getJson('/plexus/api/skills/broken')->assertOk()
            ->assertJsonPath('skill.problem', 'SKILL.md must begin with front matter between two lines of ---')
            ->assertJsonPath('skill.instructions', '');
    }

    public function test_a_name_not_in_the_library_is_not_found_and_one_over_255_bytes_is_not_looked_for(): void
    {
        $this->row('draft-message');

        $this->getJson('/plexus/api/skills/plain-words')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        // Exactly the name: no other case, no other spelling.
        $this->getJson('/plexus/api/skills/Draft-Message')->assertNotFound()->assertExactJson(['message' => 'Not found.']);

        $counted = $this->counted(fn () => $this->getJson('/plexus/api/skills/'.str_repeat('a', 256))->assertNotFound()->assertExactJson(['message' => 'Not found.']));
        $this->assertSame([0, 0, 0, 0], $counted);
    }

    public function test_a_skill_listed_under_a_name_that_breaks_the_rule_is_opened_with_its_problem(): void
    {
        $this->file('spaced', "---\nname: Draft Message\ndescription: Spaced.\n---\nOne.");
        $this->file('My_Skill', "---\ndescription: Underscored.\n---\nTwo.");
        $this->file('long', "---\nname: ".str_repeat('a', 65)."\ndescription: Long.\n---\nThree.");
        // A file named by digits only is listed with its problem, and opened.
        $this->file('12', "---\ndescription: Digits.\n---\nFour.");

        $openable = collect($this->getJson('/plexus/api/skills')->assertOk()->json('skills'))->pluck('openable', 'name')->all();
        $this->assertSame(['12' => true, 'Draft Message' => true, 'My_Skill' => true, str_repeat('a', 65) => true], $openable);

        $rule = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters';
        foreach (['Draft Message' => 'One.', 'My_Skill' => 'Two.', str_repeat('a', 65) => 'Three.'] as $name => $instructions) {
            $this->getJson('/plexus/api/skills/'.rawurlencode($name))->assertOk()
                ->assertJsonPath('skill.name', $name)
                ->assertJsonPath('skill.openable', true)
                ->assertJsonPath('skill.problem', $rule)
                ->assertJsonPath('skill.instructions', $instructions);
        }
        $this->getJson('/plexus/api/skills/12')->assertOk()
            ->assertJsonPath('skill.problem', 'name must not be digits only')
            ->assertJsonPath('skill.instructions', 'Four.');
    }

    public function test_only_the_entry_a_skills_page_answers_for_its_name_is_openable(): void
    {
        $this->file('a-first', "---\nname: draft-message\ndescription: The first file.\n---\nOne.");
        $this->file('b-second', "---\nname: draft-message\ndescription: The second file.\n---\nTwo.");
        $this->row('draft-message', ['description' => 'The row.']);
        // A name a route segment cannot carry: it is listed, and nothing links to it.
        $this->file('slashed', "---\nname: a/b\ndescription: Slashed.\n---\nThree.");
        $this->file('dotted', "---\nname: '..'\ndescription: Dotted.\n---\nFour.");
        $this->file('longest', "---\nname: ".str_repeat('a', 256)."\ndescription: Long.\n---\nFive.");
        $this->file('fitting', "---\nname: ".str_repeat('b', 255)."\ndescription: Long.\n---\nSix.");

        $skills = $this->getJson('/plexus/api/skills')->assertOk()->json('skills');

        $this->assertSame([
            ['..', 'files', false],
            ['a/b', 'files', false],
            [str_repeat('a', 256), 'files', false],
            [str_repeat('b', 255), 'files', true],
            ['draft-message', 'files', true],
            ['draft-message', 'files', false],
            ['draft-message', 'database', false],
        ], array_map(fn (array $skill) => [$skill['name'], $skill['origin'], $skill['openable']], $skills));
        $this->getJson('/plexus/api/skills/draft-message')->assertOk()->assertJsonPath('skill.description', 'The first file.');
        $this->getJson('/plexus/api/skills/'.str_repeat('b', 255))->assertOk()->assertJsonPath('skill.instructions', 'Six.');
    }

    public function test_the_library_and_one_skill_say_whether_the_reader_may_edit_as_the_ability_answers(): void
    {
        $this->row('draft-message');

        // Not defined outside local: no one may.
        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('can', ['edit' => false]);
        $this->getJson('/plexus/api/skills/draft-message')->assertOk()->assertJsonPath('can', ['edit' => false]);

        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('can', ['edit' => true]);
        $this->getJson('/plexus/api/skills/draft-message')->assertOk()->assertJsonPath('can', ['edit' => true]);

        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('can', ['edit' => false]);
        $this->getJson('/plexus/api/skills/draft-message')->assertOk()->assertJsonPath('can', ['edit' => false]);
        // A name not found is answered as before, with nothing besides.
        $this->getJson('/plexus/api/skills/plain-words')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    public function test_the_library_and_one_skill_say_who_is_acting_as_a_save_would_credit_it(): void
    {
        $this->row('draft-message');

        // Nobody named: the form says a save is made without a name.
        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('actor', null);
        $this->getJson('/plexus/api/skills/draft-message')->assertOk()->assertJsonPath('actor', null);

        // The host's resolver, as a save takes it: trimmed; a name of blanks is nobody.
        $this->app->make(Plexus::class)->actor(fn () => '  ada@example.com ');
        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('actor', 'ada@example.com');
        $this->getJson('/plexus/api/skills/draft-message')->assertOk()->assertJsonPath('actor', 'ada@example.com');

        $this->app->make(Plexus::class)->actor(fn () => '   ');
        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('actor', null);

        // A name not found is answered as before, with nothing besides.
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->getJson('/plexus/api/skills/plain-words')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    public function test_a_resolver_that_throws_is_reported_and_the_library_and_one_skill_are_read_with_no_actor(): void
    {
        $this->row('draft-message');
        $thrown = new \RuntimeException('The directory of users is down.');
        $this->app->make(Plexus::class)->actor(fn () => throw $thrown);
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e;

            return false;
        });

        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('actor', null)->assertJsonPath('skills.0.name', 'draft-message');
        $this->getJson('/plexus/api/skills/draft-message')->assertOk()->assertJsonPath('actor', null)->assertJsonPath('skill.name', 'draft-message');

        $this->assertSame([$thrown, $thrown], $reported);
    }

    public function test_a_resolver_that_names_one_in_text_that_is_not_utf_8_leaves_the_library_and_one_skill_with_no_actor(): void
    {
        $this->row('draft-message');
        $this->app->make(Plexus::class)->actor(fn () => "ad\xC3a@example.com");

        $this->getJson('/plexus/api/skills')->assertOk()->assertJsonPath('actor', null)->assertJsonPath('skills.0.name', 'draft-message');
        $this->getJson('/plexus/api/skills/draft-message')->assertOk()->assertJsonPath('actor', null)->assertJsonPath('skill.name', 'draft-message');
    }

    public function test_the_skills_are_refused_to_one_who_may_not_view(): void
    {
        $this->row('draft-message');
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson('/plexus/api/skills')->assertForbidden();
        $this->getJson('/plexus/api/skills/draft-message')->assertForbidden();
    }

    /**
     * By the router's own list: the routes under the dashboard's prefix that name skills and accept a method that writes
     * are exactly the library's writes, each asking viewPlexus, then editPlexus, and no other ability.
     */
    public function test_the_routes_that_write_the_library_are_exactly_these_each_behind_editplexus(): void
    {
        $prefix = trim((string) config('plexus.path'), '/').'/';
        $writing = [];
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $methods = array_values(array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']));
            if (! str_starts_with($route->uri(), $prefix) || ! str_contains($route->uri(), 'skills') || $methods === []) {
                continue;
            }
            $writing[] = implode('|', $methods).' '.substr($route->uri(), strlen($prefix));
            $this->assertSame(
                ['plexus.can:viewPlexus', 'plexus.can:editPlexus'],
                array_values(array_filter($route->gatherMiddleware(), fn ($one) => str_starts_with($one, 'plexus.can:'))),
                $route->uri(),
            );
        }
        sort($writing);

        $this->assertSame(['DELETE api/skills/{name}', 'POST api/skills', 'PUT api/skills/{name}'], $writing);
    }
}
