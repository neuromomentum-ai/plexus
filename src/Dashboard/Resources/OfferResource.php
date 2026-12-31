<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use NeuroMomentum\Plexus\Dashboard\OfferWriting;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Offers\Calls;
use NeuroMomentum\Plexus\Offers\Config;
use NeuroMomentum\Plexus\Offers\Offer;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Registry;

/** A flow as a tool for outside agents, as the flow's page reads it. */
final class OfferResource
{
    public function __construct(private readonly Registry $registry, private readonly Calls $calls) {}

    /**
     * What is taken is the active version's, or the newest's where none is active; null with no version.
     *
     * @return array<string, mixed>
     */
    public function of(Flow $flow): array
    {
        $offer = Offer::of($flow);
        $active = $flow->activeVersion;
        $version = $active instanceof Version ? $active : InputFields::newest($flow);

        return [
            'offer' => $offer === null ? null : get_object_vars($offer),
            'stamp' => OfferWriting::stamp($flow),
            // Null on a host that has not run the migrations: no agent reaches it there.
            'calls' => Tokens::migrated() ? ($this->calls->inTheLastDay()[$flow->getKey()] ?? 0) : null,
            'shown' => Offer::shown($flow),
            'off' => AgentsResource::off(),
            'wait' => Config::wait(),
            'takes' => $version === null ? null : InputFields::taken($version, $this->registry),
        ];
    }
}
