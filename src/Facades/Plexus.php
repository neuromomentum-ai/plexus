<?php

namespace NeuroMomentum\Plexus\Facades;

use Illuminate\Support\Facades\Facade;

/** @mixin \NeuroMomentum\Plexus\Plexus */
class Plexus extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \NeuroMomentum\Plexus\Plexus::class;
    }
}
