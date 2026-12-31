<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;

/** What the two controllers that make a token share: the body's fields, the making, its refusal and its answer. */
trait AnswersMadeTokens
{
    /**
     * A body that is no object is one of no fields: its name is then the empty one, which the rule refuses.
     *
     * @return array<array-key, mixed>
     */
    private function tokenBody(Request $request): array
    {
        $body = json_decode($request->getContent(), true, JsonBody::DEPTH);

        return is_array($body) ? $body : [];
    }

    /** @param  array<array-key, mixed>  $body */
    private function tokenName(array $body): string
    {
        return is_string($body['name'] ?? null) ? $body['name'] : '';
    }

    /**
     * The answer of the token $make makes, or its refusal beside the name.
     *
     * @template TRow of object
     *
     * @param  \Closure(): array{0: TRow, 1: string}  $make
     * @param  \Closure(TRow): array<string, mixed>  $row
     */
    private function answerOfMaking(\Closure $make, \Closure $row): JsonResponse
    {
        try {
            [$made, $token] = $make();
        } catch (HookTokenRefused $refusal) {
            return $this->refusedToken(['name' => [$refusal->getMessage()]]);
        }

        return $this->madeToken($row($made), $token);
    }

    /** @param  array<string, list<string>>  $problems  by field; the first sentence is the message */
    private function refusedToken(array $problems): JsonResponse
    {
        return response()->json(['message' => reset($problems)[0], 'problems' => $problems], 422);
    }

    /**
     * The 201 of a made token: its row and the token, once and in clear, with an answer no cache may keep.
     *
     * @param  array<string, mixed>  $row
     */
    private function madeToken(array $row, #[\SensitiveParameter] string $token): JsonResponse
    {
        return response()->json(['made' => $row, 'token' => $token], 201, ['Cache-Control' => 'no-store']);
    }
}
