<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Tests\Support\WithoutCopiesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\VersionCopies;

/** plexus:copies writes the table of copies again from the versions as stored, and says how many it wrote. */
class CopiesCommandTest extends TestCase
{
    use RefreshDatabase;
    use WithoutCopiesMigration;

    /** Versions written by query, as code older than the table writes them, each holding one skill. */
    private function holding(int $count): void
    {
        $flow = DB::table('plexus_flows')->insertGetId(['slug' => 'support', 'name' => 'Support', 'created_at' => '2026-12-09 10:00:00', 'updated_at' => '2026-12-09 10:00:00']);
        for ($n = 1; $n <= $count; $n++) {
            DB::table('plexus_versions')->insert([
                'flow_id' => $flow, 'number' => $n, 'graph' => '{"nodes":[],"edges":[]}', 'layout' => '{}', 'knowledge' => '[]',
                'host' => '{}', 'hash' => hash('sha256', (string) $n), 'state' => 'draft',
                'skills' => json_encode(['draft-message' => ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => []]]),
                'created_at' => '2026-12-09 10:00:00', 'updated_at' => '2026-12-09 10:00:00',
            ]);
        }
    }

    // Fails without: the command Copies, registered in PlexusServiceProvider
    public function test_the_command_writes_the_copies_again_and_says_how_many()
    {
        $this->holding(2);

        $this->artisan('plexus:copies')->expectsOutput('The copies of 2 versions are written again.')->assertExitCode(0);
        $this->assertSame(2, DB::table(VersionCopies::TABLE)->count());

        DB::table('plexus_versions')->where('number', 2)->update(['skills' => null]);
        $this->artisan('plexus:copies')->expectsOutput('The copies of 1 version are written again.')->assertExitCode(0);
        $this->assertSame(1, DB::table(VersionCopies::TABLE)->count());
    }

    // Fails without: the command Copies, registered in PlexusServiceProvider
    public function test_with_no_copy_it_says_so()
    {
        $this->artisan('plexus:copies')->expectsOutput('No version holds a copy.')->assertExitCode(0);
    }

    // Fails without: the command Copies, registered in PlexusServiceProvider
    public function test_before_the_migration_it_says_to_run_them_and_fails()
    {
        $this->withoutCopiesMigration(function () {
            $this->artisan('plexus:copies')->expectsOutput('The table plexus_version_copies is not there yet: run the migrations.')->assertExitCode(1);
        });
    }
}
