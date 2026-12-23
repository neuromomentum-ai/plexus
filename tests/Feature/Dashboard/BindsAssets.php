<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Dashboard\Assets;

/** Binds the dashboard's assets to temporary directories, removed after the test. */
trait BindsAssets
{
    private const MANIFEST = '{"src/main.ts":{"file":"assets/main-abc.js","css":["assets/main-abc.css"],"isEntry":true}}';

    private string $base;

    protected function bindAssets(?string $published): void
    {
        $this->base = sys_get_temp_dir().'/plexus-shell-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->base.'/built');
        File::ensureDirectoryExists($this->base.'/published');
        file_put_contents($this->base.'/built/manifest.json', self::MANIFEST);

        if ($published !== null) {
            file_put_contents($this->base.'/published/manifest.json', $published);
        }

        $this->app->instance(Assets::class, new Assets($this->base.'/built', $this->base.'/published'));
    }

    /**
     * The config the page carries in its data block.
     *
     * @return array<string, mixed>
     */
    protected function pageConfig(TestResponse $response): array
    {
        preg_match('#<script type="application/json" id="plexus-config">(.*?)</script>#s', $response->getContent(), $found);
        $this->assertArrayHasKey(1, $found, 'The page has no config block.');

        return json_decode($found[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The page's config without the person, which has its own tests.
     *
     * @return array<string, mixed>
     */
    protected function pageWithoutPerson(TestResponse $response): array
    {
        return array_diff_key($this->pageConfig($response), ['person' => true]);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            File::deleteDirectory($this->base);
        }

        parent::tearDown();
    }
}
