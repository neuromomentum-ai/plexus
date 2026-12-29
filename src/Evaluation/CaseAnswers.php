<?php

namespace NeuroMomentum\Plexus\Evaluation;

use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\WaitAnswer;

/**
 * One case's answers for one play of it, taken in order across its turns and the runs they call: what the person
 * answers at each approval, and how the calls of each sub-flow node end.
 */
final class CaseAnswers
{
    /** The answers of an approval that a case can give. */
    public const array ANSWERS = [WaitAnswer::YES, WaitAnswer::NO, WaitAnswer::NONE];

    /** The results of a call that a case can say, each also the port the call then leaves by. */
    public const array RESULTS = [RunStatus::REFUSED, RunStatus::FAILED];

    /** What the step of a call says for its error when the case gave its result. */
    public const SAID = 'The case answered for this call.';

    /**
     * @param  array<string, list<array{answer: string, note?: string}>>  $approvals  as the case holds them
     * @param  array<string, list<string>>  $subflows  as the case holds them: each `refused` or `failed`
     */
    public function __construct(private array $approvals, private array $subflows = []) {}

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

    /** The next result for a call of the node, taken; null when the case gives none left for it: the call is then played. */
    public function call(string $nodeId): ?string
    {
        return ($this->subflows[$nodeId] ?? []) === [] ? null : array_shift($this->subflows[$nodeId]);
    }

    public static function noneLeft(string $nodeId): string
    {
        return "The case gives no answer left for the node {$nodeId}, which waits for a person.";
    }
}
