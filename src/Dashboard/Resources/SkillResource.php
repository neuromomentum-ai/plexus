<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Contracts\Container\Container;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Skills\LibrarySkill;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\ToolDescriptions;
use NeuroMomentum\Plexus\VersionCopies;

/**
 * The library's skills as the dashboard shows them, with the versions that hold a copy under each name. A read of
 * `plexus_version_copies`: a version written by query has no row, or a stale one, until `plexus:copies` runs. Stored
 * skills that are no map hold nothing; an odd copy in a map is held, and never the library's.
 */
final class SkillResource
{
    /** The most bytes of a name a skill's address carries: what one segment of a path holds on most filesystems. */
    public const LONGEST = Lengths::LINE;

    /**
     * What each listed name's holders come to, once read: the versions, the flows (by id, with the flow's name) and
     * how many copies are not the library's text.
     *
     * @var array<string, array{versions: int, flows: array<int, ?string>, differing: int}>|null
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
        return self::toolDescriptions($registry, $container)->of($name);
    }

    /** The container's scoped {@see ToolDescriptions} for its own registry, else a one-off for the one given. */
    public static function toolDescriptions(Registry $registry, Container $container): ToolDescriptions
    {
        if ($container->bound(Registry::class) && $container->make(Registry::class) === $registry) {
            return $container->make(ToolDescriptions::class);
        }

        return new ToolDescriptions($registry, $container);
    }

    /**
     * The copies a version stores, by name, as stored; skills that are not a map hold none. A name of digits is an
     * integer key, as PHP makes it, so a caller casts it. {@see VersionCopies::rowsOf()} and, through it, the
     * migration `2026_12_09_000001_create_plexus_version_copies` depend on this meaning.
     *
     * @return array<int|string, mixed>
     */
    public static function copiesOf(mixed $stored): array
    {
        return Json::isObject($stored) ? $stored : [];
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
     * @param  array{versions: int, flows: array<int, ?string>, differing: int}|null  $held  what the skill's holders come to; null reads them with the list's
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
            'held' => VersionCopies::said($held ?? $this->heldByName()[$skill->name] ?? VersionCopies::none(), 'older'),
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

    /**
     * What each listed name's holders come to, from one read of the copies ({@see VersionCopies::counted()}).
     *
     * @return array<string, array{versions: int, flows: array<int, ?string>, differing: int}>
     */
    private function heldByName(): array
    {
        if ($this->held !== null) {
            return $this->held;
        }

        $firsts = $this->firsts();
        $held = [];
        foreach (VersionCopies::counted(VersionCopies::SKILL, array_map('strval', array_keys($firsts))) as $copy) {
            $older = ! self::isLibrarys($copy['digest'], self::digestOf($firsts[$copy['name']]));
            $held[$copy['name']] ??= VersionCopies::none();
            VersionCopies::add($held[$copy['name']], $older, $copy['copies'], $copy['flow_id'], $copy['flow_name']);
        }

        return $this->held = $held;
    }

    /** Whether a stored copy's digest is the library's; a copy that is not an array has none, and is never the library's. */
    private static function isLibrarys(?string $digest, ?string $library): bool
    {
        return $digest !== null && $digest === $library;
    }

    /**
     * The versions that hold a copy under exactly this name ({@see VersionCopies::holding()}), with each copy weighed
     * against the skill the library shows first under the name, and what they come to.
     *
     * @return array{versions: list<array<string, mixed>>, held: array{versions: int, flows: array<int, ?string>, differing: int}}
     */
    private function holdersOf(string $name, LibrarySkill $skill): array
    {
        $digest = self::digestOf($skill);
        $versions = [];
        $held = VersionCopies::none();
        foreach (VersionCopies::holding(VersionCopies::SKILL, $name) as $copy) {
            $same = self::isLibrarys($copy['digest'], $digest);
            VersionCopies::add($held, ! $same, 1, $copy['flow_id'], $copy['version']['flow']['name']);
            $versions[] = [...$copy['version'], 'same' => $same];
        }

        return ['versions' => $versions, 'held' => $held];
    }
}
