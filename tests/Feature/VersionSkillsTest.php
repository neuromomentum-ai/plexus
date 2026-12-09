<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use NeuroMomentum\Plexus\Exceptions\ImmutableVersion;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class VersionSkillsTest extends TestCase
{
    use RefreshDatabase;
    use WithoutSkillsMigration;

    private Registry $registry;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        $this->registry->version('engine', '0.1.0');
        $this->base = sys_get_temp_dir().'/plexus-version-skills-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$this->base]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    private function flow(): Flow
    {
        return Flow::create(['slug' => 'support', 'name' => 'Support']);
    }

    /** @param  array<string, mixed>  $agents  each agent's id and the value of its skills key */
    private function nodes(array $agents): array
    {
        $nodes = [['id' => 'start', 'type' => 'trigger.manual']];
        foreach ($agents as $id => $skills) {
            $nodes[] = ['id' => $id, 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'max_steps' => 3, 'skills' => $skills]];
        }

        return $nodes;
    }

    private function graph(array $agents): Graph
    {
        $nodes = $this->nodes($agents);
        $edges = [];
        $previous = 'start';
        foreach (array_keys($agents) as $id) {
            $edges[] = ['from' => $previous, 'port' => 'out', 'to' => $id];
            $previous = $id;
        }

        return Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $this->registry);
    }

    private function copy(string $instructions = 'Write it short.', array $tools = []): array
    {
        return ['description' => 'Drafts a message.', 'instructions' => $instructions, 'tools' => $tools];
    }

    private function problems(callable $call): array
    {
        try {
            $call();
        } catch (InvalidGraph $error) {
            return $error->problems();
        }
        $this->fail('It should have been refused.');
    }

    public function test_a_version_hashes_otherwise_when_its_copys_text_or_tools_change()
    {
        $flow = $this->flow();
        $graph = $this->graph(['agent' => ['draft-message']]);

        $with = Version::draft($flow, $graph, [], null, null, ['draft-message' => $this->copy()]);
        $text = Version::draft($flow, $graph, [], null, null, ['draft-message' => $this->copy('Write it long.')]);
        $this->registry->tool('send_message', fn () => null);
        $tools = Version::draft($flow, $graph, [], null, null, ['draft-message' => $this->copy('Write it short.', ['send_message'])]);

        $hashes = [$with->hash, $text->hash, $tools->hash];
        $this->assertSame($hashes, array_unique($hashes));
        $this->assertSame(3, $flow->versions()->count());
    }

    public function test_the_hash_is_the_same_whatever_the_order_of_names_and_of_a_copys_keys_and_another_when_its_tools_are_reordered()
    {
        $flow = $this->flow();
        $graph = $this->graph(['agent' => ['alpha', 'zeta']]);
        $this->registry->tool('look_up', fn () => null);
        $this->registry->tool('send_message', fn () => null);

        $first = Version::draft($flow, $graph, [], null, null, [
            'alpha' => ['description' => 'First.', 'instructions' => 'A.', 'tools' => ['look_up', 'send_message']],
            'zeta' => ['description' => 'Last.', 'instructions' => 'Z.', 'tools' => []],
        ]);
        $reordered = Version::draft($flow, $graph, [], null, null, [
            'zeta' => ['tools' => [], 'instructions' => 'Z.', 'description' => 'Last.'],
            'alpha' => ['tools' => ['look_up', 'send_message'], 'description' => 'First.', 'instructions' => 'A.'],
        ]);
        // A copy's tools are a list and keep their order, as a node's own tools do: another order is another version.
        $tools = Version::draft($flow, $graph, [], null, null, [
            'alpha' => ['description' => 'First.', 'instructions' => 'A.', 'tools' => ['send_message', 'look_up']],
            'zeta' => ['description' => 'Last.', 'instructions' => 'Z.', 'tools' => []],
        ]);

        $this->assertTrue($first->is($reordered));
        $this->assertSame($first->hash, $reordered->hash);
        $this->assertNotSame($first->hash, $tools->hash);
        $this->assertSame(2, $flow->versions()->count());
    }

    public function test_the_hash_takes_skills_in_only_when_there_is_one()
    {
        $flow = $this->flow();
        $graph = $this->graph(['agent' => ['draft-message']]);
        $skills = ['draft-message' => $this->copy()];

        $version = Version::draft($flow, $graph, [], null, null, $skills);
        $plain = Version::draft($flow, $this->graph(['agent' => []]));

        $this->assertSame(hash('sha256', Canonical::json([
            'graph' => $graph->toArray(), 'knowledge' => [], 'host' => ['engine' => '0.1.0', 'node:agent' => '2'], 'skills' => $skills,
        ])), $version->hash);
        $this->assertSame(hash('sha256', Canonical::json([
            'graph' => $this->graph(['agent' => []])->toArray(), 'knowledge' => [], 'host' => ['engine' => '0.1.0', 'node:agent' => '2'],
        ])), $plain->hash);
    }

    public function test_skills_are_null_for_none_and_the_sorted_map_for_some()
    {
        $flow = $this->flow();
        $none = Version::draft($flow, $this->graph(['agent' => []]));
        $some = Version::draft($flow, $this->graph(['agent' => ['zeta', 'alpha']]), [], null, null, [
            'zeta' => ['tools' => [], 'instructions' => 'Z.', 'description' => 'Last.'],
            'alpha' => ['tools' => [], 'instructions' => 'A.', 'description' => 'First.'],
        ]);

        $this->assertNull($none->fresh()->skills);
        $this->assertNull(DB::table('plexus_versions')->where('id', $none->id)->value('skills'));
        $this->assertSameStored([
            'alpha' => ['description' => 'First.', 'instructions' => 'A.', 'tools' => []],
            'zeta' => ['description' => 'Last.', 'instructions' => 'Z.', 'tools' => []],
        ], $some->fresh()->skills);
        // Sorted by name when stored; a server whose JSON type sorts keys by length first keeps no such order.
        $this->assertSame($this->storedKeyOrderIsKept() ? ['alpha', 'zeta'] : ['zeta', 'alpha'], array_keys($some->fresh()->skills));
    }

    public function test_without_the_column_of_skills_a_graph_holding_none_is_still_saved()
    {
        // A host that has updated and not yet migrated: a version holding no skill writes no skills at all.
        $flow = $this->flow();

        $version = $this->withoutSkillsMigration(fn () => Version::draft($flow, $this->graph(['agent' => []]))->fresh());

        $this->assertSame(1, $version->number);
        $this->assertNull($version->skills);
    }

    public function test_the_host_holds_a_tool_only_a_skill_brings_and_a_bump_of_it_is_a_changed_component()
    {
        $this->registry->tool('send_message', fn () => null, '1.0.0');
        $this->registry->tool('unused', fn () => null, '1.0.0');
        $version = Version::draft($this->flow(), $this->graph(['agent' => ['draft-message']]), [], null, null, [
            'draft-message' => $this->copy('Write it short.', ['send_message']),
        ]);

        $this->assertSame(['engine' => '0.1.0', 'node:agent' => '2', 'tool:send_message' => '1.0.0'], $version->host);
        $this->assertFalse($version->fresh()->componentsChanged());

        $this->registry->version('tool:send_message', '1.1.0');
        $this->assertTrue($version->fresh()->componentsChanged());
    }

    public function test_a_draft_whose_names_and_copies_disagree_is_refused()
    {
        $flow = $this->flow();

        $this->assertSame(
            ['first: skill "draft-message" is not held by this version.', 'second: skill "draft-message" is not held by this version.'],
            $this->problems(fn () => Version::draft($flow, $this->graph(['first' => ['draft-message'], 'second' => ['draft-message']]))),
        );
        $this->assertSame(
            ['skill "spare" is held by this version and no agent names it.'],
            $this->problems(fn () => Version::draft($flow, $this->graph(['agent' => []]), [], null, null, ['spare' => $this->copy()])),
        );
        $this->assertSame(0, Version::count());
    }

    public function test_a_draft_with_a_copy_that_is_not_sound_is_refused()
    {
        $flow = $this->flow();
        $graph = $this->graph(['agent' => ['draft-message']]);

        $this->assertSame(
            ['skill "draft-message": a copy holds only description, instructions and tools, not author'],
            $this->problems(fn () => Version::draft($flow, $graph, [], null, null, ['draft-message' => $this->copy() + ['author' => 'me']])),
        );
        $this->assertSame(
            ['skill "draft-message": description must be a non-empty string', 'skill "draft-message": tools must be a list of tool names'],
            $this->problems(fn () => Version::draft($flow, $graph, [], null, null, ['draft-message' => ['instructions' => 'X.']])),
        );
        $this->assertSame(
            ['skill "draft-message": a copy must be an object of description, instructions and tools'],
            $this->problems(fn () => Version::draft($flow, $graph, [], null, null, ['draft-message' => 'text'])),
        );
        $this->assertSame(0, Version::count());
    }

    public function test_a_draft_holding_a_skill_whose_tool_is_not_registered_is_refused()
    {
        $graph = $this->graph(['first' => ['draft-message'], 'second' => ['draft-message']]);

        $this->assertSame(
            ['first: skill "draft-message" brings the tool "send_message", which is not registered.', 'second: skill "draft-message" brings the tool "send_message", which is not registered.'],
            $this->problems(fn () => Version::draft($this->flow(), $graph, [], null, null, ['draft-message' => $this->copy('X.', ['send_message'])])),
        );
    }

    public function test_a_version_whose_held_skill_brings_a_tool_no_longer_registered_cannot_be_read_as_a_graph_here()
    {
        $this->registry->tool('send_message', fn () => null);
        $graph = $this->graph(['agent' => ['draft-message']]);
        $version = Version::draft($this->flow(), $graph, [], null, null, ['draft-message' => $this->copy('X.', ['send_message'])]);
        $plain = Version::draft($version->flow, $this->graph(['agent' => []]));
        $this->assertEquals($graph, $version->fresh()->graph($this->registry));

        // Another application, where the tool is not registered.
        $this->app->forgetInstance(Registry::class);
        $elsewhere = $this->app->make(Registry::class);
        $elsewhere->version('engine', '0.1.0');

        $this->assertSame(
            ['agent: skill "draft-message" brings the tool "send_message", which is not registered.'],
            $this->problems(fn () => $version->fresh()->graph($elsewhere)),
        );
        $this->assertEquals($this->graph(['agent' => []]), $plain->fresh()->graph($elsewhere));
    }

    public function test_a_graph_naming_no_skill_is_read_without_its_stored_skills_being_consulted()
    {
        $version = Version::draft($this->flow(), $this->graph(['agent' => []]));
        // Written by query, past the frozen guard: an odd column no agent names anything of.
        DB::table('plexus_versions')->where('id', $version->id)->update(['skills' => json_encode(['x' => ['tools' => ['gone']], 'y' => 'odd'])]);
        $watched = new class extends Version
        {
            public function getAttribute($key)
            {
                if ($key === 'skills') {
                    throw new \LogicException('The stored skills were read.');
                }

                return parent::getAttribute($key);
            }
        };
        $watched->setRawAttributes((array) DB::table('plexus_versions')->where('id', $version->id)->first(), true);

        $this->assertEquals($this->graph(['agent' => []]), $watched->graph($this->registry));
    }

    public function test_the_skills_are_frozen()
    {
        $version = Version::draft($this->flow(), $this->graph(['agent' => ['draft-message']]), [], null, null, ['draft-message' => $this->copy()]);

        $this->expectException(ImmutableVersion::class);
        $version->fresh()->update(['skills' => ['draft-message' => $this->copy('Changed.')]]);
    }

    public function test_the_names_the_agents_list_are_each_once_and_sorted()
    {
        $nodes = [
            ...$this->nodes(['one' => ['b', 'a'], 'two' => ['a', 'c'], 'three' => 'a', 'four' => ['d', 5], 'five' => null]),
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'x', 'skills' => ['e']]],
            'not a node',
            ['id' => 'six', 'type' => 'agent', 'config' => 'not a config'],
            ['id' => 'seven', 'type' => 'agent', 'config' => ['skills' => ['x' => 'f']]],
        ];

        $this->assertSame(['a', 'b', 'c'], Version::skillsNamed($nodes));
        $this->assertSame([], Version::skillsNamed([]));
    }

    public function test_copies_are_the_librarys_then_the_saved_versions_then_a_problem()
    {
        Skill::create(['name' => 'in-library', 'description' => 'Now.', 'instructions' => 'The library\'s text.', 'tools' => []]);
        $from = new Version(['skills' => [
            'in-library' => $this->copy('The version\'s text.'),
            'only-saved' => $this->copy('Kept from the version.'),
        ]]);
        $nodes = $this->nodes(['first' => ['in-library', 'only-saved', 'nowhere'], 'second' => ['nowhere']]);

        $found = Version::copiesFor($nodes, new Library, $from);

        $this->assertSame([
            'in-library' => ['description' => 'Now.', 'instructions' => 'The library\'s text.', 'tools' => []],
            'only-saved' => $this->copy('Kept from the version.'),
        ], $found['skills']);
        $this->assertSame([
            'first' => ['skill "nowhere" is not in the library.'],
            'second' => ['skill "nowhere" is not in the library.'],
        ], $found['problems']);

        $without = Version::copiesFor($nodes, new Library);
        $this->assertSame(['in-library'], array_keys($without['skills']));
        $this->assertSame([
            'first' => ['skill "only-saved" is not in the library.', 'skill "nowhere" is not in the library.'],
            'second' => ['skill "nowhere" is not in the library.'],
        ], $without['problems']);
    }

    public function test_a_skill_the_library_holds_with_a_problem_is_taken_from_the_saved_version_or_is_not_in_the_library()
    {
        Skill::create(['name' => 'draft-message', 'description' => str_repeat('a', 1025), 'instructions' => 'Broken now.', 'tools' => []]);
        $from = new Version(['skills' => ['draft-message' => $this->copy('Kept from the version.')]]);
        $nodes = $this->nodes(['agent' => ['draft-message']]);

        $this->assertSame(
            ['skills' => ['draft-message' => $this->copy('Kept from the version.')], 'problems' => []],
            Version::copiesFor($nodes, new Library, $from),
        );
        $this->assertSame(
            ['skills' => [], 'problems' => ['agent' => ['skill "draft-message" is not in the library.']]],
            Version::copiesFor($nodes, new Library),
        );
    }

    public function test_a_copy_over_256_kib_the_saved_version_holds_is_kept_when_the_library_does_not_give_the_skill()
    {
        // The 256 KiB limit is the library's: a copy a version holds is not measured, as before the limit.
        $large = $this->copy(str_repeat('a', 256 * 1024 + 1));
        $flow = $this->flow();
        $graph = $this->graph(['agent' => ['draft-message']]);
        $saved = Version::draft($flow, $graph, [], null, null, ['draft-message' => $large]);

        $found = Version::copiesFor($this->nodes(['agent' => ['draft-message']]), new Library, $saved);

        $this->assertSame(['skills' => ['draft-message' => $large], 'problems' => []], $found);
        $this->assertSame([], Version::copyProblems('draft-message', $large));
        $this->assertSame($saved->hash, Version::draft($flow, $graph, [], null, null, $found['skills'])->hash);
    }

    public static function oddSaved(): array
    {
        return [
            'a string' => ['text'],
            'a list' => [[['description' => 'Drafts.', 'instructions' => 'Kept.', 'tools' => []]]],
            'a copy with another key' => [['draft-message' => ['description' => 'Drafts.', 'instructions' => 'Kept.', 'tools' => [], 'author' => 'me']]],
            'a copy that is not an object' => [['draft-message' => 'Kept.']],
            'a copy without tools' => [['draft-message' => ['description' => 'Drafts.', 'instructions' => 'Kept.']]],
        ];
    }

    #[DataProvider('oddSaved')]
    public function test_odd_skills_of_the_saved_version_never_throw_and_an_unsound_copy_is_not_taken(mixed $saved)
    {
        $from = new Version;
        $from->setRawAttributes(['skills' => json_encode($saved)]);

        $this->assertSame(
            ['skills' => [], 'problems' => ['agent' => ['skill "draft-message" is not in the library.']]],
            Version::copiesFor($this->nodes(['agent' => ['draft-message']]), new Library, $from),
        );
    }

    public function test_a_tool_a_held_skill_brings_that_is_not_registered_is_a_problem_of_each_node_naming_it()
    {
        $this->registry->tool('lookup', fn () => null);
        Skill::create(['name' => 'draft-message', 'description' => 'Drafts.', 'instructions' => 'Draft.', 'tools' => ['lookup', 'send_message']]);
        $nodes = $this->nodes(['first' => ['draft-message'], 'second' => ['draft-message'], 'third' => []]);

        $found = Version::copiesFor($nodes, new Library);

        $this->assertSame(['draft-message'], array_keys($found['skills']));
        $this->assertSame([
            'first' => ['skill "draft-message" brings the tool "send_message", which is not registered.'],
            'second' => ['skill "draft-message" brings the tool "send_message", which is not registered.'],
        ], $found['problems']);
    }

    private const TURNS = 'skill "draft-message" brings tools, so the agent needs max_steps of at least 3: a turn to load it, a turn to call a tool and a turn to answer.';

    /** An agent node naming the skills, with max_steps as given (null: left out). */
    private function agent(string $id, array $skills, ?int $steps): array
    {
        return ['id' => $id, 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'skills' => $skills] + ($steps === null ? [] : ['max_steps' => $steps])];
    }

    public function test_a_skill_that_brings_tools_needs_three_turns_where_the_copies_are_known()
    {
        $this->registry->tool('send_message', fn () => null);
        Skill::create(['name' => 'draft-message', 'description' => 'Drafts.', 'instructions' => 'Draft.', 'tools' => ['send_message']]);
        Skill::create(['name' => 'plain-words', 'description' => 'Plainly.', 'instructions' => 'Say it plainly.', 'tools' => []]);
        $found = fn (array $node) => Version::copiesFor([$node], new Library)['problems'];

        $this->assertSame(['two' => [self::TURNS]], $found($this->agent('two', ['draft-message'], 2)));
        $this->assertSame([], $found($this->agent('three', ['draft-message'], 3)));
        $this->assertSame([], $found($this->agent('plain', ['plain-words'], 2)));
        $this->assertSame(['both' => [self::TURNS]], $found($this->agent('both', ['plain-words', 'draft-message'], 2)));
        // Left out, or 1, max_steps is the node's own check's to name (at least 2): it is not named twice.
        $this->assertSame([], $found($this->agent('none', ['draft-message'], null)));
        $this->assertSame([], $found($this->agent('one', ['draft-message'], 1)));
    }

    public function test_a_skill_that_brings_tools_and_is_given_at_once_needs_no_turn_to_load_it()
    {
        $this->registry->tool('send_message', fn () => null);
        $this->registry->tool('lookup', fn () => null);
        $copies = ['draft-message' => $this->copy('X.', ['send_message']), 'policy' => $this->copy('Y.', ['lookup'])];
        $agent = fn (array $skills, array $preload, int $steps) => ['id' => 'agent', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'skills' => $skills, 'preload' => $preload, 'max_steps' => $steps]];

        // As the check of a held version and an import read it.
        $this->assertSame([], Version::heldSkillProblems([$agent(['draft-message'], ['draft-message'], 2)], $copies));
        $this->assertSame([], Version::heldSkillProblems([$agent(['draft-message'], ['draft-message'], 1)], $copies));
        $this->assertSame(
            ['agent' => ['skill "policy" brings tools, so the agent needs max_steps of at least 3: a turn to load it, a turn to call a tool and a turn to answer.']],
            Version::heldSkillProblems([$agent(['draft-message', 'policy'], ['draft-message'], 2)], $copies),
        );
        $this->assertSame(
            ['agent' => [self::TURNS]],
            Version::heldSkillProblems([$agent(['draft-message'], [], 2)], $copies),
        );

        // As a draft reads it.
        $flow = $this->flow();
        $graph = fn (array $skills, array $preload, int $steps) => Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'agent', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'skills' => $skills, 'preload' => $preload, 'max_steps' => $steps]]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'agent']],
        ], $this->registry);
        $this->assertSame(1, Version::draft($flow, $graph(['draft-message'], ['draft-message'], 2), [], null, null, ['draft-message' => $copies['draft-message']])->number);
        $this->assertSame(2, Version::draft($flow, $graph(['draft-message'], ['draft-message'], 1), [], null, null, ['draft-message' => $copies['draft-message']])->number);
        $this->assertSame(
            ['agent: skill "policy" brings tools, so the agent needs max_steps of at least 3: a turn to load it, a turn to call a tool and a turn to answer.'],
            $this->problems(fn () => Version::draft($flow, $graph(['draft-message', 'policy'], ['draft-message'], 2), [], null, null, $copies)),
        );
    }

    public function test_a_preload_that_is_a_map_gives_no_skill_at_once_as_the_run_reads_it()
    {
        $this->registry->tool('send_message', fn () => null);
        $copies = ['draft-message' => $this->copy('X.', ['send_message'])];
        $node = ['id' => 'agent', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'skills' => ['draft-message'], 'preload' => ['a' => 'draft-message'], 'max_steps' => 2]];

        $this->assertSame(
            ['agent' => [self::TURNS]],
            Version::heldSkillProblems([$node], $copies),
        );
    }

    public function test_a_draft_holding_a_skill_that_brings_tools_with_two_turns_is_refused()
    {
        $this->registry->tool('send_message', fn () => null);
        $flow = $this->flow();
        $graph = fn (int $steps) => Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], $this->agent('agent', ['draft-message'], $steps)],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'agent']],
        ], $this->registry);
        $skills = ['draft-message' => $this->copy('X.', ['send_message'])];

        $this->assertSame(['agent: '.self::TURNS], $this->problems(fn () => Version::draft($flow, $graph(2), [], null, null, $skills)));
        $this->assertSame(1, Version::draft($flow, $graph(3), [], null, null, $skills)->number);
        $this->assertSame(2, Version::draft($flow, $graph(2), [], null, null, ['draft-message' => $this->copy('X.')])->number);
    }

    public function test_a_graph_naming_no_skill_never_reads_the_library()
    {
        $library = new class extends Library
        {
            public function all(): array
            {
                throw new \LogicException('The library was read.');
            }
        };
        $nodes = $this->nodes(['agent' => [], 'other' => 'not a list']);

        [$found, $queries, $saved] = $this->withoutSkillsTable(function () use ($library, $nodes) {
            DB::connection(config('plexus.connection'))->enableQueryLog();
            $found = Version::copiesFor($nodes, $library);
            $queries = DB::connection(config('plexus.connection'))->getQueryLog();
            DB::connection(config('plexus.connection'))->disableQueryLog();

            // And a save without the table: draft() never asks the library either.
            return [$found, $queries, Version::draft($this->flow(), $this->graph(['agent' => []]))->skills];
        });

        $this->assertSame(['skills' => [], 'problems' => []], $found);
        $this->assertSame([], $queries);
        $this->assertNull($saved);
    }
}
