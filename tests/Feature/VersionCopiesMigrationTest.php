<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Tests\Support\WithoutCopiesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\VersionCopies;

/**
 * The migration of the table of copies over versions that were there before it: written by query, as a host's
 * versions were written by code older than the table. Each test runs the migration's down() and up() itself, so the
 * schema is put back and the package's tables emptied by the helper, whatever the result.
 */
class VersionCopiesMigrationTest extends TestCase
{
    use RefreshDatabase;
    use WithoutCopiesMigration;

    private int $flow;

    private int $number = 0;

    /** A version written by query, with skills and knowledge as stored text; its id. */
    private function stored(?string $skills, string $knowledge = '[]'): int
    {
        $this->flow ??= DB::table('plexus_flows')->insertGetId(['slug' => 'support', 'name' => 'Support', 'created_at' => '2026-12-09 10:00:00', 'updated_at' => '2026-12-09 10:00:00']);
        $this->number++;

        return DB::table('plexus_versions')->insertGetId([
            'flow_id' => $this->flow, 'number' => $this->number, 'graph' => '{"nodes":[],"edges":[]}', 'layout' => '{}',
            'knowledge' => $knowledge, 'host' => '{}', 'hash' => hash('sha256', (string) $this->number), 'state' => 'draft',
            'skills' => $skills, 'created_at' => '2026-12-09 10:00:00', 'updated_at' => '2026-12-09 10:00:00',
        ]);
    }

    /** A version holding one skill, under a name of its own, and one copy of the library's base faq. */
    private function holding(int $n): int
    {
        return $this->stored(
            json_encode(["skill-{$n}" => ['description' => "Skill {$n}.", 'instructions' => 'Short.', 'tools' => []]]),
            json_encode(['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.txt', 'text' => "Text {$n}."]]]]),
        );
    }

    /** @return list<array{version_id: int, kind: string, name: string, digest: ?string}> the table's rows, in one order */
    private function rows(): array
    {
        $rows = DB::table('plexus_version_copies')->get(['version_id', 'kind', 'name', 'digest'])
            ->map(fn ($row) => ['version_id' => (int) $row->version_id, 'kind' => $row->kind, 'name' => $row->name, 'digest' => $row->digest])->all();

        return self::sorted($rows);
    }

    /** @return list<array{version_id: int, kind: string, name: string, digest: ?string}> rowsOf() of each stored version, in the same order */
    private function expected(): array
    {
        $rows = [];
        foreach (DB::table('plexus_versions')->orderBy('id')->get(['id', 'skills', 'knowledge']) as $version) {
            array_push($rows, ...VersionCopies::rowsOf((int) $version->id, $version->skills, $version->knowledge));
        }

        return self::sorted($rows);
    }

    private static function sorted(array $rows): array
    {
        usort($rows, fn (array $a, array $b) => [$a['version_id'], $a['kind'], $a['name']] <=> [$b['version_id'], $b['kind'], $b['name']]);

        return $rows;
    }

    // Fails without: the fill in up()
    public function test_versions_inserted_by_query_before_the_table_are_found_after_up()
    {
        $this->withoutCopiesMigration(function () {
            $this->stored(json_encode(['draft-message' => ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => ['a']]]));
            $this->stored(null, json_encode(['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.txt', 'text' => 'one']]]]));
            $this->holding(3);

            $this->copiesUp();

            $this->assertCount(4, $this->expected());
            $this->assertSame($this->expected(), $this->rows());
        });
    }

    // Fails without: chunkById(25) (tried with 100: one select)
    public function test_sixty_versions_are_filled_over_three_chunks()
    {
        $this->withoutCopiesMigration(function () {
            for ($n = 1; $n <= 60; $n++) {
                $this->holding($n);
            }
            $selects = 0;
            DB::listen(function (QueryExecuted $query) use (&$selects) {
                $selects += preg_match('/^select .* from [`"]plexus_versions[`"]/', $query->sql);
            });

            // 25, 25 and 10: chunkById asks once more only when a chunk is full and the next is empty.
            $this->copiesUp();

            $this->assertSame(3, $selects);
            $this->assertCount(120, $this->rows());
            $this->assertSame($this->expected(), $this->rows());
        });
    }

    // Fails without: the hasTable() before Schema::create() (it throws) and the chunk's delete (it doubles)
    public function test_running_the_migration_twice_leaves_no_duplicate()
    {
        $this->withoutCopiesMigration(function () {
            for ($n = 1; $n <= 3; $n++) {
                $this->holding($n);
            }
            $this->copiesUp();
            $first = $this->rows();

            $this->copiesUp();

            $this->assertCount(6, $first);
            $this->assertSame($first, $this->rows());
            $this->assertSame(6, DB::table('plexus_version_copies')->count());
        });
    }

    // Fails without: the chunk's delete before its insert
    public function test_a_fill_stopped_part_way_is_completed_by_running_the_migration_again()
    {
        // As a start killed during the fill leaves it: the table exists, the migration is not recorded, the rows of the
        // second half of the versions are missing and one row stands that is stale. MariaDB and MySQL do not roll a
        // CREATE TABLE back, so a killed start may leave the table there: that is why up() asks hasTable() first.
        $this->withoutCopiesMigration(function () {
            $ids = [];
            for ($n = 1; $n <= 30; $n++) {
                $ids[] = $this->holding($n);
            }
            $this->copiesUp();
            DB::table('plexus_version_copies')->whereIn('version_id', array_slice($ids, 15))->delete();
            DB::table('plexus_version_copies')->insert(['version_id' => $ids[3], 'kind' => 'skill', 'name' => 'skill-4', 'digest' => str_repeat('0', 64)]);
            $this->assertCount(31, $this->rows());

            $this->copiesUp();

            $this->assertCount(60, $this->rows());
            $this->assertSame($this->expected(), $this->rows());
        });
    }

    // Fails without: rowsOf()'s checks, row by row below, each tried by hand on SQLite; the rows no single line guards are pins.
    public function test_up_throws_on_nothing_a_stored_version_can_hold()
    {
        Exceptions::fake();
        $this->withoutCopiesMigration(function () {
            $copy = ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => []];
            // Both null (the knowledge column is not nullable, so it holds the JSON null). A pin: json_decode() of null
            // only deprecates, and null holds nothing either way; decoded()'s null check keeps the deprecation away.
            $this->stored(null, 'null');
            // A JSON string. Fails without: the knowledge loop's is_array() in rowsOf() (foreach over a string).
            $this->stored('"x"', '"x"');
            // A list of numbers. A pin: copiesOf() leaves a list of skills out and fromLibrary() refuses a number.
            $this->stored('[1, 2]', '[1, 2]');
            // An entry that is not an array. Fails without: skillDigest()'s is_array() (a digest for the text, not
            // null). For knowledge a pin: fromLibrary() refuses a number with or without its is_array().
            $this->stored('{"faq": "text"}', '{"draft": 5}');
            // A name of 300 bytes. Fails without: the name's length check in rowsOf().
            $long = str_repeat('a', 300);
            $this->stored(json_encode([$long => $copy]), json_encode([$long => ['library' => true, 'documents' => []]]));
            // The name "". Fails without: the empty name's check in rowsOf().
            $this->stored(json_encode(['' => $copy]), json_encode(['' => ['library' => true, 'documents' => []]]));
            // A library copy with no documents. Fails without: documentsDigest()'s areDocuments() (null to array_map()).
            $this->stored(null, '{"faq": {"library": true}}');
            // Text that is not JSON: only SQLite stores it; the JSON columns of MariaDB, MySQL and PostgreSQL refuse it,
            // so the row is left out there. A pin: json_decode() gives null for it, which holds nothing.
            if (DB::connection()->getDriverName() === 'sqlite') {
                $this->stored('{"draft": {"descr', 'not json');
            }

            $this->copiesUp();

            $this->assertSame($this->expected(), $this->rows());
            // The entry that is not an array is held, as copiesOf() counts it; the copy with no documents is the
            // library's, as fromLibrary() reads it; neither has a digest.
            $this->assertSame([
                ['kind' => 'skill', 'name' => 'faq', 'digest' => null],
                ['kind' => 'knowledge', 'name' => 'faq', 'digest' => null],
            ], array_map(fn (array $row) => ['kind' => $row['kind'], 'name' => $row['name'], 'digest' => $row['digest']], $this->rows()));
        });
        Exceptions::assertNothingReported();
    }

    // Fails without: the try around the chunk's transaction in up()
    public function test_a_chunk_that_cannot_be_written_is_reported_and_the_fill_goes_on()
    {
        Exceptions::fake();
        $this->withoutCopiesMigration(function () {
            $ids = [];
            for ($n = 1; $n <= 30; $n++) {
                $ids[] = $this->holding($n);
            }
            $thrown = false;
            DB::connection()->beforeExecuting(function (string $query) use (&$thrown) {
                if (! $thrown && preg_match('/^insert into [`"]plexus_version_copies[`"]/', $query)) {
                    $thrown = true;

                    throw new \RuntimeException('The first chunk cannot be written.');
                }
            });

            $this->copiesUp();

            Exceptions::assertReportedCount(1);
            Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The first chunk cannot be written.');
            $held = array_values(array_unique(array_column($this->rows(), 'version_id')));
            $this->assertSame(array_slice($ids, 25), $held, 'The second chunk has its rows and the first none.');

            // The migration's up() called again by the test: the table is there, so it only fills, and writes every
            // version's rows again, as plexus:copies would. A host's second migrate would not call it: the migration is
            // recorded, so there only plexus:copies writes the passed-over group.
            $this->copiesUp();

            $this->assertCount(60, $this->rows());
            $this->assertSame($this->expected(), $this->rows());
        });
    }
}
