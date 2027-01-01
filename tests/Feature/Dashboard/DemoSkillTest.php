<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/**
 * The demo's skills, which the browser tests of ticking a skill on an agent and of reading the library stand on: the
 * file `draft-message`, its tool registered; and, once seeded, each kind the library lists and the versions that hold them.
 */
class DemoSkillTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(DemoServiceProvider::class);
    }

    public function test_the_demo_has_one_skill_from_files_that_brings_a_registered_tool(): void
    {
        $skill = (new Library)->find('draft-message');

        $this->assertNotNull($skill);
        $this->assertSame('files', $skill->origin);
        $this->assertSame(['send_message'], $skill->tools);
        $this->assertTrue($this->app->make(Registry::class)->hasTool('send_message'));
    }

    public function test_the_registry_offers_it(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        $this->getJson('/plexus/api/registry')->assertOk()
            ->assertJsonPath('skills.0.name', 'draft-message')
            ->assertJsonPath('skills.0.tools', ['send_message'])
            ->assertJsonCount(1, 'skills');
    }

    public function test_the_seeded_library_lists_each_kind(): void
    {
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        $listed = collect($this->getJson('/plexus/api/skills')->assertOk()->json('skills'))
            ->map(fn (array $skill) => [$skill['name'], $skill['origin'], $skill['hidden'], $skill['problem'], $skill['tools'], $skill['author'], $skill['saved_at']])
            ->all();

        $this->assertSame([
            ['draft-message', 'files', false, null, ['send_message'], null, null],
            ['draft-message', 'database', true, null, [], 'ada@example.com', '2026-12-02T14:20:00+00:00'],
            ['office-hours', 'database', false, null, ['send_message'], 'ada@example.com', '2026-12-02T14:20:00+00:00'],
            ['price-list', 'files', false, 'description must be a non-empty string', [], null, null],
        ], $listed);

        $this->getJson('/plexus/api/skills/draft-message')->assertOk()
            ->assertJsonPath('skill.held', ['versions' => 2, 'flows' => 1, 'flow' => 'Held skills', 'older' => 1])
            ->assertJsonPath('skill.versions.0.number', 2)
            ->assertJsonPath('skill.versions.0.same', true)
            ->assertJsonPath('skill.versions.1.number', 1)
            ->assertJsonPath('skill.versions.1.state', 'active')
            ->assertJsonPath('skill.versions.1.same', false);
    }

    public function test_the_versions_of_held_skills_hold_an_older_text_and_a_copy_the_library_lacks(): void
    {
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        $versions = collect($this->getJson('/plexus/api/flows/held-skills/versions')->assertOk()->json('versions'))->keyBy('number');

        $this->assertSame([['name' => 'draft-message', 'tools' => ['send_message'], 'library' => 'changed']], $versions[1]['held_skills']);
        $this->assertSame('active', $versions[1]['state']);
        // Active as the engine allows it: by an evaluation it passed, played with the demo's caller.
        $this->assertSame('passed', $versions[1]['evaluation']['status']);
        $this->assertNotNull(Version::findOrFail($versions[1]['id'])->passed_at);
        $this->assertNull($versions[2]['evaluation']);
        $this->assertSame([
            ['name' => 'draft-message', 'tools' => ['send_message'], 'library' => 'same'],
            ['name' => 'old-pricing', 'tools' => [], 'library' => 'missing'],
        ], $versions[2]['held_skills']);
        $this->assertSame(DemoSeeder::OLDER_DRAFT, Version::findOrFail($versions[1]['id'])->skills['draft-message']['instructions']);
    }

    // Fails without: the demo's one draft's run, so that Runs shows no run of the kind `draft` from the editor.
    public function test_the_draft_of_held_skills_has_one_run_from_the_editor(): void
    {
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        [$run] = $this->getJson('/plexus/api/runs?triggered_by=draft')->assertOk()->assertJsonCount(1, 'runs')->json('runs');

        $this->assertSame(['held-skills', 'done'], [$run['flow']['slug'], $run['status']]);
        $this->getJson("/plexus/api/runs/{$run['id']}")->assertOk()
            ->assertJsonPath('run.version.number', 2)
            ->assertJsonPath('run.caller', 'editor:ada@example.com');
    }
}
