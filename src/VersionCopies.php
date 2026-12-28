<?php

namespace NeuroMomentum\Plexus;

use Illuminate\Database\Query\Builder;
use NeuroMomentum\Plexus\Dashboard\Resources\SkillResource;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * The table of the copies each version holds of a library skill or base, one row a copy, by name: what the library's
 * pages read to say which versions hold one. A row is made from the JSON as stored and never throws: an odd shape
 * gives the row the pages counted, or none. The digest stands for the copy's text.
 */
final class VersionCopies
{
    public const TABLE = 'plexus_version_copies';

    public const SKILL = 'skill';

    public const KNOWLEDGE = 'knowledge';

    public const NO_TABLE = 'The table plexus_version_copies is not there yet: run the migrations.';

    /** How many versions are read, and written again, in one transaction. */
    private const CHUNK = 25;

    /** How many rows one insert holds. */
    private const BATCH = 200;

    /**
     * The rows of a version from its `skills` and `knowledge` as stored: a skill key {@see SkillResource::copiesOf()}
     * reads, and a knowledge key whose base is the library's. Undecodable JSON holds none; no row for a name that is
     * empty, over 255 bytes (the column) or holds a NUL (PostgreSQL refuses it in text).
     *
     * @return list<array{version_id: int, kind: string, name: string, digest: ?string}>
     */
    public static function rowsOf(int $id, ?string $skillsJson, ?string $knowledgeJson): array
    {
        $rows = [];
        foreach (SkillResource::copiesOf(self::decoded($skillsJson)) as $name => $copy) {
            $rows[] = ['version_id' => $id, 'kind' => self::SKILL, 'name' => (string) $name, 'digest' => self::skillDigest($copy)];
        }

        // Any array, a list too, as the knowledge page reads it: a name of digits is an integer key.
        $knowledge = self::decoded($knowledgeJson);
        foreach (is_array($knowledge) ? $knowledge : [] as $name => $base) {
            if (Version::fromLibrary($base)) {
                $rows[] = ['version_id' => $id, 'kind' => self::KNOWLEDGE, 'name' => (string) $name, 'digest' => self::documentsDigest($base['documents'] ?? null)];
            }
        }

        return array_values(array_filter($rows, fn (array $row) => $row['name'] !== '' && strlen($row['name']) <= Lengths::LINE && ! str_contains($row['name'], "\0")));
    }

    /**
     * What a copy of a skill is compared by: its description, instructions and tools, as {@see SkillResource::same()}
     * compares them; null for a copy that is not an array, which is never the library's.
     */
    public static function skillDigest(mixed $copy): ?string
    {
        if (! is_array($copy)) {
            return null;
        }

        return hash('sha256', serialize([$copy['description'] ?? null, $copy['instructions'] ?? null, $copy['tools'] ?? null]));
    }

    /**
     * What a base's documents are compared by: in order, by name and text alone, as {@see Sources::same()} compares
     * them; null for what is not a list of documents, which is the same as nothing.
     */
    public static function documentsDigest(mixed $documents): ?string
    {
        if (! Sources::areDocuments($documents)) {
            return null;
        }

        return hash('sha256', serialize(array_map(fn (array $document) => [$document['name'], $document['text']], $documents)));
    }

    /** Whether the table is there: a host that has the code and has not run the migration has none. */
    public static function here(): bool
    {
        return PlexusConfig::schema()->hasTable(self::TABLE);
    }

    /**
     * The copies of exactly these names, counted by name, digest and flow, from one read, the oldest row of each group
     * first. A version whose flow is gone is passed over. No names, or no table, are no copies.
     *
     * @param  self::SKILL|self::KNOWLEDGE  $kind
     * @param  list<string>  $names
     * @return list<array{name: string, digest: ?string, flow_id: int, flow_name: ?string, copies: int}>
     */
    public static function counted(string $kind, array $names): array
    {
        if ($names === [] || ! self::here()) {
            return [];
        }

        $query = self::joined($kind);
        $name = $query->getGrammar()->wrap(self::TABLE.'.name');
        $id = $query->getGrammar()->wrap(self::TABLE.'.id');
        // The collation of MySQL and MariaDB joins `FAQ` and `faq ` to `faq`: there a name is grouped as bytes.
        $bytes = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? "cast({$name} as binary)" : $name;
        $rows = $query->whereIn(self::TABLE.'.name', $names)
            ->groupBy($query->raw($bytes), self::TABLE.'.digest', 'plexus_flows.id', 'plexus_flows.name')
            // By a number: the databases order names, and a digest that is null, each in its own way.
            ->orderBy($query->raw("min({$id})"))
            ->select([
                $query->raw("{$bytes} as copy_name"),
                self::TABLE.'.digest as copy_digest',
                'plexus_flows.id as flow_id',
                'plexus_flows.name as flow_name',
                $query->raw('count(*) as copies'),
            ])->get();

        $asked = array_fill_keys($names, true);
        $counted = [];
        foreach ($rows as $row) {
            $copy = (string) $row->copy_name;
            if (isset($asked[$copy])) {
                $counted[] = ['name' => $copy, 'digest' => $row->copy_digest, 'flow_id' => (int) $row->flow_id, 'flow_name' => $row->flow_name, 'copies' => (int) $row->copies];
            }
        }

        return $counted;
    }

    /**
     * The versions that hold a copy of exactly this name, from one read, by the flow's name and slug, the newest
     * version first: each as the pages show it, with its flow's id and the copy's digest. A version whose flow is gone
     * is passed over. No table is none.
     *
     * @param  self::SKILL|self::KNOWLEDGE  $kind
     * @return list<array{version: array{id: int, number: int, hash: string, state: string, flow: array{slug: string, name: ?string}}, flow_id: int, digest: ?string}>
     */
    public static function holding(string $kind, string $name): array
    {
        if (! self::here()) {
            return [];
        }

        $rows = self::joined($kind)->where(self::TABLE.'.name', $name)->orderBy(self::TABLE.'.id')->select([
            'plexus_versions.id', 'plexus_versions.number', 'plexus_versions.hash', 'plexus_versions.state',
            'plexus_flows.id as flow_id', 'plexus_flows.slug as flow_slug', 'plexus_flows.name as flow_name',
            self::TABLE.'.name as copy_name', self::TABLE.'.digest as copy_digest',
        ])->get();

        $holding = [];
        foreach ($rows as $row) {
            // The collation of MySQL and MariaDB also finds `FAQ` and `faq ` under `faq`: only exactly the name is held.
            if ($row->copy_name !== $name) {
                continue;
            }
            $holding[] = [
                'version' => [
                    'id' => (int) $row->id,
                    'number' => (int) $row->number,
                    'hash' => $row->hash,
                    'state' => $row->state,
                    'flow' => ['slug' => $row->flow_slug, 'name' => $row->flow_name],
                ],
                'flow_id' => (int) $row->flow_id,
                'digest' => $row->copy_digest,
            ];
        }
        // Sorted here, not by the database: its collation would order the names its own way.
        usort($holding, fn (array $a, array $b) => strcmp((string) $a['version']['flow']['name'], (string) $b['version']['flow']['name'])
            ?: strcmp((string) $a['version']['flow']['slug'], (string) $b['version']['flow']['slug'])
            ?: $b['version']['number'] <=> $a['version']['number']);

        return $holding;
    }

    /**
     * What no holder comes to; `differing` counts the copies that are not the library's.
     *
     * @return array{versions: int, flows: array<int, ?string>, differing: int}
     */
    public static function none(): array
    {
        return ['versions' => 0, 'flows' => [], 'differing' => 0];
    }

    /**
     * Adds `$copies` copies of one flow to what the holders of a name come to.
     *
     * @param  array{versions: int, flows: array<int, ?string>, differing: int}  $held
     */
    public static function add(array &$held, bool $differs, int $copies, int $flow, ?string $flowName): void
    {
        $held['versions'] += $copies;
        $held['flows'][$flow] = $flowName;
        $held['differing'] += $differs ? $copies : 0;
    }

    /**
     * What the holders come to as a page answers it: `flow` is the flow's name when they are all of one, and `$as`
     * names the count of the copies that differ.
     *
     * @param  array{versions: int, flows: array<int, ?string>, differing: int}  $held
     * @return array<string, int|string|null> versions, flows, flow and `$as`, in this order
     */
    public static function said(array $held, string $as): array
    {
        return [
            'versions' => $held['versions'],
            'flows' => count($held['flows']),
            'flow' => count($held['flows']) === 1 ? array_values($held['flows'])[0] : null,
            $as => $held['differing'],
        ];
    }

    /**
     * Writes the rows of a version just made, on its own connection, so inside draft()'s transaction: from its JSON as
     * stored. A version that holds no copy asks nothing of the schema; a host that has not run the migration has no
     * table, and nothing is written.
     */
    public static function record(Version $version): void
    {
        $raw = $version->getAttributes();
        $rows = self::rowsOf((int) $version->getKey(), $raw['skills'] ?? null, $raw['knowledge'] ?? null);
        if ($rows === [] || ! self::here()) {
            return;
        }

        foreach (array_chunk($rows, self::BATCH) as $batch) {
            $version->getConnection()->table(self::TABLE)->insert($batch);
        }
    }

    /**
     * Rewrites the table from the versions as stored, {@see self::CHUNK} at a time by id, each chunk in a transaction.
     * Rows whose version is gone are then read without locks and deleted by id, so a version being saved does not wait
     * on the whole table. `$progress` gets the versions read so far. Unlike the migration's fill it catches nothing.
     *
     * @return int how many versions got at least one row
     *
     * @throws \RuntimeException when the table is not there
     */
    public static function rebuild(?callable $progress = null): int
    {
        if (! self::here()) {
            throw new \RuntimeException(self::NO_TABLE);
        }

        $db = PlexusConfig::db();
        $read = 0;
        $written = 0;
        $db->table('plexus_versions')
            ->select(['id', 'skills', 'knowledge'])
            ->chunkById(self::CHUNK, function ($versions) use ($db, $progress, &$read, &$written) {
                $db->transaction(function () use ($db, $versions, &$written) {
                    $rows = [];
                    foreach ($versions as $version) {
                        $held = self::rowsOf((int) $version->id, is_string($version->skills) ? $version->skills : null, is_string($version->knowledge) ? $version->knowledge : null);
                        $written += $held === [] ? 0 : 1;
                        array_push($rows, ...$held);
                    }

                    $db->table(self::TABLE)->whereIn('version_id', $versions->pluck('id')->all())->delete();
                    foreach (array_chunk($rows, self::BATCH) as $batch) {
                        $db->table(self::TABLE)->insert($batch);
                    }
                });

                $read += $versions->count();
                if ($progress !== null) {
                    $progress($read);
                }
            });

        $gone = $db->table(self::TABLE)->whereNotIn('version_id', fn ($query) => $query->select('id')->from((new Version)->getTable()))
            ->distinct()->pluck('version_id')->all();
        foreach (array_chunk($gone, self::BATCH) as $ids) {
            $db->table(self::TABLE)->whereIn('version_id', $ids)->delete();
        }

        return $written;
    }

    /** The query of the copies of one kind, joined to their versions and (inner) to their flows. */
    private static function joined(string $kind): Builder
    {
        return PlexusConfig::db()->table(self::TABLE)
            ->join('plexus_versions', 'plexus_versions.id', '=', self::TABLE.'.version_id')
            ->join('plexus_flows', 'plexus_flows.id', '=', 'plexus_versions.flow_id')
            ->where(self::TABLE.'.kind', $kind);
    }

    private static function decoded(?string $json): mixed
    {
        return $json === null ? null : json_decode($json, true);
    }
}
