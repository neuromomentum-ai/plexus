<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Skills\LibrarySkill;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\ToolDescriptions;
use NeuroMomentum\Plexus\VersionCopies;

/**
 * The library's skills as the dashboard shows them, with the versions that hold a copy under each name. A read: the
 * library is read once for this resource. The versions that hold a copy under each name are read from
 * `plexus_version_copies` in one query, joined to their versions and flows: no version's JSON is read. A version
 * written by query has no row, or a stale one, until `plexus:copies` runs. Before that table's migration has run, no
 * version holds. What a version stores is data, not a shape to trust: an odd copy is held and is not the library's
 * text, and stored skills that are not a map of names hold nothing; none of it throws.
 */
final class SkillResource
{
    /** The most bytes of a name a skill's address carries: what one segment of a path holds on most filesystems. */
    public const LONGEST = Lengths::LINE;

    /**
     * What each listed name's holders come to, once read: the versions, the flows (by id, with the flow's name) and
     * how many copies are not the library's text.
     *
     * @var array<string, array{versions: int, flows: array<int, ?string>, older: int}>|null
     */
    private ?array $held = null;

    public function __construct(
        private readonly Registry $registry,
        private readonly Container $container,
        private readonly Library $library,
    ) {}

    /**
     * Every skill {@see Library::all()} lists, in its order, and the configured directories of SKILL.md files.
     *
     * @return array{skills: list<array<string, mixed>>, paths: list<string>}
     */
    public function list(): array
    {
        $skills = $this->library->all();

        return [
            'skills' => array_map(fn (LibrarySkill $skill) => $this->listed($skill), $skills),
            'paths' => self::paths(),
        ];
    }

    /**
     * The skill {@see Library::all()} lists first under this name (a file before the row it hides), with its
     * instructions, its tools described, and the versions that hold a copy under the name; null when there is none. A
     * skill with a problem is answered with it, and with what of it could be read.
     *
     * @return array<string, mixed>|null
     */
    public function detail(string $name): ?array
    {
        $skill = $this->first($name);
        if ($skill === null) {
            return null;
        }

        ['versions' => $versions, 'held' => $held] = $this->holdersOf($name, $skill);
        // By the flow's name and slug, then the newest version first.
        usort($versions, fn (array $a, array $b) => strcmp((string) $a['flow']['name'], (string) $b['flow']['name'])
            ?: strcmp((string) $a['flow']['slug'], (string) $b['flow']['slug'])
            ?: $b['number'] <=> $a['number']);

        return [
            ...$this->listed($skill, $held),
            'instructions' => $skill->instructions,
            'tools' => array_map(fn (string $tool) => [
                'name' => $tool,
                'description' => $this->registry->hasTool($tool) ? self::toolDescription($this->registry, $this->container, $tool) : null,
                'registered' => $this->registry->hasTool($tool),
            ], $skill->tools),
            'versions' => $versions,
        ];
    }

    /**
     * The description a registered tool gives the model, read once a request by {@see ToolDescriptions}, which makes
     * the tool as a run makes it; null when it cannot be read. That memo is used only when the registry given is the
     * container's own; a registry of the caller's own is read by a one-off instance, which keeps nothing across calls.
     */
    public static function toolDescription(Registry $registry, Container $container, string $name): ?string
    {
        if ($container->bound(Registry::class) && $container->make(Registry::class) === $registry) {
            return $container->make(ToolDescriptions::class)->of($name);
        }

        return (new ToolDescriptions($registry, $container))->of($name);
    }

    /**
     * The copies a version stores, by name, as stored: a map of names, each copy whatever it is. Stored skills that are
     * not a map (null, a list, a string, an empty map) hold none. A name of digits is an integer key, as PHP makes it,
     * so a caller casts the key to a string. {@see VersionCopies::rowsOf()}, and through it the fill of the migration
     * `2026_12_09_000001_create_plexus_version_copies`, depend on it: a change of its meaning changes what an old
     * migration writes.
     *
     * @return array<int|string, mixed>
     */
    public static function copiesOf(mixed $stored): array
    {
        return is_array($stored) && ! array_is_list($stored) ? $stored : [];
    }

    /**
     * Whether a stored copy is the library's skill: the same description, instructions and tools, the tools as ordered
     * lists. A copy that is not of that shape is not.
     */
    public static function same(mixed $copy, LibrarySkill $skill): bool
    {
        return is_array($copy)
            && ($copy['description'] ?? null) === $skill->description
            && ($copy['instructions'] ?? null) === $skill->instructions
            && ($copy['tools'] ?? null) === $skill->tools;
    }

    /** A path as the page shows it ({@see Library::shown()}). */
    public static function shown(string $path): string
    {
        return Library::shown($path);
    }

    /**
     * The configured directories of SKILL.md files as written, without a trailing slash, as a file's path names them;
     * what is not text is no path. A directory named twice (again, with a trailing slash, through a link) is named once,
     * as first named, as the library reads it once.
     *
     * @return list<string>
     */
    private static function paths(): array
    {
        $named = [];
        foreach (array_filter(PlexusConfig::skillPaths(), 'is_string') as $path) {
            $shown = self::shown(Library::text(rtrim($path, '/') ?: $path));
            $real = realpath($path);
            $named[$real === false ? "shown:{$shown}" : "real:{$real}"] ??= $shown;
        }

        return array_values(array_unique($named));
    }

    /**
     * @param  array{versions: int, flows: array<int, ?string>, older: int}|null  $held  what the skill's holders come to; null reads them with the list's
     * @return array<string, mixed> the keys of a skill both the list and one skill answer
     */
    private function listed(LibrarySkill $skill, ?array $held = null): array
    {
        return [
            'id' => $skill->id,
            'name' => $skill->name,
            'description' => $skill->description,
            'origin' => $skill->origin,
            'tools' => $skill->tools,
            'problem' => $skill->problem,
            'hidden' => $skill->hidden,
            'openable' => $this->first($skill->name) === $skill && self::carriable($skill->name),
            'author' => $skill->author,
            'saved_at' => $skill->savedAt,
            'path' => $skill->path === null ? null : self::shown($skill->path),
            'held' => self::said($held ?? $this->heldByName()[$skill->name] ?? ['versions' => 0, 'flows' => [], 'older' => 0]),
        ];
    }

    /**
     * The versions that hold a copy under the name, the flows they are of (with the flow's name when there is one), and
     * how many of the copies are not the text the library shows first under the name.
     *
     * @param  array{versions: int, flows: array<int, ?string>, older: int}  $held
     * @return array{versions: int, flows: int, flow: ?string, older: int}
     */
    private static function said(array $held): array
    {
        return [
            'versions' => $held['versions'],
            'flows' => count($held['flows']),
            'flow' => count($held['flows']) === 1 ? array_values($held['flows'])[0] : null,
            'older' => $held['older'],
        ];
    }

    /**
     * Whether one segment of the skill's address can carry the name: not empty, no slash, at most {@see self::LONGEST}
     * bytes, and not `.` or `..`, which an address resolves away before it is asked.
     */
    private static function carriable(string $name): bool
    {
        return $name !== '' && ! str_contains($name, '/') && strlen($name) <= self::LONGEST && ! in_array($name, ['.', '..'], true);
    }

    /** The skill the library lists first under the name: the page shows that one, and a copy is weighed against it. */
    private function first(string $name): ?LibrarySkill
    {
        foreach ($this->library->all() as $skill) {
            if ($skill->name === $name) {
                return $skill;
            }
        }

        return null;
    }

    /** The skill the library shows first under each name it lists, by name; none for an empty library. @return array<string, LibrarySkill> */
    private function firsts(): array
    {
        $firsts = [];
        foreach (array_reverse($this->library->all()) as $skill) {
            $firsts[$skill->name] = $skill;
        }

        return $firsts;
    }

    /** What a copy of the library's skill is compared by, as {@see VersionCopies::skillDigest()} makes it of a stored copy. */
    private static function digestOf(LibrarySkill $skill): ?string
    {
        return VersionCopies::skillDigest(['description' => $skill->description, 'instructions' => $skill->instructions, 'tools' => $skill->tools]);
    }

    /** The query of the copies of one kind, joined to their versions and (inner) to their flows. */
    private function joined(): Builder
    {
        return PlexusConfig::db()->table(VersionCopies::TABLE)
            ->join('plexus_versions', 'plexus_versions.id', '=', VersionCopies::TABLE.'.version_id')
            ->join('plexus_flows', 'plexus_flows.id', '=', 'plexus_versions.flow_id')
            ->where(VersionCopies::TABLE.'.kind', VersionCopies::SKILL);
    }

    /**
     * What each listed name's holders come to, from one read of the copies joined to their versions and flows: no
     * version's JSON is read. The rows are grouped by the name as bytes where the database compares names by a
     * collation (MySQL and MariaDB join `FAQ` and `faq ` to `faq`), and each is kept in PHP only when its name is
     * exactly a listed name. A version whose flow's row is gone is passed over by the join. An empty library reads
     * nothing, and before the table's migration no version holds.
     *
     * @return array<string, array{versions: int, flows: array<int, ?string>, older: int}>
     */
    private function heldByName(): array
    {
        if ($this->held !== null) {
            return $this->held;
        }
        $firsts = $this->firsts();
        if ($firsts === [] || ! VersionCopies::here()) {
            return $this->held = [];
        }

        $query = $this->joined();
        $name = $query->getGrammar()->wrap(VersionCopies::TABLE.'.name');
        $bytes = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? "cast({$name} as binary)" : $name;
        $rows = $query->whereIn(VersionCopies::TABLE.'.name', array_map('strval', array_keys($firsts)))
            ->groupBy($query->raw($bytes), VersionCopies::TABLE.'.digest', 'plexus_flows.id', 'plexus_flows.name')
            ->select([
                $query->raw("{$bytes} as copy_name"),
                VersionCopies::TABLE.'.digest as copy_digest',
                'plexus_flows.id as flow_id',
                'plexus_flows.name as flow_name',
                $query->raw('count(*) as copies'),
            ])->get();

        $held = [];
        foreach ($rows as $row) {
            $copy = (string) $row->copy_name;
            if (isset($firsts[$copy])) {
                self::add($held, $copy, (int) $row->copies, (int) $row->flow_id, $row->flow_name, $row->copy_digest, self::digestOf($firsts[$copy]));
            }
        }

        return $this->held = $held;
    }

    /**
     * Counts `$copies` copies of a flow under a name: held by that many versions, of that flow, and older when the
     * copy's digest is not the library's (a copy that is not an array has none, and is never the library's).
     *
     * @param  array<string, array{versions: int, flows: array<int, ?string>, older: int}>  $held
     */
    private static function add(array &$held, string $name, int $copies, int $flow, ?string $flowName, ?string $digest, ?string $library): void
    {
        $held[$name] ??= ['versions' => 0, 'flows' => [], 'older' => 0];
        $held[$name]['versions'] += $copies;
        $held[$name]['flows'][$flow] = $flowName;
        if ($digest === null || $digest !== $library) {
            $held[$name]['older'] += $copies;
        }
    }

    /**
     * The versions that hold a copy under exactly this name, one read of the copies joined to the versions and flows,
     * with each copy weighed against the skill the library shows first under the name. Before the table's migration
     * none hold, and nothing is read.
     *
     * @return array{versions: list<array<string, mixed>>, held: array{versions: int, flows: array<int, ?string>, older: int}}
     */
    private function holdersOf(string $name, LibrarySkill $skill): array
    {
        $versions = [];
        $held = [];
        if (VersionCopies::here()) {
            $digest = self::digestOf($skill);
            $rows = $this->joined()->where(VersionCopies::TABLE.'.name', $name)->select([
                'plexus_versions.id', 'plexus_versions.number', 'plexus_versions.hash', 'plexus_versions.state',
                'plexus_flows.id as flow_id', 'plexus_flows.slug as flow_slug', 'plexus_flows.name as flow_name',
                VersionCopies::TABLE.'.name as copy_name', VersionCopies::TABLE.'.digest as copy_digest',
            ])->get();
            foreach ($rows as $row) {
                // The collation of MySQL and MariaDB also finds `FAQ` and `faq ` under `faq`: only exactly the name is held.
                if ($row->copy_name !== $name) {
                    continue;
                }
                self::add($held, $name, 1, (int) $row->flow_id, $row->flow_name, $row->copy_digest, $digest);
                $versions[] = [
                    'id' => (int) $row->id,
                    'number' => (int) $row->number,
                    'hash' => $row->hash,
                    'state' => $row->state,
                    'flow' => ['slug' => $row->flow_slug, 'name' => $row->flow_name],
                    'same' => $row->copy_digest !== null && $row->copy_digest === $digest,
                ];
            }
        }

        return ['versions' => $versions, 'held' => $held[$name] ?? ['versions' => 0, 'flows' => [], 'older' => 0]];
    }
}
