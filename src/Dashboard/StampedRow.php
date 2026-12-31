<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Models\Flow;

/** A write of a flow from the stamp a page read, on the flow's row read again for update. */
final class StampedRow
{
    /**
     * Runs $write on the row in one transaction, or answers 404 where the flow is gone and 409 where the row's stamp is
     * no longer the page's. $first runs before the row is locked, for a write that holds other rows too.
     *
     * @param  \Closure(Flow): string  $stampOf
     * @param  \Closure(Flow): array{0: int, 1: array<string, mixed>}  $write
     * @return array{0: int, 1: array<string, mixed>} the status and the answer
     */
    public static function write(
        Flow $flow,
        string $stamp,
        \Closure $stampOf,
        string $stale,
        \Closure $write,
        ?\Closure $first = null,
    ): array {
        $connection = (new Flow)->getConnection();

        return $connection->transaction(function () use ($flow, $stamp, $stampOf, $stale, $write, $first) {
            if ($first !== null) {
                $first();
            }
            $row = Flow::query()->whereKey($flow->getKey())->lockForUpdate()->first();
            if ($row === null) {
                return NotFound::pair();
            }

            return hash_equals($stampOf($row), $stamp) ? $write($row) : [409, ['message' => $stale]];
        }, 3);
    }
}
