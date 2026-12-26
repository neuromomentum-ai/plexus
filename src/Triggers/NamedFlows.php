<?php

namespace NeuroMomentum\Plexus\Triggers;

use Illuminate\Database\Query\Builder;
use NeuroMomentum\Plexus\Graph\Returns;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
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
     * version. Read once, as knowReturned() reads it.
     *
     * @return list<array{path: string, type: string, list: bool, ends: ?list<string>, refused: ?string}>
     */
    public function returns(string $slug, Registry $registry): array
    {
        $this->knowReturned([$slug], $registry);

        return $this->returned[$slug];
    }

    /**
     * What returns() asks for all of these: the flows not yet known in one statement, their newest versions in another.
     *
     * @param  list<string>  $slugs
     */
    public function knowReturned(array $slugs, Registry $registry): void
    {
        $unread = array_values(array_unique(array_filter($slugs, fn (string $slug) => ! isset($this->returned[$slug]))));
        if ($unread === []) {
            return;
        }

        $this->know($unread);
        $ids = [];
        foreach ($unread as $slug) {
            $ids[$slug] = $this->known[$slug]?->getKey();
        }
        $named = array_values(array_filter($ids));
        $graphs = $named === [] ? [] : Version::query()->whereIn('flow_id', $named)
            ->where('number', fn (Builder $newest) => $newest->from('plexus_versions as other')->selectRaw('max(number)')->whereColumn('other.flow_id', 'plexus_versions.flow_id'))
            ->get(['id', 'flow_id', 'graph'])->pluck('graph', 'flow_id');

        foreach ($ids as $slug => $id) {
            $this->returned[$slug] = (new Returns($registry))->of($graphs[$id ?? 0] ?? null)['rows'];
        }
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
