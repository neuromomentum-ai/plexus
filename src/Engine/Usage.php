<?php

namespace NeuroMomentum\Plexus\Engine;

final class Usage
{
    /**
     * $model is the model that answered, which a provider may name by a dated id; $requested is the one the
     * spec named, or null when it named none. $input is the uncached input: cache reads and writes are
     * counted apart, never inside it.
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly int $input = 0,
        public readonly int $output = 0,
        public readonly int $cacheRead = 0,
        public readonly int $cacheWrite = 0,
        public readonly ?string $requested = null,
    ) {}
}
