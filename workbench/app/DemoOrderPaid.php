<?php

namespace Workbench\App;

/** For the demo only: an order was paid, which the provider registers as the event `order-paid`. */
final class DemoOrderPaid
{
    public function __construct(public readonly int $order, public readonly float $total) {}
}
