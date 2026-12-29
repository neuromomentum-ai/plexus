<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\CaseWriting;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\PageStamp;
use NeuroMomentum\Plexus\Dashboard\Resources\CaseChanges;
use NeuroMomentum\Plexus\Dashboard\Resources\CaseResource;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Http\ListParameters;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Json;

/**
 * A flow's case set: read whole, and a case tried against its examples with nothing stored. Both are for one whom
 * `exportPlexus` or `casePlexus` allows; no gate on a route can say "or", so this asks both, each by its own name,
 * before it looks for the flow. The writes are behind `casePlexus` and credited by `plexus.credits`.
 */
class CasesController
{
    public const REFUSED = "Reading a flow's cases needs a permission you do not have.";

    private const CASE = 'case must be an object.';

    public function index(Request $request, string $slug, CaseResource $cases): JsonResponse
    {
        return $this->read($request, $slug, fn (Flow $flow, array $may) => response()->json($cases->of($flow, $may['change'])));
    }

    /**
     * The flow's case changes, fifty to a page, newest first, for one who may read the set; with `?change=<id>`, the set
     * as it stood before that change, for "Show the case as it was".
     */
    public function changes(Request $request, string $slug, CaseChanges $history): JsonResponse
    {
        return $this->read($request, $slug, function (Flow $flow) use ($request, $history) {
            $change = $request->query('change');
            if ($change !== null && $change !== '') {
                $id = ListParameters::whole($change);
                if ($id === null) {
                    return response()->json(['message' => ListParameters::sentence('change')], 422);
                }
                $found = $flow->caseChanges()->whereKey($id)->first();

                return $found === null ? $this->missing() : response()->json($history->before($found));
            }

            return ListParameters::paged($request, fn (int $page): array => $history->page($flow, $page));
        });
    }

    /**
     * Plays a case's examples through its checks by the rules a save uses ({@see CaseSet::tryCase()}); writes nothing.
     * A host's check that throws is answered 422 and reported. A flow with no set judges the group against the body's
     * `groups`; with a set stored, `groups` is refused.
     */
    public function try(Request $request, string $slug, Registry $registry): JsonResponse
    {
        return $this->read($request, $slug, fn (Flow $flow) => $this->tried($request, $flow, $registry));
    }

    /** The answer to a try for the flow it is about: what the body must hold, then what the checks say of the case. */
    private function tried(Request $request, Flow $flow, Registry $registry): JsonResponse
    {
        $body = JsonBody::object($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $case = $body['case'] ?? null;
        if (! Json::isObject($case)) {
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
            if (! Json::isObject($body['groups'])) {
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
            return Json::isObject($body['case'] ?? null)
                ? $writing->save($flow, $id, $body['case'], $stamp)
                : [422, ['message' => self::CASE]];
        });
    }

    /** Adds a case after the last; a flow with no set is given one by the set's own write. */
    public function store(Request $request, string $slug, CaseWriting $writing): JsonResponse
    {
        return $this->written($request, $slug, CaseWriting::CASE_UNSOUND, function (Flow $flow, array $body, ?string $stamp) use ($writing) {
            return Json::isObject($body['case'] ?? null)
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
     * What every read asks first: the ability to read, so that a 404 tells nothing to one without it, then the flow.
     *
     * @param  \Closure(Flow, array{read: bool, change: bool}): JsonResponse  $read
     */
    private function read(Request $request, string $slug, \Closure $read): JsonResponse
    {
        $may = CaseResource::abilities($request);
        if (! $may['read']) {
            return response()->json(['message' => self::REFUSED], 403);
        }

        $flow = Flow::bySlug($slug);

        return $flow === null ? $this->missing() : $read($flow, $may);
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
        if (! array_key_exists('stamp', $body) || ($stamp !== null && ! PageStamp::reads($stamp))) {
            return response()->json(['message' => $unsound, 'problems' => ['stamp' => [PageStamp::REFUSED]]], 422);
        }

        [$status, $answer] = $write($flow, $body, $stamp);

        return response()->json($answer, $status);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
