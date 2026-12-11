<?php

namespace NeuroMomentum\Plexus\Knowledge;

use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use NeuroMomentum\Plexus\Exceptions\KnowledgeRefused;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeChange;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Skills\Library as Skills;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use Throwable;

/**
 * The library of knowledge: the bases saved in the dashboard (plexus_knowledge_bases) and their documents, and the
 * only writer of both, which records each delete, and each rename of a base whose name breaks the rule, in
 * plexus_knowledge_changes. Without its tables (the migration not yet
 * run) it holds nothing. What is read is kept for as
 * long as the instance lives, so make one where it is needed: a long-lived worker that held one would keep a stale
 * library.
 */
class KnowledgeLibrary
{
    /** The most a document's text may be, as stored: what a SKILL.md may be, a document as a file. */
    private const MAX_BYTES = 256 * 1024;

    /**
     * How often a write's transaction is tried when the database refuses it for another's: tried again, it reads the
     * row as the other left it.
     */
    private const ATTEMPTS = 3;

    public const BASE_TAKEN = 'A knowledge base of that name is in the library already.';

    public const STALE_BASE = 'This knowledge base has been changed since you opened it: read it again before you save.';

    public const STALE_DOCUMENT = 'This document has been saved since you opened it: your text is kept here; read the document again before you save.';

    public const STALE_BASE_DELETE = 'This knowledge base has been changed since you opened it: read it again before you delete it.';

    public const STALE_DOCUMENT_DELETE = 'This document has been saved since you opened it: read it again before you delete it.';

    public const NO_TABLES = "The library's tables are not there yet: run the migrations.";

    public const NAME_FIXED = 'A name that keeps the rule is fixed once the base is made: versions hold their copies under it.';

    private const NAME_TAKEN = 'name is taken by another document of this knowledge base';

    private const ORDER = 'order must name each document of the base once';

    /** @var list<LibraryBase>|null every base, sorted by name, once read */
    private ?array $bases = null;

    /** @var array<string, array{id: int, base: LibraryBase, stamp: ?int, contents: list<array{id: int, name: string, bytes: int, text: string, stamp: ?int}>}|null> each base asked of base(), by "n:" and its name */
    private array $found = [];

    /** @var array<string, list<array{name: string, text: string}>|null> the documents of each base asked, by "n:" and its name */
    private array $documents = [];

    /** @return list<LibraryBase> every base, sorted by name, counted and measured; no text is read */
    public function bases(): array
    {
        return $this->bases ??= $this->ifMigrated(fn () => $this->readBases(), []);
    }

    /**
     * The documents of the base of exactly this name, in order; null when there is no such base or it holds none.
     *
     * @return list<array{name: string, text: string}>|null
     */
    public function documents(string $name): ?array
    {
        // Prefixed: PHP would make the key "12" an integer, and the cache holds names, not numbers.
        $key = 'n:'.$name;
        if (! array_key_exists($key, $this->documents)) {
            $this->documents[$key] = $this->ifMigrated(fn () => $this->readDocuments($name), null);
        }

        return $this->documents[$key];
    }

    /**
     * The base of exactly this name with its documents in order, also when it holds none (where {@see documents()} is
     * null); null when there is no such base. The base is counted, measured and stamped as {@see bases()} does it, from
     * its own rows. What is read is left where documents() finds it.
     *
     * `stamp` is {@see stamp()} of the base's own row, and each document's that of its own: what a write asks back.
     *
     * @return array{id: int, base: LibraryBase, stamp: ?int, contents: list<array{id: int, name: string, bytes: int, text: string, stamp: ?int}>}|null
     */
    public function base(string $name): ?array
    {
        $key = 'n:'.$name;
        if (! array_key_exists($key, $this->found)) {
            $this->found[$key] = $this->ifMigrated(fn () => $this->readBase($name), null);
            // What documents() would have read: the same cleaned texts, and null for a base that holds none.
            $contents = $this->found[$key]['contents'] ?? [];
            $this->documents[$key] ??= $contents === []
                ? null
                : array_map(fn (array $document) => ['name' => $document['name'], 'text' => $document['text']], $contents);
        }

        return $this->found[$key];
    }

    /**
     * One document of the base of exactly this name, with the base's id, name and stamp. Only this document's text is
     * read, and no other's; names and the text are cleaned as {@see base()} cleans them. Null when no base has exactly
     * this name; `document` is null when the base holds no document of that id (the id of another base's is none here).
     *
     * @return array{base: array{id: int, name: string, stamp: ?int}, document: array{id: int, name: string, bytes: int, text: string, stamp: ?int}|null}|null
     */
    public function document(string $base, int $id): ?array
    {
        return $this->ifMigrated(fn () => $this->readDocument($base, $id), null);
    }

    /**
     * The base of exactly this name as a write left it: its id, name, its own stamp and the latest stamp of it and its
     * documents (what a base's delete asks). The documents are read by `id` and `updated_at` only: no text and no name.
     * Null when there is no such base.
     *
     * @return array{id: int, name: string, stamp: ?int, latest: ?int}|null
     */
    public function head(string $name): ?array
    {
        return $this->ifMigrated(fn () => $this->readHead($name), null);
    }

    /**
     * What a version holds of the base: its documents and the mark that they are the library's.
     *
     * @return array{driver: 'in_context', library: true, documents: list<array{name: string, text: string}>}|null
     */
    public function copy(string $name): ?array
    {
        $documents = $this->documents($name);

        return $documents === null ? null : ['driver' => 'in_context', 'library' => true, 'documents' => $documents];
    }

    /**
     * What keeps a base from being sound: its name by the rule of a skill's, its description (one line, when there is
     * one; blank is none and is stored as null). Each sentence begins with its field's name.
     *
     * @return list<string>
     */
    public static function problemsOfBase(array $base): array
    {
        // The skill's own sentences of a name, unchanged; those of its other fields are not a base's.
        $problems = array_values(array_filter(
            Skills::problemsOf(['name' => $base['name'] ?? null]),
            fn (string $problem) => str_starts_with($problem, 'name '),
        ));

        $description = $base['description'] ?? null;
        if ($description === null || (is_string($description) && trim($description) === '')) {
            return $problems;
        }
        if (! is_string($description) || preg_match('/[\r\n]/', $description) === 1) {
            $problems[] = 'description must be one line of at most '.Lengths::LINE.' characters';
        } elseif (! mb_check_encoding($description, 'UTF-8')) {
            $problems[] = 'description must be valid UTF-8';
        } elseif (mb_strlen($description) > Lengths::LINE) {
            $problems[] = 'description must be one line of at most '.Lengths::LINE.' characters';
        }

        return $problems;
    }

    /**
     * What keeps a document from being sound: its name (one line that is not blank, at most 255 bytes, UTF-8) and its
     * text (not blank, UTF-8, at most 256 KiB as it is stored). Each sentence begins with its field's name.
     *
     * @return list<string>
     */
    public static function problemsOfDocument(array $document): array
    {
        $problems = [];

        $name = $document['name'] ?? null;
        if (! is_string($name) || trim($name) === '' || preg_match('/[\r\n]/', $name) === 1) {
            $problems[] = 'name must be one line that is not blank';
        } elseif (! mb_check_encoding($name, 'UTF-8')) {
            $problems[] = 'name must be valid UTF-8';
        } elseif (strlen(trim($name)) > Lengths::LINE) {
            $problems[] = 'name must be at most '.Lengths::LINE.' bytes';
        }

        $text = $document['text'] ?? null;
        $stored = is_string($text) ? self::text($text) : null;
        if ($stored === null || trim($stored) === '') {
            $problems[] = 'text must not be blank';
        } elseif (! mb_check_encoding($stored, 'UTF-8')) {
            $problems[] = 'text must be valid UTF-8';
        } elseif (strlen($stored) > self::MAX_BYTES) {
            $problems[] = 'text must be at most 256 KiB';
        }

        return $problems;
    }

    /**
     * A text as it is stored: Windows and old Mac line endings made Unix ones, so one text saved on two systems is one
     * copy and one hash, and the byte-order mark an editor began it with dropped. It is measured after this.
     */
    public static function text(string $text): string
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /** @throws KnowledgeRefused unsound or taken */
    public function createBase(string $name, ?string $description, ?string $author): KnowledgeBase
    {
        return $this->write(function () use ($name, $description, $author) {
            $problems = self::byField(self::problemsOfBase(['name' => $name, 'description' => $description]));
            if ($problems !== []) {
                throw $this->unsound($problems);
            }
            if ($this->lockedBase($name) !== null) {
                throw new KnowledgeRefused('taken', [], self::BASE_TAKEN);
            }

            $base = new KnowledgeBase(['name' => $name, 'description' => self::described($description), 'author' => $author]);
            $now = $base->freshTimestamp();
            $base->setCreatedAt($now);
            $base->setUpdatedAt($now);
            try {
                $base->save();
            } catch (UniqueConstraintViolationException) {
                // Another request took the name between the read and the insert.
                throw new KnowledgeRefused('taken', [], self::BASE_TAKEN);
            }

            return $base;
        });
    }

    /** @throws KnowledgeRefused missing, unsound or stale: the stamp is the one the page read the base with */
    public function describe(string $name, ?string $description, ?int $stamp, ?string $author, ?int $id = null): KnowledgeBase
    {
        return $this->write(function () use ($name, $description, $stamp, $author, $id) {
            $base = $this->lockedBase($name) ?? throw self::missing('base');
            $problems = self::byField(self::problemsOfBase(['name' => $name, 'description' => $description]));
            if ($problems !== []) {
                throw $this->unsound($problems);
            }
            if ($stamp !== self::stamp($base) || ! self::sameBase($base, $id)) {
                throw new KnowledgeRefused('stale', [], self::STALE_BASE);
            }

            $this->stamped($base, ['description' => self::described($description), 'author' => $author], $this->latestLocked($base));

            return $base;
        });
    }

    /**
     * Deletes the base and its documents. With a stamp given, it is asked against {@see latestStamp()} of the base and its
     * documents as locked: a base, or a document of it, written since the page read it is stale and stays. With none
     * (false) none is asked.
     *
     * @param  int|false|null  $stamp  the latest stamp as the page read it, null for one it read none of; false asks none
     * @param  ?int  $id  the id of the base the page read; one that is not the id of the base under the name is stale. Null asks none
     *
     * @throws KnowledgeRefused missing or stale
     */
    public function deleteBase(string $name, int|false|null $stamp = false, ?int $id = null): void
    {
        $this->write(function () use ($name, $stamp, $id) {
            $base = $this->lockedBase($name) ?? throw self::missing('base');
            if (! self::sameBase($base, $id) || ($stamp !== false && $stamp !== $this->latestLocked($base))) {
                throw new KnowledgeRefused('stale', [], self::STALE_BASE_DELETE);
            }
            $this->dropBase($base);
        });
    }

    /**
     * Renames the base of this row, which only a row whose stored name breaks the rule may be: a host's code, or a hand,
     * can have made one, and the dashboard cannot address it by its name. A name that keeps the rule is fixed once the
     * base is made, since versions hold their copies under it, so such a row is refused (`fixed`). The rename is recorded
     * under the OLD name alone (the new one is the row's now), with no document, in the rename's transaction. The checks
     * come in this order: the row is there, its name breaks the rule, the new name keeps it, the stamp is the row's own,
     * the new name is free. No version changes: a copy held under the old name reads as no longer in the library.
     *
     * @param  ?int  $stamp  the base's own stamp as the page read it
     *
     * @throws KnowledgeRefused missing, fixed, unsound, stale or taken
     */
    public function renameBase(int $id, string $name, ?int $stamp, ?string $author): KnowledgeBase
    {
        return $this->write(function () use ($id, $name, $stamp, $author) {
            $row = $this->lockedRow($id) ?? throw self::missing('base');
            $this->refuseAKeptName($row);
            $problems = self::byField(self::problemsOfBase(['name' => $name]));
            if ($problems !== []) {
                throw $this->unsound($problems);
            }
            if ($stamp !== self::stamp($row)) {
                throw new KnowledgeRefused('stale', [], self::STALE_BASE);
            }
            if ($this->lockedBase($name) !== null) {
                throw new KnowledgeRefused('taken', [], self::BASE_TAKEN);
            }

            $old = (string) $row->name;
            try {
                $this->stamped($row, ['name' => $name, 'author' => $author], $this->latestLocked($row));
            } catch (UniqueConstraintViolationException) {
                // Another request took the name between the read and the update.
                throw new KnowledgeRefused('taken', [], self::BASE_TAKEN);
            }
            $this->recorded(KnowledgeChange::RENAME_BASE, $old, null);

            return $row;
        });
    }

    /**
     * Deletes the base of this row with its documents, as {@see deleteBase()} does, and only when its stored name breaks
     * the rule: a name that keeps it is the name route's to delete, and is refused here (`fixed`), so a page that read the
     * row under its old name and finds it renamed meanwhile deletes nothing. The checks come in this order: the row is
     * there, its name breaks the rule, the stamp (the latest of the base and its documents) is the one given.
     *
     * @param  int|false|null  $stamp  the latest stamp as the page read it, null for one it read none of; false asks none
     *
     * @throws KnowledgeRefused missing, fixed or stale
     */
    public function deleteBaseById(int $id, int|false|null $stamp = false): void
    {
        $this->write(function () use ($id, $stamp) {
            $base = $this->lockedRow($id) ?? throw self::missing('base');
            $this->refuseAKeptName($base);
            if ($stamp !== false && $stamp !== $this->latestLocked($base)) {
                throw new KnowledgeRefused('stale', [], self::STALE_BASE_DELETE);
            }
            $this->dropBase($base);
        });
    }

    /**
     * Deletes the base's documents and the base, and records it: the body both deletions share, inside their write's
     * transaction, the base already locked.
     */
    private function dropBase(KnowledgeBase $base): void
    {
        // By hand: a database may have no cascading foreign key.
        KnowledgeDocument::query()->where('base_id', $base->getKey())->delete();
        $base->delete();
        $this->recorded(KnowledgeChange::DELETE_BASE, (string) $base->name, null);
    }

    /** @throws KnowledgeRefused fixed, when the row's stored name keeps the rule */
    private function refuseAKeptName(KnowledgeBase $row): void
    {
        if (self::problemsOfBase(['name' => (string) $row->name]) === []) {
            throw new KnowledgeRefused('fixed', [], self::NAME_FIXED);
        }
    }

    /**
     * Adds documents at the end of the base, in the order given: all or none. A name the base holds, or one given twice,
     * is taken. The base's stamp moves and none is asked: an editor adding a document does not stop another editing one.
     *
     * @param  list<array{name: string, text: string}>  $documents
     * @return list<KnowledgeDocument>
     *
     * @throws KnowledgeRefused missing, unsound or taken, by the place of each document in the list given
     */
    public function addDocuments(string $base, array $documents, ?string $author): array
    {
        return $this->write(function () use ($base, $documents, $author) {
            $row = $this->lockedBase($base) ?? throw self::missing('base');

            $problems = [];
            foreach (array_values($documents) as $place => $document) {
                $found = self::byField(self::problemsOfDocument(is_array($document) ? $document : []));
                if ($found !== []) {
                    $problems[$place] = $found;
                }
            }
            if ($problems !== []) {
                throw $this->unsound($problems);
            }
            if ($documents === []) {
                return [];
            }

            // One locking read of the base's documents: their names (compared by bytes, as the table has no unique index)
            // and their places, the greatest found here, as PostgreSQL refuses FOR UPDATE with an aggregate.
            $held = KnowledgeDocument::query()->where('base_id', $row->getKey())->lockForUpdate()->get(['name', 'position', 'updated_at']);
            $taken = array_fill_keys($held->map(fn ($document) => (string) $document->name)->all(), true);
            foreach (array_values($documents) as $place => $document) {
                $name = trim($document['name']);
                if (isset($taken[$name])) {
                    $problems[$place] = ['name' => [self::NAME_TAKEN]];
                }
                $taken[$name] = true;
            }
            if ($problems !== []) {
                throw new KnowledgeRefused('taken', $problems, self::NAME_TAKEN);
            }

            $position = $held->isEmpty() ? 0 : (int) $held->max(fn ($document) => (int) $document->position) + 1;
            $latest = self::latestStamp($row, $held->all());
            $added = [];
            foreach (array_values($documents) as $document) {
                $text = self::text($document['text']);
                $new = new KnowledgeDocument([
                    'base_id' => $row->getKey(), 'position' => $position++, 'name' => trim($document['name']),
                    'text' => $text, 'bytes' => strlen($text), 'author' => $author,
                ]);
                $now = $new->freshTimestamp();
                $new->setCreatedAt($now);
                $new->setUpdatedAt($now);
                $new->save();
                $added[] = $new;
            }
            $this->stamped($row, ['author' => $author], $latest);

            return $added;
        });
    }

    /**
     * Saves a document's name and text over it; its own stamp is asked and moved, the base's is not. With a base's name
     * given, a document of another base is missing, decided from the rows as locked: an id cannot reach into a base
     * its address does not name.
     *
     * @throws KnowledgeRefused missing, unsound, stale or taken
     */
    public function saveDocument(int $id, string $name, string $text, ?int $stamp, ?string $author, ?string $base = null): KnowledgeDocument
    {
        return $this->write(function () use ($id, $name, $text, $stamp, $author, $base) {
            [$document, $row] = $this->lockedDocumentOf($id, $base);
            $problems = self::byField(self::problemsOfDocument(['name' => $name, 'text' => $text]));
            if ($problems !== []) {
                throw $this->unsound($problems);
            }
            if ($stamp !== self::stamp($document)) {
                throw new KnowledgeRefused('stale', [], self::STALE_DOCUMENT);
            }

            $name = trim($name);
            $others = KnowledgeDocument::query()->where('base_id', $document->base_id)->where('id', '!=', $document->getKey())->lockForUpdate()->pluck('name');
            if ($others->contains(fn ($other) => (string) $other === $name)) {
                throw new KnowledgeRefused('taken', ['name' => [self::NAME_TAKEN]], self::NAME_TAKEN);
            }

            $stored = self::text($text);
            $this->stamped($document, ['name' => $name, 'text' => $stored, 'bytes' => strlen($stored), 'author' => $author], $this->latestLocked($row));

            return $document;
        });
    }

    /**
     * Deletes a document and moves its base's stamp, crediting the base to the one who deleted it. Without an author the
     * base is credited to nobody, since the save its time tells of is by nobody known. With a base's name given, a
     * document of another base is missing, as for {@see saveDocument()}. With a stamp given, the document's own is asked,
     * as a save asks it: a document saved since the page read it is stale and stays. With none (false) none is asked.
     *
     * @param  int|false|null  $stamp  the document's stamp as the page read it, null for one it read none of; false asks none
     *
     * @throws KnowledgeRefused missing or stale
     */
    public function deleteDocument(int $id, ?string $author = null, ?string $base = null, int|false|null $stamp = false): void
    {
        $this->write(function () use ($id, $author, $base, $stamp) {
            // The base as locked: its stamp moves from the one a concurrent write has left, not from an older snapshot.
            [$document, $row] = $this->lockedDocumentOf($id, $base);
            if ($stamp !== false && $stamp !== self::stamp($document)) {
                throw new KnowledgeRefused('stale', [], self::STALE_DOCUMENT_DELETE);
            }
            // Read before the delete: the base's new stamp is later than the deleted document's too.
            $latest = $this->latestLocked($row);
            $document->delete();
            $this->stamped($row, ['author' => $author], $latest);
            $this->recorded(KnowledgeChange::DELETE_DOCUMENT, (string) $row->name, (string) $document->name);
        });
    }

    /**
     * Puts the documents in the order of the ids given, which must be each document of the base once. The base's stamp is
     * asked first: an order read before a document was added or deleted is stale, and says so before it is unsound.
     *
     * @param  list<int>  $ids
     * @param  ?int  $baseId  the id of the base the page read; one that is not the id of the base under the name is stale. Null asks none
     *
     * @throws KnowledgeRefused missing, stale or unsound
     */
    public function order(string $base, array $ids, ?int $stamp, ?string $author, ?int $baseId = null): KnowledgeBase
    {
        return $this->write(function () use ($base, $ids, $stamp, $author, $baseId) {
            $row = $this->lockedBase($base) ?? throw self::missing('base');
            if ($stamp !== self::stamp($row) || ! self::sameBase($row, $baseId)) {
                throw new KnowledgeRefused('stale', [], self::STALE_BASE);
            }

            $given = [];
            foreach ($ids as $id) {
                if (is_int($id) || (is_string($id) && preg_match('/\A\d{1,18}\z/', $id) === 1)) {
                    $given[] = (int) $id;
                } else {
                    $given[] = null;
                }
            }
            $held = KnowledgeDocument::query()->where('base_id', $row->getKey())->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $sorted = $given;
            sort($sorted);
            sort($held);
            if (in_array(null, $given, true) || $sorted !== $held) {
                throw $this->unsound(['order' => [self::ORDER]]);
            }

            foreach ($given as $position => $id) {
                // Through the base query builder: a document's own stamp does not move when its place does.
                KnowledgeDocument::query()->toBase()->where('id', $id)->update(['position' => $position]);
            }
            $this->stamped($row, ['author' => $author], $this->latestLocked($row));

            return $row;
        });
    }

    /**
     * Whether the base found under a name is the one the page read: the id it sends, when it sends one, is the row's key.
     * A base deleted and made again under its name within the stored second has the same stamp and another id.
     */
    private static function sameBase(KnowledgeBase $row, ?int $id): bool
    {
        return $id === null || $id === (int) $row->getKey();
    }

    /** When the row was saved last, in seconds since the epoch, which is all the column holds; null when it cannot be read. */
    public static function stamp(KnowledgeBase|KnowledgeDocument $row): ?int
    {
        try {
            return $row->updated_at?->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The latest of the stamps of a base's own row and of its documents, which a base's delete asks: a write to the base
     * moves its own, and a document's save moves the document's. Null when none can be read. A page finds it from the
     * base's answer, as the greatest of its `stamp` and its documents'.
     *
     * @param  list<KnowledgeDocument>  $documents
     */
    public static function latestStamp(KnowledgeBase $row, array $documents): ?int
    {
        $stamps = array_filter(array_map(self::stamp(...), [$row, ...$documents]), 'is_int');

        return $stamps === [] ? null : max($stamps);
    }

    /**
     * The time a write stores: the clock's, or the stored one plus a second when the clock's is not after it. The column
     * holds seconds, so a write in the stored second would store that time again, and a page that read it would pass the
     * check of the stamp and write over this write; the stored time strictly increases on every write.
     */
    private static function after(CarbonInterface $now, ?int $stored): CarbonInterface
    {
        return $stored !== null && $now->getTimestamp() <= $stored ? $now->copy()->setTimestamp($stored + 1) : $now;
    }

    /**
     * Records a delete or a rename in plexus_knowledge_changes, inside the write's transaction, so the write and its row
     * are stored together or neither is: who made it and how, as {@see SettingsAuthor} marks it (the dashboard its actor, Plexus's
     * commands the console, and code by default). On a host that has not run the table's migration nothing is recorded
     * and the delete goes on; the schema is asked first, as a failed statement aborts PostgreSQL's transaction.
     */
    private function recorded(string $action, string $base, ?string $document): void
    {
        $change = new KnowledgeChange;
        if (! $change->getConnection()->getSchemaBuilder()->hasTable($change->getTable())) {
            return;
        }

        ['via' => $via, 'actor' => $actor] = SettingsAuthor::current();
        $change->fill(['base' => $base, 'document' => $document, 'action' => $action, 'actor' => $actor, 'via' => $via])->save();
    }

    /**
     * {@see latestStamp()} of a base locked by this write, its documents read for update after it, as every write locks
     * them: what is decided from is read as committed.
     */
    private function latestLocked(KnowledgeBase $base): ?int
    {
        $documents = KnowledgeDocument::query()->where('base_id', $base->getKey())->lockForUpdate()->get(['id', 'updated_at']);

        return self::latestStamp($base, $documents->all());
    }

    /**
     * Fills the row and saves it under a stamp later than $latest, the latest stamp of its base and the base's documents
     * (its own among them) before this write: so the row's own stamp strictly increases, and the latest of the base, which
     * a base's delete asks, does too.
     */
    private function stamped(KnowledgeBase|KnowledgeDocument $row, array $values, ?int $latest): void
    {
        if (self::stamp($row) === null) {
            // A stored time that cannot be read is none: the write goes over it, and Eloquent never compares the new
            // time with it, which would throw.
            $row->setRawAttributes(['updated_at' => null] + $row->getAttributes(), true);
        }
        $row->fill($values);
        $row->setUpdatedAt(self::after($row->freshTimestamp(), $latest));
        $row->save();
    }

    /**
     * Runs a write in one transaction, tried again when the database refuses it for another's (a deadlock, or SQLite's
     * "database is locked"): read again, it finds the row as the other left it, so a write from an older reading is
     * refused as stale, not as an error. What is held of the library is forgotten: it has changed.
     */
    private function write(callable $write): mixed
    {
        $connection = (new KnowledgeBase)->getConnection();
        if (! $this->tablesExist($connection)) {
            throw new KnowledgeRefused('unmigrated', [], self::NO_TABLES);
        }

        $this->bases = null;
        $this->documents = [];
        $this->found = [];

        return $connection->transaction($write, self::ATTEMPTS);
    }

    /** The row of exactly this name, read for update: a collation that ignores case may find another spelling. */
    private function lockedBase(string $name): ?KnowledgeBase
    {
        return KnowledgeBase::query()->where('name', $name)->lockForUpdate()->get()
            ->first(fn (KnowledgeBase $row) => $row->name === $name);
    }

    /** The row of this id, read for update. */
    private function lockedRow(int $id): ?KnowledgeBase
    {
        return KnowledgeBase::query()->whereKey($id)->lockForUpdate()->first();
    }

    /**
     * A document and its base, the base's row locked FIRST: two writes that lock in two orders can wait on each other.
     * Every other write locks one base row (a rename its own and then the new name's), and so does this one, except on
     * the path where the address names another base than the document's: there `saveDocument` and `deleteDocument` lock
     * the document's base and then the named one, to say which of the two is gone. A cycle needs two requests that each
     * address a document under the other's base, which no page makes (a page addresses a document by the base it read it
     * from, and a document never moves between bases), and `write()` retries a deadlock a few times, so the one the
     * database chose meets the committed state and says its 404. The base is learned by a plain read of the document's id and base (no text), the base is
     * read for update, and only then the document is read for update and decided from: on MariaDB and MySQL
     * (REPEATABLE READ) a plain read fixes the transaction's snapshot before the wait, and what another write committed
     * meanwhile would not be seen, so every read decided from is a locking one. A document that has gone, or moved to
     * another base, between the two reads is missing.
     *
     * @return array{KnowledgeDocument, KnowledgeBase}|null
     */
    private function lockedDocument(int $id): ?array
    {
        $found = KnowledgeDocument::query()->whereKey($id)->first(['id', 'base_id']);
        if ($found === null) {
            return null;
        }
        $base = KnowledgeBase::query()->where('id', $found->base_id)->lockForUpdate()->first();
        $document = $base === null ? null : KnowledgeDocument::query()->lockForUpdate()->find($id);

        return $document === null || (string) $document->base_id !== (string) $base->getKey() ? null : [$document, $base];
    }

    /**
     * The document and its base as locked, by {@see lockedDocument()}, missing when not there; with a base's name given,
     * a document of another base is missing too, decided from the rows as locked. The missing names the base as gone
     * when the named base is not there, else the document. What saveDocument() and deleteDocument() both read first.
     *
     * @return array{0: KnowledgeDocument, 1: KnowledgeBase}
     *
     * @throws KnowledgeRefused missing
     */
    private function lockedDocumentOf(int $id, ?string $base): array
    {
        [$document, $row] = $this->lockedDocument($id) ?? throw self::missing($base !== null && $this->lockedBase($base) === null ? 'base' : 'document');
        if ($base !== null && $row->name !== $base) {
            throw self::missing($this->lockedBase($base) === null ? 'base' : 'document');
        }

        return [$document, $row];
    }

    /** @param  ?string  $gone  what is not there: 'base' or 'document'; none says nothing of it */
    private static function missing(?string $gone = null): KnowledgeRefused
    {
        return new KnowledgeRefused('missing', $gone === null ? [] : ['gone' => $gone], 'Not found.');
    }

    private function unsound(array $problems): KnowledgeRefused
    {
        return new KnowledgeRefused('unsound', $problems, 'The knowledge has problems.');
    }

    /**
     * @param  list<string>  $sentences
     * @return array<string, list<string>> each sentence under the field it begins with
     */
    private static function byField(array $sentences): array
    {
        $problems = [];
        foreach ($sentences as $sentence) {
            $problems[strtok($sentence, ' ')][] = $sentence;
        }

        return $problems;
    }

    /** A blank description is none. */
    private static function described(?string $description): ?string
    {
        return $description === null || trim($description) === '' ? null : $description;
    }

    /**
     * Runs a read of the tables; $absent when they do not exist, as on a host that has updated and not yet run the
     * migration, whose dashboard must still be built. Outside a transaction the schema is asked only once the read has
     * failed, so the ordinary read is one query, and a failure of any other cause is thrown on as it is. Inside one (a
     * host may import within its own) the schema is asked first: on PostgreSQL a failed statement aborts the open
     * transaction, and the question after it would fail too.
     */
    private function ifMigrated(callable $read, mixed $absent): mixed
    {
        $connection = (new KnowledgeBase)->getConnection();
        if ($connection->transactionLevel() > 0) {
            return $this->tablesExist($connection) ? $read() : $absent;
        }

        try {
            return $read();
        } catch (QueryException $failure) {
            if ($this->tablesExist($connection)) {
                throw $failure;
            }

            return $absent;
        }
    }

    private function tablesExist(Connection $connection): bool
    {
        $schema = $connection->getSchemaBuilder();

        return $schema->hasTable((new KnowledgeBase)->getTable()) && $schema->hasTable((new KnowledgeDocument)->getTable());
    }

    /** @return list<LibraryBase> */
    protected function readBases(): array
    {
        // One plain read of the documents, never of their texts: a list measures from `bytes`, and what is counted is
        // counted here, since the author of a base is that of the save that is last, a document's included.
        $held = [];
        foreach (KnowledgeDocument::query()->get(['base_id', 'bytes', 'author', 'updated_at']) as $document) {
            $held[(string) $document->base_id][] = $document;
        }

        $bases = [];
        foreach (KnowledgeBase::query()->get() as $row) {
            $documents = $held[(string) $row->getKey()] ?? [];
            [$author, $savedAt] = self::lastSave($row, $documents);
            $bases[] = new LibraryBase(
                name: Skills::text((string) $row->name),
                description: $row->description === null ? null : Skills::text((string) $row->description),
                documents: count($documents),
                bytes: array_sum(array_map(fn (KnowledgeDocument $document) => (int) $document->bytes, $documents)),
                author: $author,
                savedAt: $savedAt,
                id: (int) $row->getKey(),
                stamp: self::stamp($row),
                latest: self::latestStamp($row, $documents),
            );
        }

        // By bytes, as a name is compared everywhere: the database's collation does not order them.
        usort($bases, fn (LibraryBase $a, LibraryBase $b) => strcmp($a->name, $b->name));

        return $bases;
    }

    /** @return list<array{name: string, text: string}>|null */
    protected function readDocuments(string $name): ?array
    {
        // A collation that ignores case or trailing blanks may find another name's base: only this name's is meant.
        $base = KnowledgeBase::query()->where('name', $name)->get()->first(fn (KnowledgeBase $row) => $row->name === $name);
        if ($base === null) {
            return null;
        }

        $documents = [];
        foreach ($base->documents()->get(['id', 'name', 'text']) as $row) {
            // The skills library's rule: text that is not UTF-8 is scrubbed, so a copy can always be stored as JSON.
            $documents[] = ['name' => Skills::text((string) $row->name), 'text' => Skills::text((string) $row->text)];
        }

        return $documents === [] ? null : $documents;
    }

    /** @return array{base: array{id: int, name: string, stamp: ?int}, document: array{id: int, name: string, bytes: int, text: string, stamp: ?int}|null}|null */
    protected function readDocument(string $name, int $id): ?array
    {
        $row = KnowledgeBase::query()->where('name', $name)->get(['id', 'name', 'updated_at'])->first(fn (KnowledgeBase $found) => $found->name === $name);
        if ($row === null) {
            return null;
        }

        $document = $row->documents()->whereKey($id)->first(['id', 'name', 'text', 'bytes', 'updated_at']);

        return [
            'base' => ['id' => (int) $row->getKey(), 'name' => Skills::text((string) $row->name), 'stamp' => self::stamp($row)],
            'document' => $document === null ? null : [
                'id' => (int) $document->getKey(),
                'name' => Skills::text((string) $document->name),
                'bytes' => (int) $document->bytes,
                'text' => Skills::text((string) $document->text),
                'stamp' => self::stamp($document),
            ],
        ];
    }

    /** @return array{id: int, name: string, stamp: ?int, latest: ?int}|null */
    protected function readHead(string $name): ?array
    {
        $row = KnowledgeBase::query()->where('name', $name)->get(['id', 'name', 'updated_at'])->first(fn (KnowledgeBase $found) => $found->name === $name);
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row->getKey(),
            'name' => Skills::text((string) $row->name),
            'stamp' => self::stamp($row),
            'latest' => self::latestStamp($row, $row->documents()->get(['id', 'updated_at'])->all()),
        ];
    }

    /** @return array{base: LibraryBase, id: int, stamp: ?int, contents: list<array{id: int, name: string, bytes: int, text: string, stamp: ?int}>}|null */
    protected function readBase(string $name): ?array
    {
        // Only this name's base, as readDocuments() has it: a collation may find another's.
        $row = KnowledgeBase::query()->where('name', $name)->get()->first(fn (KnowledgeBase $found) => $found->name === $name);
        if ($row === null) {
            return null;
        }

        $contents = [];
        $bytes = 0;
        $documents = $row->documents()->get(['id', 'name', 'text', 'bytes', 'author', 'updated_at']);
        foreach ($documents as $document) {
            $contents[] = [
                'id' => (int) $document->getKey(),
                'name' => Skills::text((string) $document->name),
                'bytes' => (int) $document->bytes,
                'text' => Skills::text((string) $document->text),
                'stamp' => self::stamp($document),
            ];
            $bytes += (int) $document->bytes;
        }
        [$author, $savedAt] = self::lastSave($row, $documents->all());

        return [
            'base' => new LibraryBase(
                name: Skills::text((string) $row->name),
                description: $row->description === null ? null : Skills::text((string) $row->description),
                documents: count($contents),
                bytes: $bytes,
                author: $author,
                savedAt: $savedAt,
                id: (int) $row->getKey(),
                stamp: self::stamp($row),
                latest: self::latestStamp($row, $documents->all()),
            ),
            'id' => (int) $row->getKey(),
            'stamp' => self::stamp($row),
            'contents' => $contents,
        ];
    }

    /**
     * Who saved the base last and when: the later of the base's own stamp and its documents', and the author of the row
     * that holds it. A tie goes to the base's row, and between documents to the first read. A time that cannot be read is
     * none, never thrown; the author of a row is shown as the library shows any text.
     *
     * @param  list<KnowledgeDocument>  $documents
     * @return array{?string, ?string} the author and the time, ISO 8601 in UTC
     */
    private static function lastSave(KnowledgeBase $row, array $documents): array
    {
        $author = $row->author;
        $latest = self::stamp($row);
        $times = [self::stampOf($row)];
        foreach ($documents as $document) {
            $times[] = self::stampOf($document);
            $stamp = self::stamp($document);
            if ($stamp !== null && ($latest === null || $stamp > $latest)) {
                $latest = $stamp;
                $author = $document->author;
            }
        }

        return [$author === null ? null : Skills::text((string) $author), self::latest($times)];
    }

    /** @return ?string the row's updated_at as read from it, or null when it cannot be read */
    private static function stampOf(KnowledgeBase|KnowledgeDocument $row): ?string
    {
        try {
            return $row->updated_at?->copy()->utc()->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The latest of times as the database holds or Eloquent gives them, ISO 8601 in UTC; null when none can be read,
     * never thrown.
     *
     * @param  list<mixed>  $times
     */
    private static function latest(array $times): ?string
    {
        $latest = null;
        foreach ($times as $time) {
            try {
                $parsed = is_string($time) || $time instanceof \DateTimeInterface ? Date::parse($time) : null;
            } catch (Throwable) {
                $parsed = null;
            }
            if ($parsed !== null && ($latest === null || $parsed->greaterThan($latest))) {
                $latest = $parsed;
            }
        }

        return $latest?->copy()->utc()->toIso8601String();
    }
}
