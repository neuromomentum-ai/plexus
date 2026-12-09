<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use NeuroMomentum\Plexus\Dashboard\Assets;
use NeuroMomentum\Plexus\PlexusServiceProvider;
use NeuroMomentum\Plexus\Tests\TestCase;

class InstallTest extends TestCase
{
    use BindsAssets {
        tearDown as private unbindAssets;
    }

    protected function setUp(): void
    {
        parent::setUp();
        File::delete(config_path('plexus.php'));
    }

    protected function tearDown(): void
    {
        File::delete(config_path('plexus.php'));
        $this->unbindAssets();
    }

    public function test_install_copies_the_built_files_into_the_hosts_public_directory(): void
    {
        $this->bindAssets(null);
        File::ensureDirectoryExists($this->base.'/built/assets');
        file_put_contents($this->base.'/built/assets/main-abc.js', 'console.log(1)');

        $this->artisan('plexus:install')
            ->expectsOutput("The dashboard's files are published to public/vendor/plexus.")
            ->assertExitCode(0);

        $this->assertFileExists($this->base.'/published/manifest.json');
        $this->assertSame('console.log(1)', file_get_contents($this->base.'/published/assets/main-abc.js'));
        $this->assertTrue(app(Assets::class)->current());
    }

    public function test_install_replaces_files_older_than_the_package(): void
    {
        $this->bindAssets('{"src/main.ts":{"file":"assets/main-old.js","isEntry":true}}');
        $this->assertFalse(app(Assets::class)->current());

        $this->artisan('plexus:install')->assertExitCode(0);

        $this->assertTrue(app(Assets::class)->current());
    }

    public function test_install_writes_the_config_file_once_and_never_over_the_hosts_own(): void
    {
        $this->bindAssets(null);

        $this->artisan('plexus:install')
            ->expectsOutput('The config file is at config/plexus.php.')
            ->assertExitCode(0);
        $this->assertFileExists(config_path('plexus.php'));

        file_put_contents(config_path('plexus.php'), '<?php // the host\'s own');
        $this->artisan('plexus:install')
            ->doesntExpectOutput('The config file is at config/plexus.php.')
            ->assertExitCode(0);

        $this->assertSame('<?php // the host\'s own', file_get_contents(config_path('plexus.php')));
    }

    public function test_install_says_so_and_fails_when_the_package_has_no_built_files(): void
    {
        $this->bindAssets(null);
        File::delete($this->base.'/built/manifest.json');

        $this->artisan('plexus:install')
            ->expectsOutput('The package has no built dashboard files to publish.')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->base.'/published/manifest.json');
    }

    public function test_install_leaves_a_link_to_the_built_files_alone(): void
    {
        $this->bindAssets(null);
        File::deleteDirectory($this->base.'/published');
        symlink($this->base.'/built', $this->base.'/published');

        $this->artisan('plexus:install')
            ->expectsOutput("The dashboard's files are already the package's own: public/vendor/plexus points at them.")
            ->assertExitCode(0);

        $this->assertFileExists($this->base.'/built/manifest.json');
    }

    public function test_install_says_the_config_was_written_even_when_the_files_are_the_packages_own(): void
    {
        $this->bindAssets(null);
        File::deleteDirectory($this->base.'/published');
        symlink($this->base.'/built', $this->base.'/published');

        $this->artisan('plexus:install')
            ->expectsOutputToContain("already the package's own")
            ->expectsOutput('The config file is at config/plexus.php.')
            ->assertExitCode(0);

        $this->assertFileExists(config_path('plexus.php'));
    }

    public function test_install_fails_with_a_sentence_on_a_link_to_another_directory(): void
    {
        $this->bindAssets(null);
        File::ensureDirectoryExists($this->base.'/elsewhere');
        File::deleteDirectory($this->base.'/published');
        symlink($this->base.'/elsewhere', $this->base.'/published');

        $this->artisan('plexus:install')
            ->expectsOutput('public/vendor/plexus is a link to another directory: remove it and run php artisan plexus:install again.')
            ->assertExitCode(1);
    }

    public function test_the_views_tag_publishes_the_digest_mail_and_not_the_dashboards_page(): void
    {
        $paths = ServiceProvider::pathsToPublish(PlexusServiceProvider::class, 'plexus-views');

        $this->assertCount(1, $paths);
        $this->assertStringEndsWith('views/vendor/plexus/digest.blade.php', array_values($paths)[0]);
        $this->assertStringEndsWith('digest.blade.php', array_key_first($paths));
    }
}
