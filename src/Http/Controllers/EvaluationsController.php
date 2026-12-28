<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\EvaluationComparison;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Http\ListParameters;
use NeuroMomentum\Plexus\Models\Evaluation;

/** The evaluations, their plays and a play's judge, for the dashboard: a read, which writes nothing. */
class EvaluationsController
{
    private const LIMIT = 100;

    public function index(Request $request, EvaluationResource $resource): JsonResponse
    {
        $query = Evaluation::query();

        $refused = ListParameters::walk($request, ['flow'], function (string $name, string $value) use ($query) {
            ListParameters::ofFlow($query, $value);

            return true;
        });
        if ($refused !== null) {
            return response()->json(['message' => ListParameters::NOT_A_SLUG], 422);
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
        $play = $evaluation === null || ! AddressId::reads($result)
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
        if (! AddressId::reads($id)) {
            return null;
        }

        $query = Evaluation::query()->with(['flow', 'version:id,number,hash']);

        return ($counted ? $query->withCount(EvaluationResource::counts()) : $query)->find((int) $id);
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
