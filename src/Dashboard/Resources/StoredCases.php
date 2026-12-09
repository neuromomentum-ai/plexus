<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Registry;

/**
 * A flow's stored case set as one dashboard answer reads it: what is wrong with it here, as `CaseSet::fromArray()` says
 * it, its examples played once for the whole answer, however many of its parts ask (the cases' box, the flow's counts,
 * a version's mark). A check that throws while they are played makes the set one that does not read here, said in a
 * sentence, and the host's exception is reported once. A read: nothing is written.
 */
final class StoredCases
{
    /** @var array<string, array{problems: list<string>, threw: ?string}> by the set's content: the registry is the answer's */
    private array $read = [];

    public function __construct(private readonly Registry $registry) {}

    /**
     * The set's faults here, empty when it reads or there is none, and the sentence of a check that threw while its
     * examples were played (that sentence is then its one fault).
     *
     * @return array{problems: list<string>, threw: ?string}
     */
    public function of(Flow $flow): array
    {
        if (! is_array($flow->cases)) {
            return ['problems' => [], 'threw' => null];
        }

        return $this->read[hash('sha256', serialize($flow->cases))] ??= $this->played($flow->cases);
    }

    /** Whether the flow holds a set that reads here: a version's mark follows its evaluations only then. */
    public function readable(Flow $flow): bool
    {
        return is_array($flow->cases) && $this->of($flow)['problems'] === [];
    }

    /** @return array{problems: list<string>, threw: ?string} */
    private function played(array $set): array
    {
        try {
            return ['problems' => array_column(CaseSet::faults($set, $this->registry), 1), 'threw' => null];
        } catch (CheckThrew $threw) {
            report($threw->getPrevious());

            return ['problems' => [$threw->getMessage()], 'threw' => $threw->getMessage()];
        }
    }
}
