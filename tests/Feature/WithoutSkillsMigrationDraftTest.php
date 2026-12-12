<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A host that pulled the code of the skills and has not run their migration: a version that would hold one says so. */
class WithoutSkillsMigrationDraftTest extends TestCase
{
    use RefreshDatabase;
    use WithoutSkillsMigration;

    private const SENTENCE = 'A version cannot hold skills here yet: run the migrations.';

    private Registry $registry;

    private string $base;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        $this->registry->version('engine', '0.1.0');
        $this->base = sys_get_temp_dir().'/plexus-draft-skills-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$this->base]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    private function flow(): Flow
    {
        return Flow::create(['slug' => 'support', 'name' => 'Support']);
    }

    /** A trigger and one agent naming the skills given. */
    private function graph(array $skills = ['draft-message']): Graph
    {
        return Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'agent', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'max_steps' => 3, 'skills' => $skills]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'agent']],
        ], $this->registry);
    }

    private function copies(): array
    {
        return ['draft-message' => ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []]];
    }

    /** stops.json with its agent naming draft-message and carrying a copy of it. */
    private function file(): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/stops.json'), true);
        $file['version']['graph']['nodes'][1]['config']['skills'] = ['draft-message'];
        $file['version']['graph']['nodes'][1]['config']['max_steps'] = 3;
        $file['version']['skills'] = $this->copies();

        return $file;
    }

    private function problemsOf(callable $draft): array
    {
        try {
            $draft();
        } catch (InvalidGraph $error) {
            return $error->problems();
        }
        $this->fail('The version should have been refused.');
    }

    public function test_a_draft_that_would_hold_skills_is_refused_with_its_sentence()
    {
        [$problems, $versions] = $this->withoutSkillsMigration(function () {
            $flow = $this->flow();
            $problems = $this->problemsOf(fn () => Version::draft($flow, $this->graph(), [], null, null, $this->copies()));

            return [$problems, Version::query()->count()];
        });

        $this->assertSame([Version::SKILLS_UNMIGRATED], $problems);
        $this->assertSame(self::SENTENCE, Version::SKILLS_UNMIGRATED);
        $this->assertSame(0, $versions);
    }

    public function test_an_import_that_carries_a_skill_is_refused_with_its_sentence_and_makes_nothing()
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);

        $this->withoutSkillsMigration(function () {
            $problems = $this->problemsOf(fn () => $this->app->make(Portable::class)->import($this->file()));
            $this->assertSame([self::SENTENCE], $problems);
            $this->assertSame([0, 0], [Flow::query()->count(), Version::query()->count()]);

            $this->call('POST', '/plexus/api/flows/import', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($this->file()))
                ->assertStatus(422)
                ->assertExactJson(['message' => 'The file was not imported.', 'problems' => [self::SENTENCE]]);
            $this->assertSame([0, 0], [Flow::query()->count(), Version::query()->count()]);
        });
    }

    public function test_a_draft_that_holds_no_skill_asks_nothing_of_the_schema()
    {
        [$asked, $made] = $this->withoutSkillsMigration(function () {
            $flow = $this->flow();
            $asked = [];
            DB::listen(function (QueryExecuted $query) use (&$asked) {
                if (preg_match('/information_schema|pragma_table/i', $query->sql)) {
                    $asked[] = $query->sql;
                }
            });

            $made = Version::draft($flow, $this->graph([]))->exists;

            return [$asked, $made];
        });

        // No schema question on any driver: not of the skills' column, and not VersionCopies::record()'s hasTable() of
        // plexus_version_copies, which it asks only of a version that holds a copy to write (this draft holds none).
        // Fails without: record() returning on no rows before it asks here() (seen on MariaDB, whose hasTable() goes
        // through information_schema; SQLite and PostgreSQL ask their own catalogs, which this does not match).
        $this->assertSame([], $asked);
        $this->assertTrue($made);
    }

    public function test_the_column_decides_not_the_table()
    {
        $held = $this->withoutSkillsTable(fn () => Version::draft($this->flow(), $this->graph(), [], null, null, $this->copies())->fresh()->skills);

        $this->assertSame(['draft-message'], array_keys($held));
    }

    public function test_a_refusal_moves_no_hash()
    {
        $hash = Version::draft($this->flow(), $this->graph(), [], null, null, $this->copies())->hash;

        // A fixed hash: the refusal stands before the hash is reckoned, so the hash is the one without the refusal.
        $this->assertSame('39acc878e6e034e1e42e5ac035086c3c1b95993d5783e01f09743997e3929bb4', $hash);
    }
}
