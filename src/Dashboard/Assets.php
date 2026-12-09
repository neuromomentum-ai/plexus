<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Where the dashboard's front-end files are: built inside the package, published into the host's public
 * directory. The two manifests tell whether the host has them and whether they are the package's own.
 */
class Assets
{
    public function __construct(
        private readonly string $built,
        private readonly string $published,
    ) {}

    /** Whether the package ships built files: a package installed from source does not. */
    public function built(): bool
    {
        return is_file($this->built.'/manifest.json');
    }

    /** Published: a manifest the page can use, one that names a file for the entry; any other is as good as none. */
    public function published(): bool
    {
        return $this->entry()['js'] !== '';
    }

    /** Whether the published directory is the built one itself (a link to it), which a publish must not touch. */
    public function linked(): bool
    {
        $published = realpath($this->published);

        return $published !== false && $published === realpath($this->built);
    }

    /** Published, and the very manifest the package ships: a published copy of an older build differs. */
    public function current(): bool
    {
        return $this->published()
            && is_file($this->built.'/manifest.json')
            && file_get_contents($this->published.'/manifest.json') === file_get_contents($this->built.'/manifest.json');
    }

    /**
     * Makes the published directory a copy of the built one, so a file the built one no longer holds is gone.
     * The manifest goes first and comes back last: until then the directory is not published, never half current.
     */
    public function publish(): void
    {
        if ($this->linked()) {
            return;
        }

        // A link elsewhere (or broken) would have the copy written, and the old files deleted, behind it.
        if (is_link($this->published)) {
            throw new RuntimeException('public/vendor/plexus is a link to another directory: remove it and run php artisan plexus:install again.');
        }

        File::delete($this->published.'/manifest.json');
        File::deleteDirectory($this->published, preserve: true);
        File::ensureDirectoryExists($this->published);

        foreach (File::allFiles($this->built, true) as $file) {
            if ($file->getRelativePathname() === 'manifest.json') {
                continue;
            }

            File::ensureDirectoryExists(dirname($this->published.'/'.$file->getRelativePathname()));
            File::copy($file->getPathname(), $this->published.'/'.$file->getRelativePathname());
        }

        File::copy($this->built.'/manifest.json', $this->published.'/manifest.json');
    }

    /**
     * The entry's files, named relative to the published directory.
     *
     * @return array{js: string, css: list<string>}
     */
    public function entry(): array
    {
        $none = ['js' => '', 'css' => []];
        $file = $this->published.'/manifest.json';

        if (! is_file($file) || ! is_readable($file)) {
            return $none;
        }

        $entry = json_decode((string) file_get_contents($file), true);
        $entry = is_array($entry) ? ($entry['src/main.ts'] ?? null) : null;

        if (! is_array($entry) || ! is_string($entry['file'] ?? null) || $entry['file'] === '') {
            return $none;
        }

        $css = $entry['css'] ?? [];
        $css = is_array($css) && array_is_list($css) && array_filter($css, 'is_string') === $css ? $css : [];

        return ['js' => $entry['file'], 'css' => $css];
    }
}
