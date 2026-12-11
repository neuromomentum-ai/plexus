<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Address;
use NeuroMomentum\Plexus\Dashboard\Assets;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/** The one page of the dashboard; the front-end draws everything else, whatever the address beneath the path. */
class ShellController
{
    public function __invoke(Request $request, Assets $assets): View
    {
        // The base path is the application's own, when it is served from a subdirectory; a root dashboard on a domain
        // of its own gives that base alone, or '/'.
        $path = $request->getBasePath().'/'.Address::prefix();
        $path = rtrim($path, '/') ?: '/';

        // A data block, not a script: the flags keep the text from closing the block or the attribute it sits in.
        $back = self::back(PlexusConfig::back(), $request->getBasePath());
        $page = $back === null ? ['path' => $path] : ['path' => $path, 'back' => $back];
        $config = json_encode($page, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);

        return view('plexus::dashboard', [
            'config' => $config,
            'published' => $assets->published(),
            'current' => $assets->current(),
            'entry' => $assets->entry(),
        ]);
    }

    /**
     * The way back the host names (`plexus.back`), or null: a label and an address, both said. The address is a path
     * of the application, put under its own base, or a whole http or https address; anything else (a scheme a browser
     * would run, an address that starts as a path and leaves the host) names no way back, so the page never links
     * where the host did not plainly say.
     *
     * @return array{label: string, url: string}|null
     */
    private static function back(mixed $back, string $base): ?array
    {
        $label = is_array($back) && is_string($back['label'] ?? null) ? trim($back['label']) : '';
        $url = is_array($back) && is_string($back['url'] ?? null) ? trim($back['url']) : '';

        if ($label === '' || $url === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $url) === 1) {
            return ['label' => $label, 'url' => $url];
        }

        // A path: one slash, then anything but a second slash or a backslash, which a browser reads as another host.
        return preg_match('#^/(?![/\\\\])#', $url) === 1 ? ['label' => $label, 'url' => $base.$url] : null;
    }
}
