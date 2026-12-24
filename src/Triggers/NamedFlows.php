<?php

namespace NeuroMomentum\Plexus\Triggers;

use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\Returns;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Registry;

/** The flows that flow triggers name, by slug, remembered for the request or the job. Bound scoped. */
final class NamedFlows
{
    /** @var array<string, ?Flow> by the slug asked for, its id, slug and name at least; null where know() found none */
    private array $known = [];

    /** @var array<string, list<array{path: string, type: string, list: bool, ends: ?list<string>, refused: ?string}>> by the slug */
    private array $returned = [];

    /**
     * One statement for a slug not yet known. That no flow has it is not remembered: one may be made after.
     *
     * @return array{slug: string, name: string}|null null where no flow has the slug
     */
    public function of(string $slug): ?array
    {
        if (! array_key_exists($slug, $this->known)) {
            $this->read([$slug]);
        }

        $flow = $this->known[$slug] ?? null;

        return $flow === null ? null : ['slug' => $slug, 'name' => $flow->name];
    }

    /**
     * One statement for all of these not yet known, for a list that asks of() for each: none found is remembered too.
     *
     * @param  list<string>  $slugs
     */
    public function know(array $slugs): void
    {
        $unknown = array_values(array_unique(array_filter($slugs, fn (string $slug) => ! array_key_exists($slug, $this->known))));
        if ($unknown === []) {
            return;
        }

        $this->read($unknown);
        // A collation that ignores case may answer another spelling: only the slug as stored is the flow's.
        foreach ($unknown as $slug) {
            $this->known[$slug] ??= null;
        }
    }

    /**
     * What the newest version of the flow returns, as Returns::of() gives its rows; [] where there is no flow or no
     * version. One statement for a slug, once, and one before it for a flow not yet known.
     *
     * @return list<array{path: string, type: string, list: bool, ends: ?list<string>, refused: ?string}>
     */
    public function returns(string $slug, Registry $registry): array
    {
        if (! isset($this->returned[$slug])) {
            $this->know([$slug]);
            $flow = $this->known[$slug];
            $newest = $flow === null ? null : InputFields::newest($flow);
            $this->returned[$slug] = (new Returns($registry))->of($newest?->graph)['rows'];
        }

        return $this->returned[$slug];
    }

    /** A flow the caller already holds: no statement. */
    public function seen(Flow $flow): void
    {
        $this->known[$flow->slug] = $flow;
    }

    /** @param  list<string>  $slugs */
    private function read(array $slugs): void
    {
        foreach (Flow::query()->whereIn('slug', $slugs)->get(['id', 'slug', 'name']) as $flow) {
            $this->seen($flow);
        }
    }
}
