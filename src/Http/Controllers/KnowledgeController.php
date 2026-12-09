<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Resources\KnowledgeResource;
use NeuroMomentum\Plexus\Exceptions\KnowledgeRefused;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Support\SettingsAuthor;

/**
 * The library of knowledge, for the dashboard: read by everyone who may view, whole, every text in it, as a node's
 * prompt is, and written behind `editPlexus` by the other methods, each one call of a write of {@see KnowledgeLibrary},
 * whose rules are the only rules: its refusal is turned into a status and a sentence in {@see refused()}. A write
 * changes the library's two tables, and a delete its record in plexus_knowledge_changes under the dashboard's mark, and
 * nothing else. The library is one instance a request, and one made anew for the answer after a write, which says what it
 * wrote (the base's head, and the document or documents it touched), not the base.
 */
class KnowledgeController
{
    /** How deep a body may nest; a base's fields are flat, so a deeper one is not a base's. */
    private const DEPTH = 64;

    private const HALF = 'The body is not valid JSON: a text in it holds half of a character.';

    private const STAMP = 'stamp must be the stamp the page read';

    /**
     * What a stamp that is no stamp of a page is handed to the engine as: no row has it, so the engine says `stale` at the
     * point where it asks the stamp, and its other refusals come in their own order.
     */
    private const NO_SUCH_STAMP = PHP_INT_MIN;

    /** An `id` of a body that is not an integer: one no base has, so that the engine finds the page stale. */
    private const NO_SUCH_ID = PHP_INT_MIN;

    /** The bases the library lists, counted and measured, with no text, and the versions that hold a copy of each. */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            ...(new KnowledgeResource(new KnowledgeLibrary))->list(),
            'can' => $this->can($request),
            'actor' => Actor::shown($request),
        ]);
    }

    /**
     * One base by its name with its documents in order. A name that breaks the library's rule is a base nobody can have
     * saved, and is not looked for.
     */
    public function show(Request $request, string $name): JsonResponse
    {
        $base = $this->named($name) ? (new KnowledgeResource(new KnowledgeLibrary))->detail($name) : null;

        return $base === null
            ? $this->missing()
            : response()->json(['base' => $base, 'can' => $this->can($request), 'actor' => Actor::shown($request)]);
    }

    /**
     * One document of a base, by the base's name and the document's id, with the base's id, name and stamp: the form of a
     * document reads this and no other's text. A name or an id that breaks its rule is not looked for.
     */
    public function document(Request $request, string $name, string $id): JsonResponse
    {
        if (! $this->named($name) || ! $this->numbered($id)) {
            return $this->missing();
        }

        $read = (new KnowledgeLibrary)->document($name, (int) $id);
        if ($read === null) {
            return $this->missing('base');
        }
        if ($read['document'] === null) {
            return $this->missing('document');
        }

        return response()->json(['document' => $read['document'], 'base' => $read['base'], 'can' => $this->can($request), 'actor' => Actor::shown($request)]);
    }

    /**
     * Makes a base of the body's name and description. A field of another type than its rule's is handed to the library
     * as a value its rule refuses with the same sentence, so the library says it and no type error is made. Who made it
     * is the request's actor, never the body.
     */
    public function store(Request $request): JsonResponse
    {
        if (! $request->isJson()) {
            return $this->notJson();
        }
        if (($half = $this->undecodable($request)) !== null) {
            return $half;
        }

        $body = $this->body($request);
        $name = is_string($body['name'] ?? null) ? $body['name'] : '';

        try {
            (new KnowledgeLibrary)->createBase($name, $this->described($body), Actor::of($request));
        } catch (KnowledgeRefused $refusal) {
            return $this->refused($refusal);
        }

        return $this->written($name, [], 201);
    }

    /** Saves a description over the base's, from the stamp the page read; one left out is none. */
    public function update(Request $request, string $name): JsonResponse
    {
        if (! $request->isJson()) {
            return $this->notJson();
        }
        if (! $this->named($name)) {
            return $this->missing();
        }
        if (($half = $this->undecodable($request)) !== null) {
            return $half;
        }

        $body = $this->body($request);
        [$stamp, $shaped] = $this->stampOf($body);

        try {
            (new KnowledgeLibrary)->describe($name, $this->described($body), $stamp, Actor::of($request), $this->idOf($body));
        } catch (KnowledgeRefused $refusal) {
            return $this->refused($refusal, $shaped);
        }

        return $this->written($name);
    }

    /**
     * Deletes the base and its documents; no version changes, each keeps its copy. It needs no body; one sent must be a JSON
     * object, and its `stamp`, when it has one, is the latest stamp the page read of the base and its documents: a base or a
     * document written since is stale, and nothing is deleted.
     */
    public function destroy(Request $request, string $name): JsonResponse
    {
        if ($request->getContent() !== '' && ! $request->isJson()) {
            return $this->notJson();
        }
        if (! $this->named($name)) {
            return $this->missing();
        }
        if (($notObject = $this->deleteBodyRefused($request)) !== null) {
            return $notObject;
        }

        $body = $this->body($request);
        [$stamp, $shaped] = $this->deleteStampOf($body);
        $id = $this->idOf($body);
        $actor = Actor::of($request);

        try {
            SettingsAuthor::as('dashboard', $actor, fn () => (new KnowledgeLibrary)->deleteBase($name, $stamp, $id));
        } catch (KnowledgeRefused $refusal) {
            return $this->refused($refusal, $shaped);
        }

        return response()->json(['deleted' => true]);
    }

    /**
     * Adds the body's documents at the end of the base, in the order given: all or none. A list that is no list, or none,
     * is said under `documents`; each document's problems are the library's, by its place and then by field. A document
     * that is no object is handed on as it is: the library finds it has no name and no text.
     */
    public function addDocuments(Request $request, string $name): JsonResponse
    {
        if (! $request->isJson()) {
            return $this->notJson();
        }
        if (! $this->named($name)) {
            return $this->missing();
        }
        if (($half = $this->undecodable($request)) !== null) {
            return $half;
        }

        $documents = $this->body($request)['documents'] ?? null;
        if (! is_array($documents) || $documents === [] || ! array_is_list($documents)) {
            return $this->unsound(['documents' => ['documents must be a list of at least one document']], 'The knowledge has problems.');
        }

        try {
            $added = (new KnowledgeLibrary)->addDocuments($name, $documents, Actor::of($request));
        } catch (KnowledgeRefused $refusal) {
            return $this->refused($refusal);
        }

        return $this->written($name, ['documents' => array_map($this->entry(...), $added)], 201);
    }

    /**
     * Puts the base's documents in the order of the ids given, from the stamp the page read of the base. An `order` that is
     * no list is handed to the library as a list it refuses with its own sentence.
     */
    public function order(Request $request, string $name): JsonResponse
    {
        if (! $request->isJson()) {
            return $this->notJson();
        }
        if (! $this->named($name)) {
            return $this->missing();
        }
        if (($half = $this->undecodable($request)) !== null) {
            return $half;
        }

        $body = $this->body($request);
        [$stamp, $shaped] = $this->stampOf($body);
        $order = $body['order'] ?? null;

        try {
            (new KnowledgeLibrary)->order($name, is_array($order) && array_is_list($order) ? $order : [null], $stamp, Actor::of($request), $this->idOf($body));
        } catch (KnowledgeRefused $refusal) {
            return $this->refused($refusal, $shaped);
        }

        return $this->written($name);
    }

    /**
     * Saves a document's name and text over it, from the stamp the page read of the document. The document is the base's
     * by its address: the id of another base's is not found. A field of another type than its rule's is handed to the
     * library as a value its rule refuses with the same sentence.
     */
    public function saveDocument(Request $request, string $name, string $id): JsonResponse
    {
        if (! $request->isJson()) {
            return $this->notJson();
        }
        if (! $this->named($name) || ! $this->numbered($id)) {
            return $this->missing();
        }
        if (($half = $this->undecodable($request)) !== null) {
            return $half;
        }

        $body = $this->body($request);
        [$stamp, $shaped] = $this->stampOf($body);

        try {
            $saved = (new KnowledgeLibrary)->saveDocument(
                (int) $id,
                is_string($body['name'] ?? null) ? $body['name'] : '',
                is_string($body['text'] ?? null) ? $body['text'] : '',
                $stamp,
                Actor::of($request),
                $name,
            );
        } catch (KnowledgeRefused $refusal) {
            return $this->refused($refusal, $shaped);
        }

        return $this->written($name, ['document' => $this->entry($saved)]);
    }

    /**
     * Deletes a document of the base and moves the base's stamp. It needs no body; one sent must be a JSON object, and its
     * `stamp`, when it has one, is the stamp the page read of the document: one saved since is stale and stays.
     */
    public function deleteDocument(Request $request, string $name, string $id): JsonResponse
    {
        if ($request->getContent() !== '' && ! $request->isJson()) {
            return $this->notJson();
        }
        if (! $this->named($name) || ! $this->numbered($id)) {
            return $this->missing();
        }
        if (($notObject = $this->deleteBodyRefused($request)) !== null) {
            return $notObject;
        }

        [$stamp, $shaped] = $this->deleteStampOf($this->body($request));
        $actor = Actor::of($request);

        try {
            SettingsAuthor::as('dashboard', $actor, fn () => (new KnowledgeLibrary)->deleteDocument((int) $id, $actor, $name, $stamp));
        } catch (KnowledgeRefused $refusal) {
            return $this->refused($refusal, $shaped);
        }

        return $this->written($name, ['deleted' => true]);
    }

    /**
     * Renames a base by its row's id, from the stamp the page read of the base. It reaches only a row whose stored name
     * breaks the rule, which the routes by name cannot address; a name that keeps the rule is fixed once the base is made
     * (versions hold their copies under it), and its row is refused with a 409. The record keeps the old name only.
     */
    public function rename(Request $request, string $id): JsonResponse
    {
        if (! $request->isJson()) {
            return $this->notJson();
        }
        if (! $this->numbered($id)) {
            return $this->missing();
        }
        if (($half = $this->undecodable($request)) !== null) {
            return $half;
        }

        $body = $this->body($request);
        $name = is_string($body['name'] ?? null) ? $body['name'] : '';
        [$stamp, $shaped] = $this->stampOf($body);
        $actor = Actor::of($request);

        try {
            SettingsAuthor::as('dashboard', $actor, fn () => (new KnowledgeLibrary)->renameBase((int) $id, $name, $stamp, $actor));
        } catch (KnowledgeRefused $refusal) {
            return $this->refused($refusal, $shaped);
        }

        return $this->written($name);
    }

    /**
     * Deletes a base and its documents by its row's id, as {@see destroy()} does by its name, and only a row whose stored
     * name breaks the rule: a row that keeps it is a 409, so a page that read it under its old name deletes nothing when
     * another has renamed it meanwhile.
     */
    public function destroyById(Request $request, string $id): JsonResponse
    {
        if ($request->getContent() !== '' && ! $request->isJson()) {
            return $this->notJson();
        }
        if (! $this->numbered($id)) {
            return $this->missing();
        }
        if (($notObject = $this->deleteBodyRefused($request)) !== null) {
            return $notObject;
        }

        [$stamp, $shaped] = $this->deleteStampOf($this->body($request));
        $actor = Actor::of($request);

        try {
            SettingsAuthor::as('dashboard', $actor, fn () => (new KnowledgeLibrary)->deleteBaseById((int) $id, $stamp));
        } catch (KnowledgeRefused $refusal) {
            return $this->refused($refusal, $shaped);
        }

        return response()->json(['deleted' => true]);
    }

    /** @return array{edit: bool} whether the reader may write the library: the page draws its controls by it */
    private function can(Request $request): array
    {
        return ['edit' => Abilities::allows($request, 'editPlexus')];
    }

    /**
     * A body whose JSON holds half of a character (an escaped UTF-16 surrogate with no partner, which `JSON.stringify` writes
     * for a stray one) cannot be read; it is said in its own sentence, so a page does not hear its filled fields called blank.
     * Any other body that is not a JSON object is read by `body()` as one of no fields, as before.
     */
    private function undecodable(Request $request): ?JsonResponse
    {
        json_decode($request->getContent(), true, self::DEPTH);

        return json_last_error() === JSON_ERROR_UTF16 ? response()->json(['message' => self::HALF], 422) : null;
    }

    /**
     * The body's fields. A body that is not a JSON object is one of no fields, whose problems are then said under each.
     *
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent(), true, self::DEPTH);

        return is_array($body) && ! array_is_list($body) ? $body : [];
    }

    /**
     * The body's description: none when left out or null, itself when a string, and any other type as a value the rule of
     * a description refuses with its own sentence (it is not one line).
     */
    private function described(array $body): ?string
    {
        $description = $body['description'] ?? null;

        return $description === null || is_string($description) ? $description : "a\nb";
    }

    /**
     * The body's `stamp` as the engine takes it, and whether it was one: an integer, or null for a page that read none.
     * Left out or of any other type it is one no row has, which the engine finds stale, and {@see refused()} says under
     * `stamp` instead.
     *
     * @return array{?int, bool}
     */
    private function stampOf(array $body): array
    {
        $stamp = $body['stamp'] ?? null;
        if (array_key_exists('stamp', $body) && ($stamp === null || is_int($stamp))) {
            return [$stamp, true];
        }

        return [self::NO_SUCH_STAMP, false];
    }

    /**
     * The body's `id` as the engine takes it: the id of the base the page read, when it sent one. Any value that is not
     * an integer is one no base has, which the engine finds stale; left out or null it asks nothing, as before.
     */
    private function idOf(array $body): ?int
    {
        $id = $body['id'] ?? null;

        return $id === null || is_int($id) ? $id : self::NO_SUCH_ID;
    }

    /**
     * The `stamp` of a delete's body as the engine takes it: read as {@see stampOf()} reads it when the body has one, and
     * false when it has none, which asks no stamp, so a delete sent with no body deletes as it always has.
     *
     * @return array{int|false|null, bool}
     */
    private function deleteStampOf(array $body): array
    {
        return array_key_exists('stamp', $body) ? $this->stampOf($body) : [false, true];
    }

    /**
     * The answer to a delete's body that is sent and is not a JSON object once decoded (a list, a string, a number, null,
     * or no JSON at all): a 422 with its sentence, so that it deletes nothing rather than being read as no fields, which
     * asks no stamp. No body, and `{}`, are null: they delete with no stamp asked.
     */
    private function deleteBodyRefused(Request $request): ?JsonResponse
    {
        $content = $request->getContent();
        if ($content === '' || json_decode($content, false, self::DEPTH) instanceof \stdClass) {
            return null;
        }

        return response()->json(['message' => 'The body must be a JSON object.'], 422);
    }

    /** Whether a name in an address is one the library can hold: any other is not looked for. */
    private function named(string $name): bool
    {
        return KnowledgeLibrary::problemsOfBase(['name' => $name]) === [];
    }

    /** Whether an id in an address is a document's number: digits, no leading zero, at most 18 of them. */
    private function numbered(string $id): bool
    {
        return preg_match('/\A[1-9]\d{0,17}\z/', $id) === 1;
    }

    /**
     * What a write wrote: the base as it stands after it, as its head (id, name, stamp, latest stamp) from a library made
     * anew, and no text; the write's own `document`, `documents` or `deleted` after it. The page reads the base again for
     * the rest. A base that is gone by then is a 404 of the base.
     *
     * @param  array<string, mixed>  $more
     */
    private function written(string $name, array $more = [], int $status = 200): JsonResponse
    {
        $head = (new KnowledgeLibrary)->head($name);

        return $head === null
            ? $this->missing('base')
            : response()->json(['written' => $head, ...$more], $status);
    }

    /** @return array{id: int, name: string, bytes: int, stamp: ?int} a document as a write says it, without its text */
    private function entry(KnowledgeDocument $document): array
    {
        return ['id' => (int) $document->getKey(), 'name' => (string) $document->name, 'bytes' => (int) $document->bytes, 'stamp' => KnowledgeLibrary::stamp($document)];
    }

    /**
     * A refusal of the library as a status and its sentence: a field's problems are a 422, a base's name taken a 409 as
     * is a stamp gone stale, a base or a document that is not there a 404, and the tables not there a 409 with their
     * sentence. When the page's stamp was not one, the refusal that would have asked it says that instead, with the
     * other fields' problems.
     *
     * @param  bool  $stamped  whether the body's stamp was one; false adds the problem of it to those the library found
     */
    private function refused(KnowledgeRefused $refusal, bool $stamped = true): JsonResponse
    {
        if (! $stamped && in_array($refusal->reason, ['unsound', 'stale'], true)) {
            return $this->unsound([...$refusal->problems, 'stamp' => [self::STAMP]], 'The knowledge has problems.');
        }

        return match ($refusal->reason) {
            'unsound' => $this->unsound($refusal->problems, $refusal->getMessage()),
            'taken' => $refusal->problems !== []
                ? $this->unsound($refusal->problems, $refusal->getMessage())
                : response()->json(['message' => $refusal->getMessage()], 409),
            'missing' => $this->missing($refusal->problems['gone'] ?? null),
            default => response()->json(['message' => $refusal->getMessage()], 409),
        };
    }

    /**
     * Problems by field, or of several documents by their place and then by field: always a JSON object, so that those
     * of the place 0 alone are not a list.
     *
     * @param  array<int|string, mixed>  $problems
     */
    private function unsound(array $problems, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'problems' => (object) $problems], 422);
    }

    private function notJson(): JsonResponse
    {
        return response()->json(['message' => 'The body must be JSON.'], 415);
    }

    /** @param  ?string  $gone  'base' or 'document' when the library says which is not there; none says nothing of it */
    private function missing(?string $gone = null): JsonResponse
    {
        return response()->json($gone === null ? ['message' => 'Not found.'] : ['message' => 'Not found.', 'gone' => $gone], 404);
    }
}
