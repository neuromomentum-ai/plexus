<?php

namespace NeuroMomentum\Plexus\Evaluation;

/** One case's answers for one play of it, taken in order across its turns: what the person answers at each approval. */
final class CaseAnswers
{
    /** @param  array<string, list<array{answer: string, note?: string}>>  $approvals  as the case holds them */
    public function __construct(private array $approvals) {}

    /**
     * The next answer for the node, taken; null when the case gives none left for it.
     *
     * @return array{answer: string, note: ?string}|null
     */
    public function next(string $nodeId): ?array
    {
        if (($this->approvals[$nodeId] ?? []) === []) {
            return null;
        }
        $answer = array_shift($this->approvals[$nodeId]);

        return ['answer' => $answer['answer'], 'note' => $answer['note'] ?? null];
    }

    public static function noneLeft(string $nodeId): string
    {
        return "The case gives no answer left for the node {$nodeId}, which waits for a person.";
    }
}
