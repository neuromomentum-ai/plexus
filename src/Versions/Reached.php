<?php

namespace NeuroMomentum\Plexus\Versions;

/** What Reach finds: each version counts once, the nearest first. */
final class Reached
{
    /**
     * @param  list<array{node: string, flow: string, model: ?string}>  $models  the nodes that call a model, with their flow's slug; `model` null where the node names none
     * @param  list<array{node: string, flow: string}>  $approvals  the approval nodes, with their flow's slug
     * @param  ?array{slug: string, name: string, number: int}  $model  the version called directly through which a model is first reached
     * @param  ?array{slug: string, number: int, own: bool}  $wait  the version called directly through which a wait is first reached; `own` where that version itself holds the node
     * @param  ?array{slug: string, name: string, number: int}  $unread  the first version called, at any depth, that this application cannot read
     */
    public function __construct(
        public readonly bool $callsModel,
        public readonly bool $waits,
        public readonly array $models,
        public readonly array $approvals,
        public readonly ?array $model = null,
        public readonly ?array $wait = null,
        public readonly ?array $unread = null,
    ) {}
}
