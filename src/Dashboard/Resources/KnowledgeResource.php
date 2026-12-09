<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Knowledge\LibraryBase;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\VersionCopies;

/**
 * The library's knowledge bases as the dashboard shows them, with the versions that hold a copy of each. A read: the
 * library is read once for this resource. The versions that hold a copy of each base are read from
 * `plexus_version_copies` in one query, joined to their versions and flows: no version's JSON is read. A version
 * written by query has no row, or a stale one, until `plexus:copies` runs. Before that table's migration has run, no
 * version holds. What a version stores is data, not a shape to trust: a copy that is not of the library's, a base of an
 * odd shape and knowledge that is not a map hold nothing here; none of it throws.
 */
final class KnowledgeResource
{
    public function __construct(private readonly KnowledgeLibrary $library) {}

    /**
     * Every base the library lists, in its order, with no text.
     *
     * @return array{bases: list<array<string, mixed>>}
     */
    public function list(): array
    {
        $bases = $this->library->bases();
        $holders = $this->holders(array_map(fn (LibraryBase $base) => $base->name, $bases));

        return ['bases' => array_map(fn (LibraryBase $base) => $this->listed($base, $holders[$base->name] ?? ['versions' => 0, 'flows' => [], 'behind' => 0]), $bases)];
    }

    /**
     * The base of exactly this name with its documents and the versions that hold a copy of it; null when the library
     * has none. The caller has asked the name's rule: this does not.
     *
     * @return array<string, mixed>|null
     */
    public function detail(string $name): ?array
    {
        $found = $this->library->base($name);
        if ($found === null) {
            return null;
        }

        ['versions' => $versions, 'held' => $held] = $this->holdersOf($name);
        // By the flow's name and slug, then the newest version first.
        usort($versions, fn (array $a, array $b) => strcmp((string) $a['flow']['name'], (string) $b['flow']['name'])
            ?: strcmp((string) $a['flow']['slug'], (string) $b['flow']['slug'])
            ?: $b['number'] <=> $a['number']);

        return [
            ...$this->listed($found['base'], $held),
            // What a write asks back for the description and the order; each document's is in its own entry.
            'stamp' => $found['stamp'],
            'contents' => $found['contents'],
            'versions' => $versions,
        ];
    }

    /**
     * @param  array{versions: int, flows: array<int, ?string>, behind: int}  $held
     * @return array<string, mixed>
     */
    private function listed(LibraryBase $base, array $held): array
    {

        return [
            'id' => $base->id,
            'name' => $base->name,
            'description' => $base->description,
            'documents' => $base->documents,
            'bytes' => $base->bytes,
            'author' => $base->author,
            'saved_at' => $base->savedAt,
            // A row written by hand under a name the rule refuses is listed and has no page.
            'openable' => KnowledgeLibrary::problemsOfBase(['name' => $base->name]) === [],
            'held' => [
                'versions' => $held['versions'],
                'flows' => count($held['flows']),
                'flow' => count($held['flows']) === 1 ? array_values($held['flows'])[0] : null,
                'behind' => $held['behind'],
            ],
            // What a rename or a description asks, and what a delete asks.
            'stamp' => $base->stamp,
            'latest' => $base->latest,
        ];
    }

    /** The query of the copies of bases, joined to their versions and (inner) to their flows. */
    private function joined(): Builder
    {
        return DB::connection(config('plexus.connection'))->table(VersionCopies::TABLE)
            ->join('plexus_versions', 'plexus_versions.id', '=', VersionCopies::TABLE.'.version_id')
            ->join('plexus_flows', 'plexus_flows.id', '=', 'plexus_versions.flow_id')
            ->where(VersionCopies::TABLE.'.kind', VersionCopies::KNOWLEDGE);
    }

    /**
     * How a copy with this digest stands to the library's documents of the base, as {@see Version::againstLibrary()}
     * says it: `gone` when the library holds no document of it, `behind` when they differ, else `same`. A digest that
     * is null (documents that are no list) is never the library's. The library's are read once a name.
     *
     * @param  array<string, array{gone: bool, digest: ?string}>  $library  what the library holds of each name asked so far
     * @return 'same'|'behind'|'gone'
     */
    private function standing(string $name, ?string $digest, array &$library): string
    {
        if (! isset($library[$name])) {
            $documents = $this->library->documents($name);
            $library[$name] = ['gone' => $documents === null, 'digest' => $documents === null ? null : VersionCopies::documentsDigest($documents)];
        }

        return match (true) {
            $library[$name]['gone'] => 'gone',
            $digest === null || $digest !== $library[$name]['digest'] => 'behind',
            default => 'same',
        };
    }

    /**
     * The versions that hold a copy of the library's under each of these names, which the library lists, from one read
     * of `plexus_version_copies` joined to their versions and flows: no version's JSON is read. The rows are grouped by
     * the name as bytes where the database compares names by a collation (MySQL and MariaDB), and each is kept in PHP
     * only when its name is exactly a listed name. A version whose flow's row is gone is passed over by the join. The
     * documents of a base no version holds are never read, and those of one are read once. An empty list of names reads
     * nothing, and before the table's migration no version holds.
     *
     * @param  list<string>  $names
     * @return array<string, array{versions: int, flows: array<int, ?string>, behind: int}>
     */
    private function holders(array $names): array
    {
        if ($names === [] || ! VersionCopies::here()) {
            return [];
        }

        $query = $this->joined();
        $name = $query->getGrammar()->wrap(VersionCopies::TABLE.'.name');
        $bytes = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? "cast({$name} as binary)" : $name;
        $rows = $query->whereIn(VersionCopies::TABLE.'.name', $names)
            ->groupBy($query->raw($bytes), VersionCopies::TABLE.'.digest', 'plexus_flows.id', 'plexus_flows.name')
            ->select([
                $query->raw("{$bytes} as copy_name"),
                VersionCopies::TABLE.'.digest as copy_digest',
                'plexus_flows.id as flow_id',
                'plexus_flows.name as flow_name',
                $query->raw('count(*) as copies'),
            ])->get();

        $listed = array_fill_keys($names, true);
        $library = [];
        $held = [];
        foreach ($rows as $row) {
            $copy = (string) $row->copy_name;
            if (! isset($listed[$copy])) {
                continue;
            }
            $held[$copy] ??= ['versions' => 0, 'flows' => [], 'behind' => 0];
            $held[$copy]['versions'] += (int) $row->copies;
            $held[$copy]['flows'][(int) $row->flow_id] = $row->flow_name;
            if ($this->standing($copy, $row->copy_digest, $library) === 'behind') {
                $held[$copy]['behind'] += (int) $row->copies;
            }
        }

        return $held;
    }

    /**
     * The versions that hold a copy of exactly this base, from one read of the copies joined to the versions and flows,
     * each with how its copy stands to the library, and what they come to.
     *
     * @return array{versions: list<array<string, mixed>>, held: array{versions: int, flows: array<int, ?string>, behind: int}}
     */
    private function holdersOf(string $name): array
    {
        $versions = [];
        $held = ['versions' => 0, 'flows' => [], 'behind' => 0];
        if (VersionCopies::here()) {
            $rows = $this->joined()->where(VersionCopies::TABLE.'.name', $name)->select([
                'plexus_versions.id', 'plexus_versions.number', 'plexus_versions.hash', 'plexus_versions.state',
                'plexus_flows.id as flow_id', 'plexus_flows.slug as flow_slug', 'plexus_flows.name as flow_name',
                VersionCopies::TABLE.'.name as copy_name', VersionCopies::TABLE.'.digest as copy_digest',
            ])->get();
            $library = [];
            foreach ($rows as $row) {
                // The collation of MySQL and MariaDB also finds `FAQ` and `faq ` under `faq`: only exactly the name is held.
                if ($row->copy_name !== $name) {
                    continue;
                }
                $standing = $this->standing($name, $row->copy_digest, $library);
                $held['versions']++;
                $held['flows'][(int) $row->flow_id] = $row->flow_name;
                $held['behind'] += $standing === 'behind' ? 1 : 0;
                $versions[] = [
                    'id' => (int) $row->id,
                    'number' => (int) $row->number,
                    'hash' => $row->hash,
                    'state' => $row->state,
                    'flow' => ['slug' => $row->flow_slug, 'name' => $row->flow_name],
                    'library' => $standing,
                ];
            }
        }

        return ['versions' => $versions, 'held' => $held];
    }
}
