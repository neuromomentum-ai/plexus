<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use NeuroMomentum\Plexus\Dashboard\Address;
use NeuroMomentum\Plexus\Dashboard\Assets;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/** The one page of the dashboard; the front-end draws everything else, whatever the address beneath the path. */
class ShellController
{
    public function __invoke(Request $request, Assets $assets): Response
    {
        // The base path is the application's own, when it is served from a subdirectory; a root dashboard on a domain
        // of its own gives that base alone, or '/'.
        $path = $request->getBasePath().'/'.Address::prefix();
        $path = rtrim($path, '/') ?: '/';

        // A data block, not a script: the flags keep the text from closing the block or the attribute it sits in.
        $back = self::back(PlexusConfig::back(), $request->getBasePath());
        $page = $back === null ? ['path' => $path] : ['path' => $path, 'back' => $back];

        if (PlexusConfig::unsavedEdits()) {
            $page['person'] = self::person($request);
        }

        $config = json_encode($page, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);

        return response()->view('plexus::dashboard', [
            'config' => $config,
            'published' => $assets->published(),
            'current' => $assets->current(),
            'entry' => $assets->entry(),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** A key for whose page this is, from the user's class and identifier, that names no one to whoever reads it. */
    private static function person(Request $request): string
    {
        $user = $request->user();
        $who = $user === null ? 'everyone' : $user::class.':'.$user->getAuthIdentifier();

        return substr(hash_hmac('sha256', $who, (string) config('app.key')), 0, 32);
    }

    /**
     * The way back the host names (`plexus.back`), or null: a label and an address. The address is a path of the
     * application, put under its own base, or a whole http or https address; anything else (a scheme a browser would
     * run, a path that leaves the host) names no way back.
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
