<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Evaluating;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Version;

/**
 * Evaluating a version from the dashboard: what it would cost, and starting, replaying and stopping it. What may be
 * done and why not is {@see Evaluating}'s; this finds the rows and reads the body.
 */
class EvaluatingController
{
    use FindsVersions;

    public function __construct(private readonly Evaluating $evaluating) {}

    /** What a new evaluation of the version would play and cost: a read, which writes nothing. */
    public function estimate(string $id): JsonResponse
    {
        $version = $this->find($id, with: false);

        return $version === null ? $this->missing() : response()->json($this->evaluating->ofVersion($version));
    }

    /** What a replay of the evaluation would play and cost: a read, which writes nothing. */
    public function replayEstimate(string $id): JsonResponse
    {
        $evaluation = $this->evaluation($id);

        return $evaluation === null ? $this->missing() : response()->json($this->evaluating->ofEvaluation($evaluation));
    }

    /** Starts an evaluation of the version under the limit the body gives, after the estimate the person was shown. */
    public function start(Request $request, string $id): JsonResponse
    {
        return $this->acted($request, $this->find($id, with: false), fn (Version $version, \stdClass $body) => $this->evaluating->start($version, $body));
    }

    /** Replays what an evaluation that ended in an error lacks, under the limit the body gives. */
    public function replay(Request $request, string $id): JsonResponse
    {
        return $this->acted($request, $this->evaluation($id), fn (Evaluation $evaluation, \stdClass $body) => $this->evaluating->replay($evaluation, $body));
    }

    /** Stops an evaluation that is being played. The body is JSON, as every write of the dashboard, and is not read. */
    public function stop(Request $request, string $id): JsonResponse
    {
        return $this->acted($request, $this->evaluation($id), fn (Evaluation $evaluation) => $this->evaluating->stop($evaluation, Actor::of($request)));
    }

    /**
     * An act on a row: a 404 when there is none, then the body or its refusal, then what {@see Evaluating} answers.
     *
     * @param  \Closure(Version|Evaluation, \stdClass): array{0: int, 1: array<string, mixed>}  $act
     */
    private function acted(Request $request, Version|Evaluation|null $row, \Closure $act): JsonResponse
    {
        if ($row === null) {
            return $this->missing();
        }

        $body = $this->body($request);

        return $body instanceof JsonResponse ? $body : $this->answer($act($row, $body));
    }

    /**
     * The body as an object; one that is JSON but not an object is read as an empty one, which gives no limit. A body
     * sent as anything but JSON is not read whatever it holds.
     */
    private function body(Request $request): \stdClass|JsonResponse
    {
        if (! $request->isJson()) {
            return JsonBody::notJson();
        }

        $body = json_decode($request->getContent());

        return $body instanceof \stdClass ? $body : new \stdClass;
    }

    /** @param  array{0: int, 1: array<string, mixed>}  $answer  a status and a body, as {@see Evaluating} answers */
    private function answer(array $answer): JsonResponse
    {
        return response()->json($answer[1], $answer[0]);
    }

    private function evaluation(string $id): ?Evaluation
    {
        return AddressId::reads($id) ? Evaluation::query()->find((int) $id) : null;
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
