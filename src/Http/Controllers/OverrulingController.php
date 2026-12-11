<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Exceptions\OverruleRefused;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;

/**
 * Setting a judge's flag aside on one play from the dashboard, and withdrawing it: what either would change, and doing
 * it. What may be done and why not is {@see Overruling}'s; this finds the rows, reads the name and the note, and
 * answers. The name is required, since who overruled or withdrew is what the record keeps.
 */
class OverrulingController
{
    public const NO_NAME = Overruling::NO_NAME;

    public const NO_NAME_TO_WITHDRAW = Overruling::NO_NAME_TO_WITHDRAW;

    public function __construct(private readonly Overruling $overruling, private readonly EvaluationResource $resource) {}

    /**
     * What overruling the play would change, or withdrawing its overrule when it is overruled: a read, which writes
     * nothing. With a refusal (a rule's, then the want of a name) nothing else is said.
     */
    public function foresee(Request $request, string $id, string $result): JsonResponse
    {
        $play = $this->play($id, $result);
        if ($play === null) {
            return $this->missing();
        }

        $evaluation = $play->evaluation;
        $withdrawing = $play->overruled_at !== null;
        $by = Actor::of($request);
        $refusal = $this->refusal($evaluation, $play, $by, $withdrawing);

        try {
            $foreseen = $refusal === null ? $this->overruling->foresee($evaluation, $play) : null;
        } catch (OverruleRefused $refused) {
            // Asked again by the foresight itself: what changed between the two readings is said as any refusal.
            [$refusal, $foreseen] = [$refused->getMessage(), null];
        }

        return response()->json([
            'does' => $withdrawing ? 'withdraw' : 'overrule',
            'refusal' => $refusal,
            'by' => $by,
            'gate' => $foreseen === null || $foreseen['before'] === null ? null : [
                'before' => $this->resource->gate($foreseen['before']),
                'after' => $this->resource->gate($foreseen['after']),
            ],
            'evaluation' => $foreseen['evaluation'] ?? null,
            'version' => $foreseen['version'] ?? null,
        ]);
    }

    /**
     * Overrules the play with the note the body gives. A refused play is not asked for a note: the rules come first,
     * then the name, then the note.
     */
    public function overrule(Request $request, string $id, string $result): JsonResponse
    {
        $play = $this->play($id, $result);
        if ($play === null) {
            return $this->missing();
        }
        if (! $request->isJson()) {
            return $this->notJson();
        }

        $evaluation = $play->evaluation;
        $by = Actor::of($request);
        $refusal = $this->refusal($evaluation, $play, $by, false);
        if ($refusal !== null) {
            return $this->refused($refusal);
        }

        $body = json_decode($request->getContent());
        // What a note may be is the engine's to say, for the console and here; a problem of the note is answered 422.
        $note = $body instanceof \stdClass && is_string($body->note ?? null) ? $body->note : '';
        $unfit = $this->overruling->whyNotNoted($note);
        if ($unfit !== null) {
            return response()->json(['message' => $unfit], 422);
        }

        return $this->done($evaluation, $play, fn () => $this->overruling->overrule($evaluation, $play, $by, $note));
    }

    /**
     * Withdraws the play's overrule. It needs no body; one that is sent must be JSON, as every write of the dashboard,
     * and is not read.
     */
    public function withdraw(Request $request, string $id, string $result): JsonResponse
    {
        $play = $this->play($id, $result);
        if ($play === null) {
            return $this->missing();
        }
        if ($request->getContent() !== '' && ! $request->isJson()) {
            return $this->notJson();
        }

        $evaluation = $play->evaluation;
        $by = Actor::of($request);
        $refusal = $this->refusal($evaluation, $play, $by, true);
        if ($refusal !== null) {
            return $this->refused($refusal);
        }

        return $this->done($evaluation, $play, fn () => $this->overruling->withdraw($evaluation, $play, $by));
    }

    /**
     * What the write did: the play as its own address answers it now, the evaluation's status and its plays overruled,
     * whether the status changed, and what the write came to in the engine's one sentence (with the line about the
     * version in it, when there is one). A refusal met when the rules are asked again under the lock (another tab was
     * quicker) is answered as any refusal.
     *
     * @param  \Closure(): array{status: string, changed: bool, settled: ?string, said: string}  $write
     */
    private function done(Evaluation $evaluation, EvaluationResult $play, \Closure $write): JsonResponse
    {
        try {
            $outcome = $write();
        } catch (OverruleRefused $refused) {
            return $this->refused($refused->getMessage());
        }

        // The write read the play again, and its evaluation with it: the one in hand, with its flow, is the one answered.
        $play->setRelation('evaluation', $evaluation);

        return response()->json([
            'result' => $this->resource->result($play),
            'evaluation' => ['id' => $evaluation->getKey(), 'status' => $evaluation->status, 'overruled' => $evaluation->overruled()],
            'changed' => $outcome['changed'],
            'notes' => [$outcome['said']],
        ]);
    }

    /** Why the play may not be overruled (or its overrule withdrawn) by this reader: a rule's sentence, then the name's. */
    private function refusal(Evaluation $evaluation, EvaluationResult $play, ?string $by, bool $withdrawing): ?string
    {
        $rule = $withdrawing ? $this->overruling->whyNotWithdrawn($evaluation, $play) : $this->overruling->whyNot($evaluation, $play);

        return $rule ?? ($by !== null ? null : ($withdrawing ? self::NO_NAME_TO_WITHDRAW : self::NO_NAME));
    }

    /**
     * The play the address names, read now, with its evaluation and that one's flow as {@see EvaluationResource::result()}
     * reads them; null when either is not there, a play of another evaluation being none.
     */
    private function play(string $id, string $result): ?EvaluationResult
    {
        if (! $this->isId($id) || ! $this->isId($result)) {
            return null;
        }

        $evaluation = Evaluation::query()->with('flow')->find((int) $id);
        $play = $evaluation?->results()->find((int) $result);

        return $play?->setRelation('evaluation', $evaluation);
    }

    private function isId(string $value): bool
    {
        return AddressId::reads($value);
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
