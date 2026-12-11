<?php

namespace NeuroMomentum\Plexus\Skills;

use Illuminate\Database\QueryException;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Every skill there is: those saved in the dashboard (plexus_skills) and those of the SKILL.md directories of
 * config('plexus.skills.paths'); without the table (the migration not yet run), none at all. A file wins a
 * name: the database skill of that name is listed hidden and is never given to an agent. What is read is kept for as
 * long as the instance lives, so make one where it is needed: a long-lived worker that held one would keep a stale
 * library.
 */
class Library
{
    /**
     * The most of a SKILL.md that is read, as laravel/ai reads at most of a skill's bundled file; and so the most a
     * skill's instructions may be, a row's as a file's.
     */
    private const MAX_BYTES = 256 * 1024;

    /** @var list<LibrarySkill>|null every skill, sorted by name, once read */
    private ?array $skills = null;

    /** @return list<LibrarySkill> every skill of both places, sorted by name; a file's before a hidden row of its name */
    public function all(): array
    {
        if ($this->skills !== null) {
            return $this->skills;
        }

        // Without its table the migration that also adds the column a version holds a skill in has not run: no skill
        // could be held, so none is offered, not even a file's.
        $rows = $this->rowsIfMigrated();
        if ($rows === null) {
            return $this->skills = [];
        }

        $files = $this->files();
        $names = array_flip(array_map(fn (LibrarySkill $skill) => $skill->name, $files));
        $skills = [...$files, ...array_map(fn (Skill $row) => $this->fromRow($row, isset($names[$row->name])), $rows)];

        // A stable sort: of one name, the files keep the order they were read in and come before the row.
        usort($skills, fn (LibrarySkill $a, LibrarySkill $b) => strcmp($a->name, $b->name));

        return $this->skills = $skills;
    }

    /**
     * The rows of plexus_skills; null when the table does not exist, as on a host that has updated and not yet run the
     * migration, whose dashboard must still be built. Outside a transaction the schema is asked only once the read has
     * failed, so the ordinary read is one query, and a failure of any other cause is thrown on as it is. Inside one (a
     * host may import within its own) the schema is asked first: on PostgreSQL a failed statement aborts the open
     * transaction, and the question after it would fail too.
     *
     * @return list<Skill>|null
     */
    private function rowsIfMigrated(): ?array
    {
        $skill = new Skill;
        $connection = $skill->getConnection();
        if ($connection->transactionLevel() > 0) {
            return $connection->getSchemaBuilder()->hasTable($skill->getTable()) ? $this->rows() : null;
        }

        try {
            return $this->rows();
        } catch (QueryException $failure) {
            if ($connection->getSchemaBuilder()->hasTable($skill->getTable())) {
                throw $failure;
            }

            return null;
        }
    }

    /** @return list<Skill> every row of plexus_skills */
    protected function rows(): array
    {
        return Skill::query()->get()->all();
    }

    /**
     * The skill an agent may be given by this name: the file's when a file has it, else the database's; null when
     * there is none or it has a problem. A broken file is never replaced by the text of the database.
     */
    public function find(string $name): ?LibrarySkill
    {
        foreach ($this->all() as $skill) {
            if ($skill->name === $name && ! $skill->hidden) {
                return $skill->problem === null ? $skill : null;
            }
        }

        return null;
    }

    /**
     * What keeps a skill from being sound: its name, description, instructions and tools against the rule. Tools
     * left out are none; tools present and null are a problem, as a row's are. The library's own skills (a row written
     * or read, a file read) are measured too: instructions of at most 256 KiB. A copy a version holds is not
     * ($measured false): kept from the version before or carried by an import, it is held as it was.
     *
     * @return list<string>
     */
    public static function problemsOf(array $skill, bool $measured = true): array
    {
        $problems = [];

        $name = $skill['name'] ?? null;
        if (! is_string($name) || strlen($name) > 64 || preg_match('/\A[a-z0-9]+(-[a-z0-9]+)*\z/', $name) !== 1) {
            $problems[] = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters';
        } elseif (ctype_digit($name)) {
            // PHP makes such a key ("0", "12") an integer: a version's map of copies would be written as a JSON list,
            // and its own export could not be imported.
            $problems[] = 'name must not be digits only';
        }

        // Text that is not UTF-8 could not be encoded as JSON, where a version keeps its copy.
        $description = $skill['description'] ?? null;
        if (! is_string($description) || trim($description) === '') {
            $problems[] = 'description must be a non-empty string';
        } elseif (! mb_check_encoding($description, 'UTF-8')) {
            $problems[] = 'description must be valid UTF-8';
        } elseif (mb_strlen($description) > 1024) {
            $problems[] = 'description must be at most 1024 characters';
        }

        $instructions = $skill['instructions'] ?? null;
        if (! is_string($instructions) || trim($instructions) === '') {
            $problems[] = 'instructions must be a non-empty string';
        } elseif (! mb_check_encoding($instructions, 'UTF-8')) {
            $problems[] = 'instructions must be valid UTF-8';
        } elseif ($measured && strlen($instructions) > self::MAX_BYTES) {
            // In bytes, the most of a SKILL.md read: a row is held to what a file may be.
            $problems[] = 'instructions must be at most 256 KiB';
        }

        // Left out, tools are none; present, even null, they must be a list of names of UTF-8, as a version keeps them
        // in JSON: a name that is not is never rewritten into another.
        if (array_key_exists('tools', $skill) && ! self::isToolList($skill['tools'])) {
            $problems[] = 'tools must be a list of tool names';
        }

        return $problems;
    }

    /** @phpstan-assert-if-true list<string> $tools */
    private static function isToolList(mixed $tools): bool
    {
        return is_array($tools) && array_is_list($tools)
            && array_filter($tools, fn ($tool) => ! is_string($tool) || ! mb_check_encoding($tool, 'UTF-8')) === [];
    }

    /**
     * Text as it is listed: what is not UTF-8 is replaced, so a list holding a broken skill can still be encoded. The
     * dashboard cleans other text it did not write (a path, a tool's description) the same way.
     */
    public static function text(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }

    /**
     * A path as the dashboard writes it: relative to the application's base path when it lies under it, else whole. A
     * file's path is shown so, and so is the directory a sentence of a name taken names.
     */
    public static function shown(string $path): string
    {
        $bases = array_unique(array_filter([rtrim(base_path(), '/'), rtrim((string) realpath(base_path()), '/')]));
        foreach ($bases as $base) {
            if (str_starts_with($path, $base.'/')) {
                return substr($path, strlen($base) + 1);
            }
        }

        return $path;
    }

    private function fromRow(Skill $row, bool $hidden): LibrarySkill
    {
        $tools = $row->tools;
        $problems = self::problemsOf(['name' => $row->name, 'description' => $row->description, 'instructions' => $row->instructions, 'tools' => $tools]);

        return new LibrarySkill(
            name: self::text((string) $row->name),
            description: self::text((string) $row->description),
            instructions: self::text((string) $row->instructions),
            tools: self::isToolList($tools) ? $tools : [],
            origin: 'database',
            problem: $problems === [] ? null : implode('; ', $problems),
            hidden: $hidden,
            author: $row->author,
            savedAt: self::savedAt($row),
            id: is_int($row->getKey()) ? $row->getKey() : null,
        );
    }

    /** When the row was saved last, ISO 8601 in UTC; null when the stored value cannot be read as a time, never thrown. */
    private static function savedAt(Skill $row): ?string
    {
        try {
            return $row->updated_at?->copy()->utc()->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<LibrarySkill> the skills of every SKILL.md directory, path by path, each path's in name order */
    private function files(): array
    {
        $skills = [];
        $first = [];
        $read = [];

        foreach (PlexusConfig::skillPaths() as $path) {
            // A directory named twice (again, with a trailing slash, through a link) is read once.
            $real = is_string($path) ? realpath($path) : false;
            if ($real === false || isset($read[$real])) {
                continue;
            }
            $read[$real] = true;
            // A path that cannot be listed holds no skills, as one that does not exist: what is on disk never throws.
            $entries = is_dir($real) ? @scandir($real) : false;
            if ($entries === false) {
                continue;
            }
            foreach ($entries as $entry) {
                // The resolved path: the one read.
                $directory = $real.'/'.$entry;
                // As laravel/ai's glob of */SKILL.md: a hidden directory is not read.
                if (str_starts_with($entry, '.') || ! is_file($directory.'/SKILL.md')) {
                    continue;
                }

                [$skill, $problems] = $this->fromDirectory($directory);
                if (isset($first[$skill['name']])) {
                    $problems[] = "name \"{$skill['name']}\" is taken by the SKILL.md in {$first[$skill['name']]}, which is read first";
                } else {
                    // Named as the file's own path is written: under the directory as configured, not as resolved,
                    // and relative to the application when under it.
                    $first[$skill['name']] = self::shown(rtrim($path, '/').'/'.$entry);
                }

                $skills[] = new LibrarySkill(
                    name: self::text($skill['name']),
                    description: self::text($skill['description']),
                    instructions: self::text($skill['instructions']),
                    tools: $skill['tools'],
                    origin: 'files',
                    // A directory's name is bytes from the disk: in a path or a sentence it is cleaned as text is.
                    problem: $problems === [] ? null : self::text(implode('; ', $problems)),
                    // Under the directory as configured, not as resolved: the page names it as the paths are named.
                    path: self::text(rtrim($path, '/').'/'.$entry.'/SKILL.md'),
                );
            }
        }

        return $skills;
    }

    /**
     * A SKILL.md read as laravel/ai reads it (front matter between two lines of ---, the rest the instructions), and
     * its `tools` besides. Nothing here throws: what cannot be used is said.
     *
     * @return array{array{name: string, description: string, instructions: string, tools: list<string>}, list<string>}
     */
    private function fromDirectory(string $directory): array
    {
        $skill = ['name' => basename($directory), 'description' => '', 'instructions' => '', 'tools' => []];

        // Opened once, not checked and then opened: a file that vanishes or is locked in between is said, not thrown.
        // Its size is that of the open file, so one larger than the SDK reads is never read whole.
        $handle = @fopen($directory.'/SKILL.md', 'rb');
        if ($handle === false) {
            return [$skill, ['SKILL.md cannot be read']];
        }
        try {
            $size = @fstat($handle)['size'] ?? null;
            if (is_int($size) && $size > self::MAX_BYTES) {
                return [$skill, ['SKILL.md is larger than 256 KiB']];
            }
            $content = @stream_get_contents($handle, self::MAX_BYTES + 1);
        } finally {
            fclose($handle);
        }
        if ($content === false) {
            return [$skill, ['SKILL.md cannot be read']];
        }
        if (strlen($content) > self::MAX_BYTES) {
            return [$skill, ['SKILL.md is larger than 256 KiB']];
        }
        // A file written on Windows is read as the same file with Unix line endings, and one an editor began with
        // UTF-8's byte-order mark as the same file without it.
        $content = str_replace("\r\n", "\n", $content);
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (! preg_match('/\A---\R(.*?)\R---\R?(.*)\z/s', $content, $matches)) {
            return [$skill, ['SKILL.md must begin with front matter between two lines of ---']];
        }
        $skill['instructions'] = trim($matches[2]);

        try {
            $front = $this->frontMatter($matches[1]);
        } catch (Throwable $e) {
            return [$skill, ['the front matter is not YAML: '.$e->getMessage()]];
        }
        if (! is_array($front) || ($front !== [] && array_is_list($front))) {
            return [$skill, ['the front matter must be keys and values']];
        }

        // As laravel/ai: a name left out or blank is the directory's. One that is not a string is listed as it reads
        // and fails the rule.
        $name = $front['name'] ?? null;
        $name = is_string($name) && trim($name) === '' ? null : $name;
        if (is_scalar($name)) {
            $skill['name'] = (string) $name;
        }
        $description = $front['description'] ?? null;
        $skill['description'] = is_string($description) ? $description : '';
        $tools = $front['tools'] ?? [];

        $problems = self::problemsOf([
            'name' => $name ?? $skill['name'],
            'description' => $description,
            'instructions' => $skill['instructions'],
            'tools' => $tools,
        ]);
        if (self::isToolList($tools)) {
            $skill['tools'] = $tools;
        }

        return [$skill, $problems];
    }

    /** The front matter as YAML: anything the parser throws is the file's problem, never the caller's. */
    protected function frontMatter(string $yaml): mixed
    {
        return Yaml::parse($yaml);
    }
}
