<?php

namespace NeuroMomentum\Plexus;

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

    private static function decoded(?string $json): mixed
    {
        return $json === null ? null : json_decode($json, true);
    }
}
