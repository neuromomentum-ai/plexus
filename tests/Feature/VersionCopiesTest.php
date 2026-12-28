<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Dashboard\Resources\SkillResource;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\LibrarySkill;
use NeuroMomentum\Plexus\Sources;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutCopiesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\VersionCopies;
use PHPUnit\Framework\Attributes\DataProvider;

/** The table of the copies each version holds of a skill or a library base: its rows, their digests and their writers. */
class VersionCopiesTest extends TestCase
{
    use RefreshDatabase;
    use TwoSessions;
    use WithoutCopiesMigration;

    /** @return list<array{kind: string, name: string}> the rows' kinds and names, as given */
    private static function named(array $rows): array
    {
        return array_map(fn (array $row) => ['kind' => $row['kind'], 'name' => $row['name']], $rows);
    }

    private function copy(string $instructions = 'Write it short.'): array
    {
        return ['description' => 'Drafts a message.', 'instructions' => $instructions, 'tools' => []];
    }

    /** @return array<string, array> a copy of the library's base faq */
    private function faq(string $text = 'one'): array
    {
        return ['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.txt', 'text' => $text]]]];
    }

    /** A graph whose agent names the skill draft-message and the base faq. */
    private function graph(): Graph
    {
        $registry = $this->app->make(Registry::class);
        $registry->version('engine', '0.1.0');

        return Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'agent', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'max_steps' => 3, 'skills' => ['draft-message'], 'knowledge' => ['faq']]],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'agent']]], $registry);
    }

    private function draft(Flow $flow, string $instructions = 'Write it short.'): Version
    {
        return Version::draft($flow, $this->graph(), $this->faq(), null, null, ['draft-message' => $this->copy($instructions)]);
    }

    /** @return list<array{version_id: int, kind: string, name: string, digest: ?string}> the table's rows, in one order */
    private function rows(): array
    {
        return self::sorted(DB::table(VersionCopies::TABLE)->get(['version_id', 'kind', 'name', 'digest'])
            ->map(fn ($row) => ['version_id' => (int) $row->version_id, 'kind' => $row->kind, 'name' => $row->name, 'digest' => $row->digest])->all());
    }

    /** @return list<array{version_id: int, kind: string, name: string, digest: ?string}> rowsOf() of every stored version */
    private function expected(): array
    {
        $rows = [];
        foreach (DB::table('plexus_versions')->get(['id', 'skills', 'knowledge']) as $version) {
            array_push($rows, ...VersionCopies::rowsOf((int) $version->id, $version->skills, $version->knowledge));
        }

        return self::sorted($rows);
    }

    private static function sorted(array $rows): array
    {
        usort($rows, fn (array $a, array $b) => [$a['version_id'], $a['kind'], $a['name']] <=> [$b['version_id'], $b['kind'], $b['name']]);

        return $rows;
    }

    /** stops.json with its agent naming draft-message and carrying its copy. */
    private function file(string $instructions = 'Write it short.'): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/stops.json'), true);
        $file['version']['graph']['nodes'][1]['config']['skills'] = ['draft-message'];
        $file['version']['graph']['nodes'][1]['config']['max_steps'] = 3;
        $file['version']['skills'] = ['draft-message' => $this->copy($instructions)];

        return $file;
    }

    /** A version written by query, as code older than the table writes one; its id. */
    private function storedByQuery(int $flow, int $number, ?array $skills, array $knowledge = []): int
    {
        return DB::table('plexus_versions')->insertGetId([
            'flow_id' => $flow, 'number' => $number, 'graph' => '{"nodes":[],"edges":[]}', 'layout' => '{}',
            'knowledge' => json_encode($knowledge), 'host' => '{}', 'hash' => hash('sha256', "query-{$number}"), 'state' => 'draft',
            'skills' => $skills === null ? null : json_encode($skills), 'created_at' => '2026-12-09 10:00:00', 'updated_at' => '2026-12-09 10:00:00',
        ]);
    }

    /** Every query that names the table, counted by a listener the caller set. */
    private function listenToTheTable(array &$seen): void
    {
        DB::listen(function (QueryExecuted $query) use (&$seen) {
            if (str_contains($query->sql, VersionCopies::TABLE)) {
                $seen[] = $query->sql;
            }
        });
    }

    // Fails without: VersionCopies::skillDigest() and documentsDigest()
    public function test_every_digest_agrees_with_todays_comparison()
    {
        $skill = new LibrarySkill('draft-message', 'Drafts.', 'Short.', ['a', 'b'], 'row');
        $library = VersionCopies::skillDigest(['description' => $skill->description, 'instructions' => $skill->instructions, 'tools' => $skill->tools]);
        $copies = [
            'the same copy' => ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => ['a', 'b']],
            'another description' => ['description' => 'Writes.', 'instructions' => 'Short.', 'tools' => ['a', 'b']],
            'tools in another order' => ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => ['b', 'a']],
            'one tool' => ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => ['a']],
            'a number in place of the second tool' => ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => ['a', 1.0]],
            'tools as a string' => ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => 'a'],
            'an empty copy' => [],
            'a string' => 'odd',
            'null' => null,
            'instructions that are a number' => ['instructions' => 5],
            'a key more' => ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => ['a', 'b'], 'extra' => true],
        ];
        foreach ($copies as $shape => $copy) {
            $this->assertSame(SkillResource::same($copy, $skill), VersionCopies::skillDigest($copy) === $library, "A skill's copy: {$shape}.");
        }

        $given = [['name' => 'a.txt', 'text' => 'one']];
        $stored = [
            'the same' => [['name' => 'a.txt', 'text' => 'one']],
            'another order of two' => [['name' => 'b.txt', 'text' => 'two'], ['name' => 'a.txt', 'text' => 'one']],
            'a document with a key more' => [['name' => 'a.txt', 'text' => 'one', 'bytes' => 3]],
            'a string' => 'a string',
            'an empty list' => [],
            'a document with no text' => [['name' => 'a.txt']],
            'a text that is a number' => [['name' => 'a.txt', 'text' => 1]],
            'a map' => ['x' => ['name' => 'a.txt', 'text' => 'one']],
        ];
        foreach ($stored as $shape => $documents) {
            $this->assertSame(Sources::same($documents, $given), VersionCopies::documentsDigest($documents) === VersionCopies::documentsDigest($given), "Stored documents: {$shape}.");
        }
    }

    // Fails without: rowsOf()
    public function test_the_rows_of_a_version_are_one_a_skill_and_one_a_copy_of_the_librarys_base()
    {
        $copy = ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => []];
        $documents = [['name' => 'a.txt', 'text' => 'one']];
        $rows = VersionCopies::rowsOf(7, json_encode(['draft-message' => $copy, '12' => $copy]), json_encode([
            'faq' => ['driver' => 'in_context', 'library' => true, 'documents' => $documents],
            'site' => ['driver' => 'in_context', 'source' => 'site', 'documents' => $documents],
            'notes' => ['driver' => 'in_context', 'library' => true, 'source' => '', 'documents' => $documents],
            'odd' => ['driver' => 'in_context', 'library' => 1, 'documents' => $documents],
        ]));

        $this->assertSame([
            ['version_id' => 7, 'kind' => 'skill', 'name' => 'draft-message', 'digest' => VersionCopies::skillDigest($copy)],
            ['version_id' => 7, 'kind' => 'skill', 'name' => '12', 'digest' => VersionCopies::skillDigest($copy)],
            ['version_id' => 7, 'kind' => 'knowledge', 'name' => 'faq', 'digest' => VersionCopies::documentsDigest($documents)],
            ['version_id' => 7, 'kind' => 'knowledge', 'name' => 'notes', 'digest' => VersionCopies::documentsDigest($documents)],
        ], $rows);
    }

    // Fails without: the name's three checks in rowsOf()
    public function test_no_row_is_made_for_an_empty_name_one_over_255_bytes_or_one_holding_a_nul()
    {
        $copy = ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => []];
        $base = ['library' => true, 'documents' => [['name' => 'a.txt', 'text' => 'one']]];
        $names = ['' => true, str_repeat('é', 128) => true, "a\0b" => true, str_repeat('a', 255) => true];

        $rows = VersionCopies::rowsOf(7, json_encode(array_map(fn () => $copy, $names)), json_encode(array_map(fn () => $base, $names)));

        // 256 bytes in 128 characters is over; 255 bytes is not.
        $this->assertSame([
            ['kind' => 'skill', 'name' => str_repeat('a', 255)],
            ['kind' => 'knowledge', 'name' => str_repeat('a', 255)],
        ], self::named($rows));
    }

    // Fails without: rowsOf()
    public function test_stored_values_of_odd_shapes_make_the_rows_the_reads_made()
    {
        $base = ['library' => true, 'documents' => [['name' => 'a.txt', 'text' => 'one']]];
        // What SkillResource::copiesOf() counts of each skills, decoded as the page decodes it.
        foreach (['[]', '"x"', null, '{}', '[{"description":"Drafts."}]', '{"faq":"text"}'] as $skills) {
            $counted = array_map('strval', array_keys(SkillResource::copiesOf(is_string($skills) ? json_decode($skills, true) : null)));
            $this->assertSame($counted, array_column(VersionCopies::rowsOf(1, $skills, null), 'name'), "Skills {$skills}.");
        }
        $this->assertSame([['kind' => 'skill', 'name' => 'faq']], self::named(VersionCopies::rowsOf(1, '{"faq":"text"}', null)));
        $this->assertNull(VersionCopies::rowsOf(1, '{"faq":"text"}', null)[0]['digest']);

        // What KnowledgeResource's loop counts: any array, a list too, whose entry is the library's.
        $this->assertSame([['kind' => 'knowledge', 'name' => '0']], self::named(VersionCopies::rowsOf(1, null, json_encode([$base]))));
        $this->assertSame([], VersionCopies::rowsOf(1, null, '"a string"'));
        $this->assertSame([], VersionCopies::rowsOf(1, null, '{"faq": {"library": tru'));
        $this->assertSame([], VersionCopies::rowsOf(1, '{"draft": {"description"', null));
    }

    // Fails without: static::created(fn (self $version) => VersionCopies::record($version)) in Version::booted()
    public function test_a_draft_writes_its_rows_in_its_own_transaction()
    {
        $version = $this->draft(Flow::create(['slug' => 'support', 'name' => 'Support']));

        $this->assertSame([
            ['version_id' => $version->getKey(), 'kind' => 'knowledge', 'name' => 'faq'],
            ['version_id' => $version->getKey(), 'kind' => 'skill', 'name' => 'draft-message'],
        ], array_map(fn (array $row) => ['version_id' => $row['version_id'], 'kind' => $row['kind'], 'name' => $row['name']], $this->rows()));
        $this->assertSame($this->expected(), $this->rows());
    }

    // A pin: record() writes on the version's own connection, inside draft()'s transaction
    public function test_a_draft_rolled_back_leaves_no_row()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);

        try {
            DB::connection(config('plexus.connection'))->transaction(function () use ($flow) {
                $this->draft($flow);

                throw new \RuntimeException('Rolled back.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, Version::count());
        $this->assertSame([], $this->rows());
        // The test's own transaction would not see a row another session committed meanwhile; a second session does.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->assertSame(0, $this->otherSession()->table(VersionCopies::TABLE)->count());
        }
    }

    // A pin: draft() returns the version it holds and fires no created event (tried by recording the held version in
    // draft(): an insert is seen). Red before the event only for want of the first import's row.
    public function test_an_import_that_finds_its_version_held_writes_no_row()
    {
        $plexus = $this->app->make(Plexus::class);
        $first = $plexus->import($this->file());
        $ids = DB::table(VersionCopies::TABLE)->orderBy('id')->pluck('id')->all();
        $seen = [];
        $this->listenToTheTable($seen);

        $second = $plexus->import($this->file());

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertCount(1, $ids);
        $this->assertSame($ids, DB::table(VersionCopies::TABLE)->orderBy('id')->pluck('id')->all());
        $this->assertSame([], array_values(array_filter($seen, fn (string $sql) => str_starts_with($sql, 'insert'))));
    }

    // Fails without: the created event
    public function test_a_version_made_after_the_migration_and_before_the_first_import_is_complete()
    {
        $earlier = $this->draft(Flow::create(['slug' => 'support', 'name' => 'Support']));

        [$rows, $expected, $new] = $this->withoutCopiesMigration(function () {
            // A deploy's migrate, then the start's import of a file whose version is new.
            $this->copiesUp();
            $version = $this->app->make(Plexus::class)->import($this->file());

            return [$this->rows(), $this->expected(), $version->getKey()];
        });

        $this->assertSame($expected, $rows);
        $this->assertSame([$earlier->getKey(), $new], array_values(array_unique(array_column($rows, 'version_id'))));
        $this->assertCount(3, $rows);
    }

    // Fails without: the here() check in record()
    public function test_with_no_table_a_draft_writes_nothing_and_succeeds()
    {
        [$table, $made] = $this->withoutCopiesMigration(function () {
            $version = $this->draft(Flow::create(['slug' => 'support', 'name' => 'Support']));

            return [VersionCopies::here(), Version::whereKey($version->getKey())->exists()];
        });

        $this->assertSame([false, true], [$table, $made]);
    }

    // A pin: the foreign key cascades (tried with ->constrained() alone: the version's delete is refused). Red before the
    // event only for want of rows.
    public function test_a_versions_delete_and_its_flows_delete_take_its_rows()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $a = $this->draft($flow, 'A.');
        $b = $this->draft($flow, 'B.');
        $other = $this->draft(Flow::create(['slug' => 'sales', 'name' => 'Sales']));
        $held = fn () => array_values(array_unique(array_column($this->rows(), 'version_id')));
        $this->assertSame([$a->getKey(), $b->getKey(), $other->getKey()], $held());

        $a->delete();
        $this->assertSame([$b->getKey(), $other->getKey()], $held());

        DB::table('plexus_flows')->where('id', $flow->getKey())->delete();
        $this->assertSame([$other->getKey()], $held());
    }

    // Fails without: the chunk's delete in rebuild() for the emptied one (see the comment below)
    public function test_rebuild_writes_again_what_query_writes_changed_and_takes_the_rows_of_a_version_that_holds_none()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $changed = $this->draft($flow, 'A.');
        $emptied = $this->draft($flow, 'B.');
        $kept = $this->draft($flow, 'C.');
        $byQuery = $this->storedByQuery($flow->getKey(), 9, ['draft-message' => $this->copy('D.')]);
        DB::table('plexus_versions')->where('id', $changed->getKey())->update(['skills' => json_encode(['other-skill' => $this->copy('E.')])]);
        // The knowledge column is not nullable: a version that holds no base stores an empty list, as draft() writes it.
        // So every version is read by the chunks, and the emptied one's rows go with its chunk's delete; the last
        // delete of rebuild() (rows whose version is gone) finds none here.
        DB::table('plexus_versions')->where('id', $emptied->getKey())->update(['skills' => null, 'knowledge' => '[]']);

        $written = VersionCopies::rebuild();

        $this->assertSame(3, $written);
        $this->assertSame($this->expected(), $this->rows());
        $held = array_values(array_unique(array_column($this->rows(), 'version_id')));
        $this->assertSame([$changed->getKey(), $kept->getKey(), $byQuery], $held);
        $this->assertContains(['version_id' => $changed->getKey(), 'kind' => 'skill', 'name' => 'other-skill'], array_map(fn (array $row) => ['version_id' => $row['version_id'], 'kind' => $row['kind'], 'name' => $row['name']], $this->rows()));
    }

    // Fails without: the delete of the rows whose version is gone, in rebuild()
    public function test_rebuild_deletes_the_rows_whose_version_is_gone_and_keeps_the_others()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $a = $this->draft($flow, 'A.');
        $b = $this->draft($flow, 'B.');
        $gone = $b->getKey() + 1000;
        // As a restore of an older dump of the versions leaves one: written with the foreign-key checks off.
        $this->withoutForeignKeyChecks(fn () => DB::table(VersionCopies::TABLE)->insert(['version_id' => $gone, 'kind' => VersionCopies::SKILL, 'name' => 'draft-message', 'digest' => null]));
        $kept = array_values(array_filter($this->rows(), fn (array $row) => $row['version_id'] !== $gone));
        $this->assertCount(5, $this->rows());

        $this->assertSame(2, VersionCopies::rebuild());

        $this->assertSame($kept, $this->rows());
        $this->assertSame($this->expected(), $this->rows());
        $this->assertSame([$a->getKey(), $b->getKey()], array_values(array_unique(array_column($this->rows(), 'version_id'))));
    }

    // Fails without: the read before the delete (one delete of the table after the chunks' own, which on MySQL and
    // MariaDB scans and locks the whole table while a version may be saved)
    public function test_rebuild_with_no_row_of_a_gone_version_deletes_nothing_more_than_its_chunks_and_reads_with_no_lock()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        for ($n = 1; $n <= 30; $n++) {
            $this->storedByQuery($flow->getKey(), $n, ["skill-{$n}" => $this->copy()]);
        }
        $seen = [];
        $this->listenToTheTable($seen);

        $this->assertSame(30, VersionCopies::rebuild());

        // Two chunks (25 and 5 versions), one delete each, and no delete after them.
        $this->assertCount(2, array_filter($seen, fn (string $sql) => str_starts_with(strtolower($sql), 'delete')));
        // The read that looks for rows of a gone version, and no query of the table, takes a lock.
        $this->assertCount(1, array_filter($seen, fn (string $sql) => preg_match('/^select .*\bfrom [`"]?plexus_version_copies[`"]? /i', $sql) === 1));
        $this->assertSame([], array_values(array_filter($seen, fn (string $sql) => preg_match('/for update|lock in share mode|for share/i', $sql) === 1)));
        $this->assertSame($this->expected(), $this->rows());
    }

    /** Runs $write with the foreign key of the copies' table not checked, by what each driver allows in the test's transaction. */
    private function withoutForeignKeyChecks(callable $write): void
    {
        $db = DB::connection(config('plexus.connection'));
        $driver = $db->getDriverName();
        match ($driver) {
            // SQLite does not turn its foreign keys off inside a transaction (the test's own): the check is put off until
            // a commit, which the test's rollback never makes.
            'sqlite' => $db->statement('PRAGMA defer_foreign_keys = ON'),
            // PostgreSQL defers only a key made deferrable, which this one is not: the triggers that check it are set
            // aside for the transaction, which PostgreSQL allows a superuser (the postgres service makes its
            // POSTGRES_USER, the test's user, one).
            'pgsql' => $db->statement("SET LOCAL session_replication_role = 'replica'"),
            default => $db->statement('SET FOREIGN_KEY_CHECKS = 0'),
        };

        try {
            $write();
        } finally {
            match ($driver) {
                'sqlite' => null,
                'pgsql' => $db->statement("SET LOCAL session_replication_role = 'origin'"),
                default => $db->statement('SET FOREIGN_KEY_CHECKS = 1'),
            };
        }
    }

    // Fails without: the $progress call
    public function test_rebuild_tells_its_progress_after_each_chunk()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        for ($n = 1; $n <= 30; $n++) {
            $this->storedByQuery($flow->getKey(), $n, ["skill-{$n}" => $this->copy()]);
        }
        $told = [];

        $this->assertSame(30, VersionCopies::rebuild(function (int $read) use (&$told) {
            $told[] = $read;
        }));

        $this->assertSame([25, 30], $told);
    }

    /** @return list<array{string}> */
    public static function kinds(): array
    {
        return [[VersionCopies::SKILL], [VersionCopies::KNOWLEDGE]];
    }

    /**
     * Two flows whose versions hold `faq`, `FAQ` and `faq ` of the kind, and one of the other kind.
     *
     * @return array{support: int, sales: int, first: int, second: int, third: int} the ids of the flows and versions
     */
    private function heldUnderNamesAlike(string $kind): array
    {
        $support = Flow::create(['slug' => 'support', 'name' => 'Support'])->getKey();
        $sales = Flow::create(['slug' => 'sales', 'name' => 'Sales'])->getKey();
        $first = $this->storedByQuery($support, 1, null);
        $second = $this->storedByQuery($support, 2, null);
        $third = $this->storedByQuery($sales, 1, null);
        $other = $kind === VersionCopies::SKILL ? VersionCopies::KNOWLEDGE : VersionCopies::SKILL;
        $a = str_repeat('a', 64);
        DB::table(VersionCopies::TABLE)->insert(array_map(fn (array $row) => array_combine(['version_id', 'kind', 'name', 'digest'], $row), [
            [$third, $kind, 'faq', null],
            [$first, $kind, 'faq ', $a],
            [$first, $kind, 'FAQ', $a],
            [$first, $kind, 'faq', $a],
            [$second, $kind, 'faq', $a],
            [$second, $other, 'faq', $a],
        ]));

        return ['support' => $support, 'sales' => $sales, 'first' => $first, 'second' => $second, 'third' => $third];
    }

    // Fails without: counted(), its grouping by the bytes of a name and its filter to exactly the names asked
    #[DataProvider('kinds')]
    public function test_the_copies_of_names_are_counted_by_exact_name_digest_and_flow(string $kind)
    {
        ['support' => $support, 'sales' => $sales] = $this->heldUnderNamesAlike($kind);
        $a = str_repeat('a', 64);
        $faq = [
            ['name' => 'faq', 'digest' => null, 'flow_id' => $sales, 'flow_name' => 'Sales', 'copies' => 1],
            ['name' => 'faq', 'digest' => $a, 'flow_id' => $support, 'flow_name' => 'Support', 'copies' => 2],
        ];
        $blank = ['name' => 'faq ', 'digest' => $a, 'flow_id' => $support, 'flow_name' => 'Support', 'copies' => 1];

        $this->assertSame($faq, VersionCopies::counted($kind, ['faq']));
        $this->assertSame([$faq[0], $blank, [...$blank, 'name' => 'FAQ'], $faq[1]], VersionCopies::counted($kind, ['FAQ', 'faq', 'faq ']));
    }

    // Fails without: holding() and its filter to exactly the name asked
    #[DataProvider('kinds')]
    public function test_the_versions_that_hold_exactly_a_name_come_with_their_flow_and_the_copys_digest(string $kind)
    {
        ['support' => $support, 'sales' => $sales, 'first' => $first, 'second' => $second, 'third' => $third] = $this->heldUnderNamesAlike($kind);
        $a = str_repeat('a', 64);
        $row = fn (int $id, int $number, int $flow, string $slug, string $name, ?string $digest) => [
            'version' => ['id' => $id, 'number' => $number, 'hash' => hash('sha256', "query-{$number}"), 'state' => 'draft', 'flow' => ['slug' => $slug, 'name' => $name]],
            'flow_id' => $flow,
            'digest' => $digest,
        ];

        $this->assertSame([
            $row($third, 1, $sales, 'sales', 'Sales', null),
            $row($second, 2, $support, 'support', 'Support', $a),
            $row($first, 1, $support, 'support', 'Support', $a),
        ], VersionCopies::holding($kind, 'faq'));
        $this->assertSame([$row($first, 1, $support, 'support', 'Support', $a)], VersionCopies::holding($kind, 'faq '));
    }

    // Fails without: the usort in holding(), by the flow's name and slug as bytes and then the number downwards
    public function test_the_versions_that_hold_a_name_come_by_flow_name_then_slug_then_the_newest_first()
    {
        // Made in an order that is none of the three.
        $flows = [['apple', 'apple'], ['same-b', 'Same'], ['zebra', 'Zebra'], ['same-a', 'Same']];
        $made = [];
        foreach ($flows as [$slug, $name]) {
            $made[$slug] = Flow::create(['slug' => $slug, 'name' => $name])->getKey();
        }
        $versions = [['apple', 1], ['same-b', 1], ['zebra', 1], ['same-a', 1], ['same-a', 2]];
        foreach ($versions as [$slug, $number]) {
            DB::table(VersionCopies::TABLE)->insert(['version_id' => $this->storedByQuery($made[$slug], $number, null), 'kind' => VersionCopies::SKILL, 'name' => 'faq', 'digest' => null]);
        }

        $this->assertSame(
            [['same-a', 2], ['same-a', 1], ['same-b', 1], ['zebra', 1], ['apple', 1]],
            // `Same` and `Zebra` before `apple`: capitals come first byte by byte, whatever a database's collation says.
            array_map(fn (array $copy) => [$copy['version']['flow']['slug'], $copy['version']['number']], VersionCopies::holding(VersionCopies::SKILL, 'faq')),
        );
    }

    // Fails without: the here() check in counted() and in holding(), and the answer to no names before it
    public function test_with_no_table_no_copy_is_found_and_no_names_ask_nothing()
    {
        $found = $this->withoutCopiesMigration(fn () => [
            VersionCopies::counted(VersionCopies::SKILL, ['faq']),
            VersionCopies::holding(VersionCopies::SKILL, 'faq'),
        ]);
        $this->assertSame([[], []], $found);

        $seen = [];
        $this->listenToTheTable($seen);
        $this->assertSame([], VersionCopies::counted(VersionCopies::SKILL, []));
        $this->assertSame([], $seen);
    }

    // A pin: a run and the schedule's tick neither read nor write the table (tried by asking VersionCopies::here() in
    // Plexus::run() and in plexus:schedule: even that schema question names the table, and is seen)
    public function test_with_no_table_a_run_is_played_and_a_schedule_tick_passes()
    {
        [$status, $seen] = $this->withoutCopiesMigration(function () {
            $plexus = $this->app->make(Plexus::class);
            $version = $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
            $this->app->instance(Caller::class, new FakeCaller(
                new AgentResult('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'Hello.'], [], 'stop', new Usage('anthropic', 'm1', 1, 1)),
            ));
            $seen = [];
            $this->listenToTheTable($seen);

            $run = $plexus->run('decide', ['text' => 'hi'], version: $version);
            $this->artisan('plexus:schedule')->assertExitCode(0);

            return [$run->status, $seen];
        });

        $this->assertSame('done', $status);
        $this->assertSame([], $seen);
    }

    // Fails without: VersionCopies::none(), add() and said(), by which the skills' and the bases' pages count holders.
    public function test_holders_are_counted_and_said_under_the_key_a_page_answers()
    {
        $held = VersionCopies::none();
        $this->assertSame(['versions' => 0, 'flows' => [], 'differing' => 0], $held);

        VersionCopies::add($held, false, 2, 7, 'Old name');
        VersionCopies::add($held, true, 3, 7, 'News');
        $this->assertSame(['versions' => 5, 'flows' => [7 => 'News'], 'differing' => 3], $held);
        $this->assertSame(['versions' => 5, 'flows' => 1, 'flow' => 'News', 'behind' => 3], VersionCopies::said($held, 'behind'));

        VersionCopies::add($held, false, 1, 8, 'Other');
        $this->assertSame(['versions' => 6, 'flows' => 2, 'flow' => null, 'behind' => 3], VersionCopies::said($held, 'behind'));
    }
}
