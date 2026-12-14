<?php

namespace NeuroMomentum\Plexus\Tests\Support;

/** An event of the host's application. */
final class OrderPaid
{
    public function __construct(
        public readonly Order $order,
        public readonly float $total,
    ) {}
}
