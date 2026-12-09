<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class PortableSkillsTest extends TestCase
{
    use RefreshDatabase;
    use WithoutSkillsMigration;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/plexus-portable-skills-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$this->base]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    private function portable(): Portable
    {
        return $this->app->make(Portable::class);
    }

    /** stops.json with its agent naming the skills given, and carrying the copies given (none: no key). */
    private function file(array $named = ['draft-message'], ?array $carried = null): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/stops.json'), true);
        $file['version']['graph']['nodes'][1]['config']['skills'] = $named;
        $file['version']['graph']['nodes'][1]['config']['max_steps'] = 3;
        if ($carried !== null) {
            $file['version']['skills'] = $carried;
        }

        return $file;
    }

    private function copy(string $instructions = 'Write it short.', array $tools = []): array
    {
        return ['description' => 'Drafts a message.', 'instructions' => $instructions, 'tools' => $tools];
    }

    private function problems(array $file): array
    {
        try {
            $this->portable()->import($file);
        } catch (InvalidGraph $error) {
            return $error->problems();
        }
        $this->fail('The import should have been refused.');
    }

    public function test_the_files_hash_takes_skills_in_only_when_there_is_one()
    {
        $graph = ['schema' => 1, 'nodes' => [], 'edges' => []];

        // By hand: with no skill, the hash is of the graph and the knowledge alone, and holds no key skills.
        $this->assertSame(hash('sha256', Canonical::json(['graph' => $graph, 'knowledge' => []])), Portable::hash($graph, [], null, null, []));
        $this->assertNotSame(Portable::hash($graph, []), Portable::hash($graph, [], null, null, ['draft-message' => $this->copy()]));
        $this->assertNotSame(
            Portable::hash($graph, [], null, null, ['draft-message' => $this->copy()]),
            Portable::hash($graph, [], null, null, ['draft-message' => $this->copy('Write it long.')]),
        );
    }

    public function test_a_carried_skill_is_stored_as_given_though_the_library_holds_another_text()
    {
        Skill::create(['name' => 'draft-message', 'description' => 'The library\'s.', 'instructions' => 'Another text.', 'tools' => []]);

        $version = $this->portable()->import($this->file(['draft-message'], ['draft-message' => $this->copy()]));

        $this->assertSameStored(['draft-message' => $this->copy()], $version->fresh()->skills);
    }

    public function test_a_skill_the_file_does_not_carry_is_taken_from_the_library_and_then_exported()
    {
        Skill::create(['name' => 'draft-message', 'description' => 'The library\'s.', 'instructions' => 'Its text.', 'tools' => []]);

        $version = $this->portable()->import($this->file(['draft-message']));
        $exported = $this->portable()->export($version);

        $copy = ['description' => 'The library\'s.', 'instructions' => 'Its text.', 'tools' => []];
        $this->assertSameStored(['draft-message' => $copy], $version->fresh()->skills);
        $this->assertSame(['draft-message' => $copy], $exported['version']['skills']);
    }

    public function test_a_skill_neither_carried_nor_in_the_library_refuses_the_import()
    {
        $this->assertSame(['answer: skill "draft-message" is not in the library.'], $this->problems($this->file(['draft-message'])));
        $this->assertSame(0, Flow::count());
    }

    public function test_some_carried_and_some_taken_are_held_together()
    {
        Skill::create(['name' => 'from-library', 'description' => 'Taken.', 'instructions' => 'Taken here.', 'tools' => []]);

        $version = $this->portable()->import($this->file(['from-library', 'carried'], ['carried' => $this->copy()]));

        $this->assertSameStored([
            'carried' => $this->copy(),
            'from-library' => ['description' => 'Taken.', 'instructions' => 'Taken here.', 'tools' => []],
        ], $version->fresh()->skills);
    }

    public function test_an_export_with_skills_carries_them_and_its_hash_verifies_on_import()
    {
        $this->app->make(Registry::class)->tool('send_message', fn () => null);
        $version = $this->portable()->import($this->file(['draft-message'], ['draft-message' => $this->copy('Write it short.', ['send_message'])]));

        $exported = json_decode(json_encode($this->portable()->export($version)), true);

        $this->assertSame(['draft-message' => $this->copy('Write it short.', ['send_message'])], $exported['version']['skills']);
        $this->assertSame(Portable::hash($version->graph, $version->knowledge, null, null, $version->skills), $exported['hash']);
        $this->assertTrue($version->is($this->portable()->import($exported)));

        $exported['version']['skills']['draft-message']['instructions'] = 'Tampered.';
        $this->assertSame(["The file's hash is not its content's."], $this->problems($exported));
    }

    public function test_an_export_without_skills_has_no_skills_key()
    {
        $version = $this->portable()->import(json_decode(file_get_contents(__DIR__.'/../fixtures/stops.json'), true));

        $this->assertArrayNotHasKey('skills', $this->portable()->export($version)['version']);
    }

    public function test_a_carried_skill_whose_tool_is_not_registered_refuses_the_import()
    {
        $this->assertSame(
            ['answer: skill "draft-message" brings the tool "send_message", which is not registered.'],
            $this->problems($this->file(['draft-message'], ['draft-message' => $this->copy('X.', ['send_message'])])),
        );
    }

    public function test_a_skill_that_brings_tools_with_two_turns_refuses_the_import_carried_or_taken()
    {
        $this->app->make(Registry::class)->tool('send_message', fn () => null);
        $turns = 'answer: skill "draft-message" brings tools, so the agent needs max_steps of at least 3: a turn to load it, a turn to call a tool and a turn to answer.';
        $carried = $this->file(['draft-message'], ['draft-message' => $this->copy('X.', ['send_message'])]);
        $carried['version']['graph']['nodes'][1]['config']['max_steps'] = 2;
        $this->assertSame([$turns], $this->problems($carried));

        Skill::create(['name' => 'draft-message', 'description' => 'Drafts.', 'instructions' => 'Draft.', 'tools' => ['send_message']]);
        $taken = $this->file(['draft-message']);
        $taken['version']['graph']['nodes'][1]['config']['max_steps'] = 2;
        $this->assertSame([$turns], $this->problems($taken));
    }

    public function test_a_skill_that_brings_tools_and_is_given_at_once_is_imported_with_two_turns_or_one()
    {
        $this->app->make(Registry::class)->tool('send_message', fn () => null);
        foreach ([1, 2] as $steps) {
            $file = $this->file(['draft-message'], ['draft-message' => $this->copy('X.', ['send_message'])]);
            $file['version']['graph']['nodes'][1]['config']['max_steps'] = $steps;
            $file['version']['graph']['nodes'][1]['config']['preload'] = ['draft-message'];

            $version = $this->portable()->import($file);

            $agent = collect($version->graph['nodes'])->firstWhere('id', 'answer');
            $this->assertSame(['draft-message'], $agent['config']['preload'], "max_steps {$steps}");
        }
    }

    public function test_skills_that_are_not_an_object_are_refused()
    {
        $this->assertSame(['version.skills must be an object'], $this->problems($this->file(['draft-message'], [$this->copy()])));
        $file = $this->file();
        $file['version']['skills'] = 'text';
        $this->assertSame(['version.skills must be an object'], $this->problems($file));
    }

    public function test_a_carried_copy_that_is_not_sound_is_refused_with_its_name()
    {
        $this->assertSame(
            ['skill "draft-message": a copy holds only description, instructions and tools, not author'],
            $this->problems($this->file(['draft-message'], ['draft-message' => $this->copy() + ['author' => 'me']])),
        );
        $this->assertSame(
            ['skill "draft-message": instructions must be a non-empty string', 'skill "draft-message": tools must be a list of tool names'],
            $this->problems($this->file(['draft-message'], ['draft-message' => ['description' => 'Drafts.', 'tools' => 'send']])),
        );
        $this->assertSame(
            ['skill "draft-message": a copy must be an object of description, instructions and tools'],
            $this->problems($this->file(['draft-message'], ['draft-message' => 'Write it short.'])),
        );
        $this->assertSame(
            ['skill "Draft_Message": name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'],
            $this->problems($this->file(['Draft_Message'], ['Draft_Message' => $this->copy()])),
        );
        $this->assertSame(0, Version::count());
    }

    public function test_a_carried_copy_over_256_kib_is_taken_and_its_export_imports_again()
    {
        // The 256 KiB limit is the library's: a copy carried by a file is not measured.
        $large = $this->copy(str_repeat('a', 256 * 1024 + 1));

        $version = $this->portable()->import($this->file(['draft-message'], ['draft-message' => $large]));
        $exported = json_decode(json_encode($this->portable()->export($version)), true);

        $this->assertSameStored(['draft-message' => $large], $version->fresh()->skills);
        $this->assertTrue($version->is($this->portable()->import($exported)));
    }

    public function test_a_carried_skill_named_by_digits_only_is_refused()
    {
        $this->assertSame(
            ['skill "12": name must not be digits only'],
            $this->problems($this->file(['12'], ['12' => $this->copy()])),
        );
    }

    public function test_a_version_holding_a_skill_named_by_digits_in_words_round_trips()
    {
        $graph = Graph::fromArray($this->file(['1-2'])['version']['graph'], $this->app->make(Registry::class));
        $version = Version::draft(Flow::create(['slug' => 'support', 'name' => 'Support']), $graph, [], null, null, ['1-2' => $this->copy()]);

        $exported = json_decode(json_encode($this->portable()->export($version)), true);

        $this->assertSame(['1-2' => $this->copy()], $exported['version']['skills']);
        $this->assertTrue($version->is($this->portable()->import($exported)));
    }

    public function test_skills_null_are_read_as_none()
    {
        Skill::create(['name' => 'draft-message', 'description' => 'The library\'s.', 'instructions' => 'Its text.', 'tools' => []]);
        $file = $this->file(['draft-message']);
        $file['version']['skills'] = null;

        $version = $this->portable()->import($file);

        $this->assertSameStored(['draft-message' => ['description' => 'The library\'s.', 'instructions' => 'Its text.', 'tools' => []]], $version->fresh()->skills);
        $plain = json_decode(file_get_contents(__DIR__.'/../fixtures/stops.json'), true);
        $plain['version']['skills'] = null;
        $this->assertNull($this->portable()->import($plain)->fresh()->skills);
    }

    public function test_a_skill_not_carried_that_the_library_holds_with_a_problem_refuses_the_import()
    {
        Skill::create(['name' => 'draft-message', 'description' => str_repeat('a', 1025), 'instructions' => 'Broken.', 'tools' => []]);

        $this->assertSame(['answer: skill "draft-message" is not in the library.'], $this->problems($this->file(['draft-message'])));
        $this->assertSame(0, Flow::count());
    }

    public function test_a_carried_skill_no_agent_names_is_refused()
    {
        $this->assertSame(
            ['skill "spare" is carried and no agent names it.'],
            $this->problems($this->file(['draft-message'], ['draft-message' => $this->copy(), 'spare' => $this->copy()])),
        );
    }

    public function test_a_file_naming_no_skill_imports_without_the_skills_table()
    {
        $saved = $this->withoutSkillsTable(
            fn () => $this->portable()->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true))->fresh()->skills,
        );

        $this->assertNull($saved);
    }
}
