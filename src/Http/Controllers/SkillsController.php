<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Resources\SkillResource;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;

/**
 * The library of skills, for the dashboard: read by everyone who may view, as a node's prompt is, and written behind
 * `editPlexus` by {@see store()}, {@see update()} and {@see destroy()}. A write changes plexus_skills and nothing else, and never a skill read from files: a
 * file wins its name. The library is read once a request, and once more for the answer after a write.
 */
class SkillsController
{
    /** The message of a 422 for a body that is no JSON object; its problems are those of a body of no fields. */
    private const NOT_AN_OBJECT = 'The body must be a JSON object.';

    /** How deep a body may nest; a skill's fields are flat, so a deeper one is not a skill's. */
    private const DEPTH = 64;

    /** The message of a 422 for a delete whose body is text that does not parse as JSON. */
    private const UNREAD = 'The body could not be read as JSON: nothing was deleted.';

    /**
     * How often an edit's or a delete's transaction is tried when the database refuses it for another's (a deadlock, or
     * SQLite's "database is locked", which takes no lock for update): tried again, it reads the row as the other left
     * it, so a save from an older reading is answered as stale, not as an error.
     */
    private const ATTEMPTS = 3;

    public const ROW_TAKEN = 'A skill of that name is in the library already.';

    public const FILE_TAKEN = 'A skill of that name is read from files, and files are edited in the code.';

    public const NO_TABLE = "The library's table is not there yet: run the migrations.";

    public const FILES_SKILL = 'This skill is read from files: it is edited in the code.';

    public const HIDDEN_ROW = 'A file of this name is read in its place: this one can only be deleted.';

    public const STALE = 'This skill has been saved since you opened it: your text is kept here; read the skill again before you save.';

    public const SAVED_AT = 'saved_at must be the time the skill was read';

    /**
     * The library, with whether the reader may write it and who a save would be credited to (`actor`, as a save takes
     * it: null when nobody is named), so the form can say whose name it is saved under. On a read a resolver that throws
     * (reported) or names one in text that is not UTF-8 is nobody ({@see Actor::shown()}): the library is still read.
     */
    public function index(Request $request, Registry $registry, Container $container): JsonResponse
    {
        return response()->json([
            ...(new SkillResource($registry, $container, new Library))->list(),
            'can' => $this->can($request),
            'actor' => Actor::shown($request),
        ]);
    }

    /**
     * One skill by its name, exactly as the library lists it: a name that breaks the rule is listed with its problem and
     * opened too. A name longer than any a route segment of the list carries is not looked for.
     */
    public function show(Request $request, Registry $registry, Container $container, string $name): JsonResponse
    {
        $skill = strlen($name) <= SkillResource::LONGEST ? (new SkillResource($registry, $container, new Library))->detail($name) : null;

        return $skill === null
            ? $this->missing()
            : response()->json(['skill' => $skill, 'can' => $this->can($request), 'actor' => Actor::shown($request)]);
    }

    /**
     * Makes a skill of the body's name. The name is asked of the rule first, then whether a file or a row has it; then
     * every other field's problems. Every problem is answered at once, under its field. Who saved it is the request's
     * actor, never the body.
     */
    public function store(Request $request, Registry $registry, Container $container): JsonResponse
    {
        if (! $request->isJson()) {
            return $this->notJson();
        }
        if (! $this->migrated()) {
            return $this->refused(self::NO_TABLE);
        }

        $body = $this->body($request);
        $problems = $this->problems($body, $registry, true);
        if (isset($problems['name'])) {
            return $this->unsound($problems, $this->isObject($request));
        }

        $name = $body['name'];
        $origins = $this->origins(new Library, $name);
        if (isset($origins['files'])) {
            return $this->refused(self::FILE_TAKEN);
        }
        if (isset($origins['database'])) {
            return $this->refused(self::ROW_TAKEN);
        }
        if ($problems !== []) {
            return $this->unsound($problems, $this->isObject($request));
        }

        try {
            // In a savepoint when a transaction is open: on PostgreSQL a violation aborts the whole transaction.
            Skill::query()->withSavepointIfNeeded(fn () => Skill::query()->create([
                'name' => $name,
                ...$this->fields($body),
                'author' => Actor::of($request),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Another request took the name between this one's reading and its insert.
            return $this->refused(self::ROW_TAKEN);
        }

        return response()->json(['skill' => $this->answer($registry, $container, $name)], 201);
    }

    /**
     * Saves the body over the row of the address's name, which never changes. The row is read for update, and the
     * check of `saved_at` and the write are made in one transaction, so of two saves from one reading only the first
     * passes. A file's skill is not edited, nor a row a file hides, nor a row whose stored name breaks the rule (422
     * under `name`, whatever the body: it can only be deleted). A row whose stored description, instructions or tools
     * break the rule is edited, since a sound body mends it. A save that changes nothing still moves the time and the author.
     */
    public function update(Request $request, Registry $registry, Container $container, string $name): JsonResponse
    {
        if (! $request->isJson()) {
            return $this->notJson();
        }
        if (strlen($name) > SkillResource::LONGEST) {
            return $this->missing();
        }
        if (! $this->migrated()) {
            return $this->refused(self::NO_TABLE);
        }

        $body = $this->body($request);
        $skill = new Skill;

        $refusal = $skill->getConnection()->transaction(function () use ($request, $registry, $body, $name) {
            $row = $this->locked($name);
            $origins = $this->origins(new Library, $name);
            if (isset($origins['files'])) {
                return $this->refused($row === null ? self::FILES_SKILL : self::HIDDEN_ROW);
            }
            if ($row === null) {
                return $this->missing();
            }
            // A name that breaks the rule (only a host's own code stores one) is never mended by an edit, since a name is
            // fixed: the row is not edited, whatever the body, and can only be deleted.
            $named = array_values(array_filter(Library::problemsOf(['name' => $name]), fn (string $problem) => str_starts_with($problem, 'name ')));
            if ($named !== []) {
                return $this->unsound(['name' => $named]);
            }

            $problems = $this->problems($body, $registry, false);
            $savedAt = $this->savedAt($body);
            if ($savedAt === false) {
                $problems['saved_at'] = [self::SAVED_AT];
            }
            if ($problems !== []) {
                return $this->unsound($problems, $this->isObject($request));
            }
            $stored = self::instant($row);
            if ($savedAt !== $stored || ! $this->sameRow($body, $row)) {
                return $this->refused(self::STALE);
            }

            if ($stored === null) {
                // A stored time that cannot be read is none: the save writes over it, as over a row saved without one,
                // and Eloquent never compares the new time with it, which would throw.
                $row->setRawAttributes(['updated_at' => null] + $row->getAttributes(), true);
            }
            $row->fill([...$this->fields($body), 'author' => Actor::of($request)]);
            $row->setUpdatedAt(self::after($row->freshTimestamp(), $stored));
            $row->save();

            return null;
        }, self::ATTEMPTS);

        return $refusal ?? response()->json(['skill' => $this->answer($registry, $container, $name)]);
    }

    /**
     * Deletes the row of the address's name, hidden by a file or not, whatever its values; the file's skill is left as
     * it was. A name only a file has is not deleted. No version changes: each keeps its copy. It needs no body; one that
     * is sent must be JSON, as every write of the dashboard, and is read only for an optional `id`: one that is not the
     * id of the row under the name is the stale refusal, and nothing is deleted. A body that is text that does not parse
     * as JSON is refused with 422 and nothing is deleted; JSON that is no object is read as a body without an `id`. A
     * body of only whitespace (spaces, tabs, line ends) is as no body.
     */
    public function destroy(Request $request, string $name): JsonResponse
    {
        if ($request->getContent() !== '' && ! $request->isJson()) {
            return $this->notJson();
        }
        if (trim($request->getContent(), " \t\n\r") !== '') {
            json_decode($request->getContent(), false, self::DEPTH);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return response()->json(['message' => self::UNREAD], 422);
            }
        }
        if (strlen($name) > SkillResource::LONGEST) {
            return $this->missing();
        }
        if (! $this->migrated()) {
            return $this->refused(self::NO_TABLE);
        }

        $body = $request->getContent() === '' ? [] : $this->body($request);

        return (new Skill)->getConnection()->transaction(function () use ($name, $body) {
            $row = $this->locked($name);
            if ($row === null) {
                return isset($this->origins(new Library, $name)['files']) ? $this->refused(self::FILES_SKILL) : $this->missing();
            }
            if (! $this->sameRow($body, $row)) {
                return $this->refused(self::STALE);
            }
            $row->delete();

            return response()->json(['deleted' => true]);
        }, self::ATTEMPTS);
    }

    /** @return array{edit: bool} whether the reader may write the library: the page draws its buttons by it */
    private function can(Request $request): array
    {
        return ['edit' => Abilities::allows($request, 'editPlexus')];
    }

    /**
     * The body's fields, as arrays. A body that is not a JSON object is one of no fields, whose problems are then said
     * under each, as a body of `{}` has them; a refusal of it says besides that the body is no object
     * ({@see isObject()}).
     * `tools` sent as an object stays one, which is no list, though PHP would read `{}` as an empty array.
     *
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $content = $request->getContent();
        $object = json_decode($content, false, self::DEPTH);
        if (! $object instanceof \stdClass) {
            return [];
        }

        $body = json_decode($content, true, self::DEPTH);
        if (($object->tools ?? null) instanceof \stdClass) {
            $body['tools'] = $object->tools;
        }

        return $body;
    }

    private function isObject(Request $request): bool
    {
        return json_decode($request->getContent(), false, self::DEPTH) instanceof \stdClass;
    }

    /**
     * What keeps the body from being a skill, by field: the library's rule ({@see Library::problemsOf()}), each sentence
     * under the field it begins with, then each tool named that the registry does not have, once. The name is asked only
     * of a new skill: an edit never changes it. Tools left out are none.
     *
     * @return array<string, list<string>>
     */
    private function problems(array $body, Registry $registry, bool $named): array
    {
        $skill = [
            'name' => $named ? ($body['name'] ?? null) : 'named',
            'description' => $body['description'] ?? null,
            'instructions' => $body['instructions'] ?? null,
        ];
        if (array_key_exists('tools', $body)) {
            $skill['tools'] = $body['tools'];
        }

        $problems = [];
        foreach (Library::problemsOf($skill) as $sentence) {
            $problems[strtok($sentence, ' ')][] = $sentence;
        }
        if (! isset($problems['tools'])) {
            foreach (self::tools($body) as $tool) {
                if (! $registry->hasTool($tool)) {
                    $problems['tools'][] = "no tool is registered as \"{$tool}\"";
                }
            }
        }

        return $problems;
    }

    /** @return list<string> the body's tools, each once, in the order given; none when left out */
    private static function tools(array $body): array
    {
        return array_values(array_unique($body['tools'] ?? [], SORT_STRING));
    }

    /** @return array{description: string, instructions: string, tools: list<string>} what a sound body writes */
    private function fields(array $body): array
    {
        return ['description' => $body['description'], 'instructions' => $body['instructions'], 'tools' => self::tools($body)];
    }

    /** @return array<'files'|'database', true> where the library lists a skill of exactly this name */
    private function origins(Library $library, string $name): array
    {
        $origins = [];
        foreach ($library->all() as $skill) {
            if ($skill->name === $name) {
                $origins[$skill->origin] = true;
            }
        }

        return $origins;
    }

    /**
     * The row of exactly this name, read for update: a database that compares names without their case may find
     * another spelling, which is not this name.
     */
    private function locked(string $name): ?Skill
    {
        return Skill::query()->where('name', $name)->lockForUpdate()->get()
            ->first(fn (Skill $row) => $row->name === $name);
    }

    /**
     * Whether the row found under the name is the one the page read: the body's `id`, when it sends one, is the row's
     * primary key. A row deleted and made again under its name within the stored second has the same time and another
     * id. No id (or null) asks nothing, as before.
     */
    private function sameRow(array $body, Skill $row): bool
    {
        $sent = $body['id'] ?? null;

        return $sent === null || $sent === $row->getKey();
    }

    /**
     * The body's `saved_at` as seconds since the epoch: the time the page read the skill, as the library answered it
     * (ISO 8601 with its offset, a fraction of a second of at most six digits). Null when the page read none, as of a row saved without a time; false when it is left
     * out or is not such a time.
     */
    private function savedAt(array $body): int|false|null
    {
        if (! array_key_exists('saved_at', $body)) {
            return false;
        }
        $sent = $body['saved_at'];
        if ($sent === null) {
            return null;
        }
        if (! is_string($sent) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-](\d{2}):(\d{2}))\z/', $sent, $parts) !== 1) {
            return false;
        }
        // An offset no place has (more than 14 hours, or 60 minutes or more) is no time a library answered.
        if (isset($parts[3]) && ((int) $parts[3] > 14 || (int) $parts[4] > 59)) {
            return false;
        }
        // The date and the time of day as written, or none: a month 13 or a 31st of November is not rolled over.
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', substr($sent, 0, 19));
        if ($time === false || $time->format('Y-m-d\TH:i:s') !== substr($sent, 0, 19)) {
            return false;
        }

        // Past the checks above the parser reads every string as the time written (a fraction of at most six digits, an
        // offset to 14:59, the years 0000 to 9999), so nothing is caught here. A longer fraction is refused above: past
        // 17 nines it would round into the next second, and a very long one is read as another year.
        return (new \DateTimeImmutable($sent))->getTimestamp();
    }

    /**
     * When the row was saved last, in seconds since the epoch, which is all the column holds; null when it holds no
     * time, or one that cannot be read, as the library answers it.
     */
    private static function instant(Skill $row): ?int
    {
        try {
            return $row->updated_at?->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The time a save stores: the clock's, or the stored one plus a second when the clock's is not after it. The column
     * holds seconds, so a save in the stored second would store that time again, and a page that read it would pass the
     * check of `saved_at` and write over this save; the stored time strictly increases on every save.
     */
    private static function after(CarbonInterface $now, ?int $stored): CarbonInterface
    {
        return $stored !== null && $now->getTimestamp() <= $stored ? $now->copy()->setTimestamp($stored + 1) : $now;
    }

    /** Whether plexus_skills is there: a host that updated the code may not have run the migration yet. */
    private function migrated(): bool
    {
        $skill = new Skill;

        return $skill->getConnection()->getSchemaBuilder()->hasTable($skill->getTable());
    }

    /** @return array<string, mixed> the skill as its own address answers it, read again from the library as written */
    private function answer(Registry $registry, Container $container, string $name): ?array
    {
        return (new SkillResource($registry, $container, new Library))->detail($name);
    }

    /** @param  array<string, list<string>>  $problems */
    private function unsound(array $problems, bool $object = true): JsonResponse
    {
        return response()->json(['message' => $object ? 'The skill has problems.' : self::NOT_AN_OBJECT, 'problems' => $problems], 422);
    }

    private function refused(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 409);
    }

    private function notJson(): JsonResponse
    {
        return response()->json(['message' => 'The body must be JSON.'], 415);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
