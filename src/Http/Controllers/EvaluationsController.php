<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\EvaluationComparison;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;

/** The evaluations, their plays and a play's judge, for the dashboard: a read, which writes nothing. */
class EvaluationsController
{
    private const LIMIT = 100;

    public function index(Request $request, EvaluationResource $resource): JsonResponse
    {
        $query = Evaluation::query();
        $flow = $request->query('flow');

        // An empty value is no filter, as an absent one; any other that is not a string is not allowed.
        if ($flow !== null && $flow !== '') {
            if (! is_string($flow)) {
                return response()->json(['message' => 'flow must be a slug.'], 422);
            }
            $query->whereIn('flow_id', Flow::query()->where('slug', $flow)->select('id'));
        }

        $evaluations = $query
            ->with(['flow:id,slug,name', 'version:id,number,hash'])
            ->withCount(EvaluationResource::counts())
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        // Which of the page's running evaluations are abandoned, in one query, not one a row.
        $abandoned = EvaluationResource::abandonedOf($evaluations);

        return response()->json([
            'evaluations' => $evaluations->map(fn (Evaluation $evaluation) => $resource->summary($evaluation, isset($abandoned[$evaluation->getKey()])))->all(),
        ]);
    }

    public function show(Request $request, string $id, EvaluationResource $resource): JsonResponse
    {
        $evaluation = $this->find($id);

        return $evaluation === null
            ? $this->missing()
            : response()->json(['evaluation' => $resource->detail($evaluation, $request)]);
    }

    /** The evaluation set against another chosen by hand: both of one flow, both ended as passed or failed. */
    public function compare(string $id, string $other): JsonResponse
    {
        $evaluation = $this->find($id, false);
        $base = $this->find($other, false);

        if ($evaluation === null || $base === null) {
            return $this->missing();
        }
        if ($evaluation->is($base)) {
            return $this->refused('Choose another evaluation.');
        }
        if ($evaluation->flow_id !== $base->flow_id) {
            return $this->refused('The two evaluations are of different flows.');
        }
        if (! in_array($evaluation->status, EvaluationStatus::JUDGED, true) || ! in_array($base->status, EvaluationStatus::JUDGED, true)) {
            return $this->refused('An evaluation that has not ended as passed or failed cannot be compared.');
        }

        return response()->json(['comparison' => EvaluationComparison::between($base, $evaluation)]);
    }

    public function result(string $id, string $result, EvaluationResource $resource): JsonResponse
    {
        $evaluation = $this->find($id, false);
        $play = $evaluation === null || ! $this->isId($result)
            ? null
            : $evaluation->results()->find((int) $result);

        if ($play === null) {
            return $this->missing();
        }
        $play->setRelation('evaluation', $evaluation->load('flow'));

        return response()->json(['result' => $resource->result($play)]);
    }

    private function find(string $id, bool $counted = true): ?Evaluation
    {
        if (! $this->isId($id)) {
            return null;
        }

        $query = Evaluation::query()->with(['flow', 'version:id,number,hash']);

        return ($counted ? $query->withCount(EvaluationResource::counts()) : $query)->find((int) $id);
    }

    private function isId(string $value): bool
    {
        return AddressId::reads($value);
    }

    private function refused(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
