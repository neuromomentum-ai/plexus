<?php

namespace NeuroMomentum\Plexus;

use Illuminate\Support\Facades\Cache;
use NeuroMomentum\Plexus\Support\PositiveInt;

/**
 * What the host's registered sources give now, for the dashboard: each source is asked at most once for as long as
 * this object lives, so one is made for an answer (or a press) and every version it reads shares it. A run never
 * asks a source; an import asks it through the registry, not through this. What each source gives is kept in the
 * application's default cache store for `source_cache_seconds`, a failure too; `fresh` asks afresh and refreshes it.
 */
final class Sources
{
    /** @var array<string, list<array>|null> what each source gave, or null when it could not be read */
    private array $read = [];

    public function __construct(private readonly Registry $registry, private readonly bool $fresh = false) {}

    /**
     * The documents the source gives now, as it gives them (a document may carry keys beside `name` and `text`), or
     * null when it cannot be read: it is not registered, it throws, or what it gives is not a list of documents with
     * a string name and text. Asks the registry once for a name, however often it is called.
     *
     * @return list<array{name: string, text: string}>|null
     */
    public function read(string $source): ?array
    {
        if (! array_key_exists($source, $this->read)) {
            $this->read[$source] = $this->kept($source);
        }

        return $this->read[$source];
    }

    /** What the cache holds for the source, or what it is asked and the cache then holds, for the seconds set. */
    private function kept(string $source): ?array
    {
        $seconds = PositiveInt::of(config('plexus.source_cache_seconds'));
        if ($seconds === null) {
            return $this->ask($source);
        }

        $key = 'plexus:source:'.hash('sha256', $source);

        // A store that fails is no reason for a page to fail: reported, and the source is asked for this object.
        try {
            $hit = $this->fresh ? null : Cache::get($key);
            if (is_array($hit) && array_key_exists('documents', $hit)) {
                return $hit['documents'];
            }
        } catch (\Throwable $error) {
            report($error);

            return $this->ask($source);
        }

        $documents = $this->ask($source);

        try {
            Cache::put($key, ['documents' => $documents], $seconds);
        } catch (\Throwable $error) {
            report($error);
        }

        return $documents;
    }

    private function ask(string $source): ?array
    {
        if (! $this->registry->hasSource($source)) {
            return null;
        }

        try {
            $documents = $this->registry->documents($source);
        } catch (\Throwable $error) {
            // Reported, so the operator has a trace; the page reads the source as one that cannot be read.
            report($error);

            return null;
        }

        return self::areDocuments($documents) ? $documents : null;
    }

    /** What a list of documents is, as an import reads one: a list of objects each with a UTF-8 string name and text. */
    public static function areDocuments(mixed $documents): bool
    {
        if (! is_array($documents) || ! array_is_list($documents)) {
            return false;
        }
        foreach ($documents as $document) {
            if (! is_array($document) || ! is_string($document['name'] ?? null) || ! is_string($document['text'] ?? null)) {
                return false;
            }
            // Text that is not UTF-8 cannot be stored or hashed as JSON: it is no document, not a crash further on.
            if (! mb_check_encoding($document['name'], 'UTF-8') || ! mb_check_encoding($document['text'], 'UTF-8')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Two lists of documents compared as a model reads them: in order, by name and text alone. A stored value that
     * is not a list of documents is the same as nothing a source can give.
     */
    public static function same(mixed $stored, array $given): bool
    {
        return self::areDocuments($stored) && self::plain($stored) === self::plain($given);
    }

    /** @return list<array{0: string, 1: string}> */
    private static function plain(array $documents): array
    {
        return array_map(fn (array $document) => [$document['name'], $document['text']], $documents);
    }

    /**
     * Base names as a sentence names them, each in double quotes: `"a"`, `"a" and "b"`, `"a", "b" and "c"`.
     *
     * @param  list<string>  $names
     */
    public static function named(array $names): string
    {
        $quoted = array_map(fn (string $name) => '"'.$name.'"', $names);
        $last = array_pop($quoted);

        return $quoted === [] ? (string) $last : implode(', ', $quoted).' and '.$last;
    }
}
