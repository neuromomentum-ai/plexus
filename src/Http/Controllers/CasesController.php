<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\CaseWriting;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\Resources\CaseChanges;
use NeuroMomentum\Plexus\Dashboard\Resources\CaseResource;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Registry;

/**
 * A flow's case set: read whole, and a case tried against its examples with nothing stored. Both are for one whom
 * `exportPlexus` or `casePlexus` allows; no single gate in front of a route can say "or", so the controller asks both,
 * each by its own name, before it looks for the flow. The writes, one case at a time or the set's own fields, are
 * behind `casePlexus` on their routes, and the dashboard credits them (the `plexus.credits` middleware).
 */
class CasesController
{
    public const REFUSED = "Reading a flow's cases needs a permission you do not have.";

    private const STAMP = 'stamp must be the stamp the page read';

    private const CASE = 'case must be an object.';

    public function index(Request $request, string $slug, CaseResource $cases): JsonResponse
    {
        $may = CaseResource::abilities($request);
        if (! $may['read']) {
            return response()->json(['message' => self::REFUSED], 403);
        }

        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        return response()->json($cases->of($flow, $may['change']));
    }

    /**
     * The flow's case changes, fifty to a page, newest first, for one who may read the set; with `?change=<id>`, the set
     * as it stood before that change, for "Show the case as it was".
     */
    public function changes(Request $request, string $slug, CaseChanges $history): JsonResponse
    {
        if (! CaseResource::abilities($request)['read']) {
            return response()->json(['message' => self::REFUSED], 403);
        }

        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        $change = $request->query('change');
        if ($change !== null && $change !== '') {
            $id = self::whole($change);
            if ($id === null) {
                return response()->json(['message' => 'change must be a whole number of 1 or more.'], 422);
            }
            $found = $flow->caseChanges()->whereKey($id)->first();

            return $found === null ? $this->missing() : response()->json($history->before($found));
        }

        $given = $request->query('page');
        $page = $given === null || $given === '' ? 1 : self::whole($given);
        if ($page === null) {
            return response()->json(['message' => 'page must be a whole number of 1 or more.'], 422);
        }

        return response()->json($history->page($flow, $page));
    }

    /** A whole number of 1 or more as a query gives it, clamped to what stays an integer; null for anything else. */
    private static function whole(mixed $given): ?int
    {
        $digits = is_string($given) ? ltrim($given, '0') : '';
        if (! is_string($given) || ! ctype_digit($given) || $digits === '') {
            return null;
        }

        return strlen($digits) > 9 ? 999999999 : (int) $digits;
    }

    /**
     * Plays a case's examples through its checks by the rules a save uses ({@see CaseSet::tryCase()}), and writes
     * nothing. A host's check that throws is answered 422 with a sentence and reported: a try is a page's question. A
     * flow with no set yet judges the case's group against the `groups` the body gives, those of the set the page is
     * making; with a set stored, `groups` is refused, as the stored set's are the ones a save would judge it by.
     */
    public function try(Request $request, string $slug, Registry $registry): JsonResponse
    {
        if (! CaseResource::abilities($request)['read']) {
            return response()->json(['message' => self::REFUSED], 403);
        }

        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        $body = JsonBody::object($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $case = $body['case'] ?? null;
        if (! self::isObject($case)) {
            return response()->json(['message' => self::CASE], 422);
        }
        $original = $body['original_id'] ?? null;
        if ($original !== null && ! is_string($original)) {
            return response()->json(['message' => "original_id must be a case's id, or null."], 422);
        }

        // The groups a first case is judged against, while the flow has no set to give them: the page holds them with it.
        $stored = is_array($flow->cases) ? $flow->cases : null;
        if (array_key_exists('groups', $body)) {
            if ($stored !== null) {
                return response()->json(['message' => CaseWriting::CASE_UNSOUND, 'problems' => ['set' => ['groups is not a known key when the flow has a case set']]], 422);
            }
            if (! self::isObject($body['groups'])) {
                return response()->json(['message' => 'groups must be an object, or left out.'], 422);
            }
            $stored = ['groups' => $body['groups']];
        }

        try {
            $tried = CaseSet::tryCase($case, $stored, $registry, $original);
        } catch (CheckThrew $threw) {
            report($threw->getPrevious());

            return response()->json(['message' => $threw->getMessage()], 422);
        }

        $sound = (array) $tried['problems'] === [];
        $done = array_filter($tried['examples'], fn (array $example) => $example['does']) === $tried['examples'];

        return response()->json([
            'ok' => $sound && $done,
            'problems' => $tried['problems'],
            'examples' => $tried['examples'],
        ]);
    }

    /** Replaces the case of this id, which the body's case may rename. */
    public function save(Request $request, string $slug, string $id, CaseWriting $writing): JsonResponse
    {
        return $this->written($request, $slug, CaseWriting::CASE_UNSOUND, function (Flow $flow, array $body, ?string $stamp) use ($id, $writing) {
            return self::isObject($body['case'] ?? null)
                ? $writing->save($flow, $id, $body['case'], $stamp)
                : [422, ['message' => self::CASE]];
        });
    }

    /** Adds a case after the last; a flow with no set is given one by the set's own write. */
    public function store(Request $request, string $slug, CaseWriting $writing): JsonResponse
    {
        return $this->written($request, $slug, CaseWriting::CASE_UNSOUND, function (Flow $flow, array $body, ?string $stamp) use ($writing) {
            return self::isObject($body['case'] ?? null)
                ? $writing->add($flow, $body['case'], $stamp)
                : [422, ['message' => self::CASE]];
        });
    }

    public function destroy(Request $request, string $slug, string $id, CaseWriting $writing): JsonResponse
    {
        return $this->written($request, $slug, CaseWriting::CASE_UNSOUND, fn (Flow $flow, array $body, ?string $stamp) => $writing->delete($flow, $id, $stamp));
    }

    /** Replaces the set's runs, groups and judge, and keeps its cases; a flow with no set is given one with its first case. */
    public function set(Request $request, string $slug, CaseWriting $writing): JsonResponse
    {
        return $this->written($request, $slug, CaseWriting::SET_UNSOUND, fn (Flow $flow, array $body, ?string $stamp) => $writing->setFields($flow, $body, $stamp));
    }

    /**
     * What every write asks before it writes: the flow, the body's guards, and a stamp that is the one the page read,
     * or null for a flow the page read with no set; a stamp left out is refused.
     *
     * @param  \Closure(Flow, array, ?string): array{0: int, 1: array<string, mixed>}  $write
     */
    private function written(Request $request, string $slug, string $unsound, \Closure $write): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        $body = JsonBody::object($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $stamp = $body['stamp'] ?? null;
        if (! array_key_exists('stamp', $body) || ($stamp !== null && (! is_string($stamp) || preg_match('/\A[0-9a-f]{64}\z/', $stamp) !== 1))) {
            return response()->json(['message' => $unsound, 'problems' => ['stamp' => [self::STAMP]]], 422);
        }

        [$status, $answer] = $write($flow, $body, $stamp);

        return response()->json($answer, $status);
    }

    /** A JSON object once decoded: an array that is no list, or an empty one. */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
