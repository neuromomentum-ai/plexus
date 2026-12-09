<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Support\Facades\File;
use NeuroMomentum\Plexus\Dashboard\Assets;
use NeuroMomentum\Plexus\Tests\TestCase;
use RuntimeException;

class AssetsTest extends TestCase
{
    private const MANIFEST = '{"src/main.ts":{"file":"assets/main-abc.js","css":["assets/main-abc.css"],"isEntry":true}}';

    private string $built;

    private string $published;

    protected function setUp(): void
    {
        parent::setUp();
        $base = sys_get_temp_dir().'/plexus-assets-'.bin2hex(random_bytes(4));
        $this->built = $base.'/built';
        $this->published = $base.'/published';
        File::ensureDirectoryExists($this->built);
        File::ensureDirectoryExists($this->published);
        file_put_contents($this->built.'/manifest.json', self::MANIFEST);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->built));
        parent::tearDown();
    }

    public function test_nothing_published_is_not_published_nor_current(): void
    {
        $assets = new Assets($this->built, $this->published);

        $this->assertFalse($assets->published());
        $this->assertFalse($assets->current());
        $this->assertSame(['js' => '', 'css' => []], $assets->entry());
    }

    public function test_publishing_copies_the_built_files_and_removes_stale_ones(): void
    {
        File::ensureDirectoryExists($this->built.'/assets');
        file_put_contents($this->built.'/assets/main-abc.js', 'new');
        File::ensureDirectoryExists($this->published.'/assets');
        file_put_contents($this->published.'/assets/old.js', 'old');
        $assets = new Assets($this->built, $this->published);

        $assets->publish();

        $this->assertFileDoesNotExist($this->published.'/assets/old.js');
        $this->assertSame('new', file_get_contents($this->published.'/assets/main-abc.js'));
        $this->assertTrue($assets->current());
    }

    public function test_publishing_creates_the_published_directory_when_it_does_not_exist(): void
    {
        File::deleteDirectory($this->published);
        $assets = new Assets($this->built, $this->published);

        $assets->publish();

        $this->assertTrue($assets->current());
    }

    public function test_the_same_manifest_published_is_current(): void
    {
        file_put_contents($this->published.'/manifest.json', self::MANIFEST);
        $assets = new Assets($this->built, $this->published);

        $this->assertTrue($assets->published());
        $this->assertTrue($assets->current());
        $this->assertSame(['js' => 'assets/main-abc.js', 'css' => ['assets/main-abc.css']], $assets->entry());
    }

    public function test_a_different_manifest_is_published_but_not_current_and_its_entry_is_read(): void
    {
        file_put_contents($this->published.'/manifest.json', '{"src/main.ts":{"file":"assets/main-old.js","css":["assets/main-old.css"],"isEntry":true}}');
        $assets = new Assets($this->built, $this->published);

        $this->assertTrue($assets->published());
        $this->assertFalse($assets->current());
        $this->assertSame(['js' => 'assets/main-old.js', 'css' => ['assets/main-old.css']], $assets->entry());
    }

    public function test_a_manifest_that_is_not_json_is_not_published(): void
    {
        file_put_contents($this->published.'/manifest.json', 'not json');
        $assets = new Assets($this->built, $this->published);

        $this->assertFalse($assets->published());
        $this->assertFalse($assets->current());
        $this->assertSame(['js' => '', 'css' => []], $assets->entry());
    }

    public function test_a_manifest_without_the_entry_is_not_published(): void
    {
        file_put_contents($this->published.'/manifest.json', '{"other.ts":{"file":"assets/other.js"}}');
        $assets = new Assets($this->built, $this->published);

        $this->assertFalse($assets->published());
        $this->assertFalse($assets->current());
        $this->assertSame(['js' => '', 'css' => []], $assets->entry());
    }

    public function test_publishing_over_a_link_to_the_built_files_deletes_nothing(): void
    {
        File::ensureDirectoryExists($this->built.'/assets');
        file_put_contents($this->built.'/assets/main-abc.js', 'new');
        File::deleteDirectory($this->published);
        symlink($this->built, $this->published);
        $assets = new Assets($this->built, $this->published);

        $assets->publish();

        $this->assertFileExists($this->built.'/manifest.json');
        $this->assertSame('new', file_get_contents($this->built.'/assets/main-abc.js'));
        $this->assertTrue($assets->current());
    }

    public function test_publishing_refuses_a_link_to_another_directory_and_touches_nothing_behind_it(): void
    {
        $elsewhere = dirname($this->built).'/elsewhere';
        File::ensureDirectoryExists($elsewhere);
        file_put_contents($elsewhere.'/keep.txt', 'keep');
        File::deleteDirectory($this->published);
        symlink($elsewhere, $this->published);
        $assets = new Assets($this->built, $this->published);

        try {
            $assets->publish();
            $this->fail('Publishing through a link to another directory must be refused.');
        } catch (RuntimeException $e) {
            $this->assertSame('public/vendor/plexus is a link to another directory: remove it and run php artisan plexus:install again.', $e->getMessage());
        }

        $this->assertSame('keep', file_get_contents($elsewhere.'/keep.txt'));
        $this->assertSame([], array_values(array_diff(scandir($elsewhere), ['.', '..', 'keep.txt'])));
    }

    public function test_publishing_refuses_a_broken_link(): void
    {
        File::deleteDirectory($this->published);
        symlink(dirname($this->built).'/missing', $this->published);
        $assets = new Assets($this->built, $this->published);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('public/vendor/plexus is a link to another directory: remove it and run php artisan plexus:install again.');

        $assets->publish();
    }
}
