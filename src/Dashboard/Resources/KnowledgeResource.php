<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Knowledge\LibraryBase;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\VersionCopies;

/**
 * The library's knowledge bases as the dashboard shows them, with the versions that hold a copy of each. A read.
 * Holders come from `plexus_version_copies` in one query, so no version's JSON is read; a version written by query
 * has no row, or a stale one, until `plexus:copies` runs. Odd stored data holds nothing, and nothing throws.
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

        return ['bases' => array_map(fn (LibraryBase $base) => $this->listed($base, $holders[$base->name] ?? VersionCopies::none()), $bases)];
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

        return [
            ...$this->listed($found['base'], $held),
            // What a write asks back for the description and the order; each document's is in its own entry.
            'stamp' => $found['stamp'],
            'contents' => $found['contents'],
            'versions' => $versions,
        ];
    }

    /**
     * @param  array{versions: int, flows: array<int, ?string>, differing: int}  $held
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
            'held' => VersionCopies::said($held, 'behind'),
            // What a rename or a description asks, and what a delete asks.
            'stamp' => $base->stamp,
            'latest' => $base->latest,
        ];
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
     * What the holders of each of these listed names come to, from one read of the copies
     * ({@see VersionCopies::counted()}). The library's documents are read once for each held base.
     *
     * @param  list<string>  $names
     * @return array<string, array{versions: int, flows: array<int, ?string>, differing: int}>
     */
    private function holders(array $names): array
    {
        $library = [];
        $held = [];
        foreach (VersionCopies::counted(VersionCopies::KNOWLEDGE, $names) as $copy) {
            $name = $copy['name'];
            $held[$name] ??= VersionCopies::none();
            $behind = $this->standing($name, $copy['digest'], $library) === 'behind';
            VersionCopies::add($held[$name], $behind, $copy['copies'], $copy['flow_id'], $copy['flow_name']);
        }

        return $held;
    }

    /**
     * The versions that hold a copy of exactly this base ({@see VersionCopies::holding()}), each with how its copy
     * stands to the library, and what they come to.
     *
     * @return array{versions: list<array<string, mixed>>, held: array{versions: int, flows: array<int, ?string>, differing: int}}
     */
    private function holdersOf(string $name): array
    {
        $library = [];
        $versions = [];
        $held = VersionCopies::none();
        foreach (VersionCopies::holding(VersionCopies::KNOWLEDGE, $name) as $copy) {
            $standing = $this->standing($name, $copy['digest'], $library);
            VersionCopies::add($held, $standing === 'behind', 1, $copy['flow_id'], $copy['version']['flow']['name']);
            $versions[] = [...$copy['version'], 'library' => $standing];
        }

        return ['versions' => $versions, 'held' => $held];
    }
}
