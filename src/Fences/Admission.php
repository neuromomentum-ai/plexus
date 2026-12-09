<?php

namespace NeuroMomentum\Plexus\Fences;

/**
 * What the fences would say to a run asked for now: whether it is admitted, or the reason and the flow's words for
 * it, and what each limit of the flow has used and left (see Fences::limits()). A reading, not a reservation.
 */
final class Admission
{
    /**
     * @param  ?string  $period  `day` or `month` when the reason is `budget`, else null
     * @param  list<array{name: string, by: string, tag: ?string, max: int, per_hours: int, used: ?int, left: ?int, applies: bool}>  $limits
     */
    public function __construct(
        public readonly bool $admitted,
        public readonly ?string $reason,
        public readonly ?string $period,
        public readonly string $text,
        public readonly array $limits,
    ) {}

    /** @return array{admitted: bool, reason: ?string, period: ?string, text: string, limits: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'admitted' => $this->admitted,
            'reason' => $this->reason,
            'period' => $this->period,
            'text' => $this->text,
            'limits' => $this->limits,
        ];
    }
}
