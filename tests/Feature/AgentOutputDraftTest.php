<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchema as Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Exceptions\CannotBeDrafted;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Sources;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An agent's `output` that the SDK cannot build is refused when a version is drafted (a save, an import, Version::draft()),
 * and never when a stored version is read: a version that holds one still runs the branches that do not reach the node.
 */
class AgentOutputDraftTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /** A schema whose `tags` property has tuple `items`, which the SDK refuses on Laravel 12 and 13. */
    private function tuple(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string'],
                'tags' => ['type' => 'array', 'items' => [['type' => 'string'], ['type' => 'integer']]],
            ],
            'required' => ['kind'],
        ];
    }

    /** What the installed SDK says of the tuple, so the tests do not copy a sentence that may differ between versions. */
    private function sdkSays(): string
    {
        try {
            Schema::fromArray($this->tuple()['properties']['tags']);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        $this->fail('The SDK built a tuple.');
    }

    /** start, then a condition: the text `ask` goes to the agent, anything else to a plain answer. */
    private function graph(array $output): array
    {
        return [
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'route', 'type' => 'condition', 'config' => ['cases' => [['port' => 'ask', 'path' => 'input.text', 'equals' => 'ask']]]],
                ['id' => 'agent', 'type' => 'agent', 'config' => ['instructions' => 'Answer.', 'output' => $output]],
                ['id' => 'plain', 'type' => 'output', 'config' => ['text' => 'plain']],
                ['id' => 'asked', 'type' => 'output', 'config' => ['text' => 'asked']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'route'],
                ['from' => 'route', 'port' => 'ask', 'to' => 'agent'],
                ['from' => 'route', 'port' => 'else', 'to' => 'plain'],
                ['from' => 'agent', 'port' => 'out', 'to' => 'asked'],
            ],
        ];
    }

    private function drafted(array $output, ?Flow $flow = null): Version
    {
        $flow ??= Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']);

        return Version::draft($flow, Graph::fromArray($this->graph($output), $this->app->make(Registry::class)));
    }

    private function agentOutput(array $graph): array
    {
        return array_column($graph['nodes'], null, 'id')['agent']['config']['output'];
    }

    private function file(array $output): array
    {
        return ['plexus' => 1, 'flow' => ['slug' => 'ao', 'name' => 'Ao'], 'version' => ['note' => null, 'graph' => $this->graph($output), 'knowledge' => []]];
    }

    public function test_a_draft_whose_agent_output_has_a_property_the_sdk_cannot_build_is_refused_with_the_node_and_the_reason()
    {
        try {
            $this->drafted($this->tuple());
            $this->fail('The draft was taken.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['agent: output.properties.tags cannot be built: '.$this->sdkSays()], $e->problems());
        }
        $this->assertSame(0, Version::count());
    }

    public function test_every_property_that_cannot_be_built_is_named_once()
    {
        $output = $this->tuple();
        $output['properties']['mode'] = ['type' => 'foo'];
        $output['properties']['more'] = ['type' => 'array', 'items' => [['type' => 'string']]];

        try {
            $this->drafted($output);
            $this->fail('The draft was taken.');
        } catch (InvalidGraph $e) {
            $named = array_map(fn (string $problem) => explode(' cannot be built', $problem)[0], $e->problems());
            $this->assertSame(['agent: output.properties.tags', 'agent: output.properties.mode', 'agent: output.properties.more'], $named);
        }
    }

    public function test_a_bad_construct_deep_inside_a_property_is_found_by_building_the_property()
    {
        $output = ['type' => 'object', 'properties' => ['outer' => ['type' => 'object', 'properties' => ['inner' => $this->tuple()['properties']['tags']]]]];

        try {
            $this->drafted($output);
            $this->fail('The draft was taken.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['agent: output.properties.outer cannot be built: '.$this->sdkSays()], $e->problems());
        }
    }

    /** A general anyOf (a string or an integer) builds on Laravel 13 only; the nullable one, a schema and a null branch, builds on 12 and 13. */
    public function test_a_schema_the_sdk_builds_is_drafted()
    {
        $output = [
            'type' => 'object',
            '$defs' => ['word' => ['type' => 'string']],
            'properties' => [
                'viaRef' => ['$ref' => '#/$defs/word'],
                'either' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
                'maybe' => ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
                'list' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];
        // Each property is built alone, as a run builds it: a $ref needs its definitions beside it.
        $output['properties']['viaRef'] = ['$defs' => $output['$defs'], '$ref' => '#/$defs/word'];
        unset($output['$defs']);

        $version = $this->drafted($output);

        $this->assertSame('draft', $version->state);
        $this->assertSame(['either', 'list', 'maybe', 'viaRef'], array_keys($this->agentOutput($version->graph($this->app->make(Registry::class))->toArray())['properties']));
    }

    // Fails without: the SDK building each shape the dashboard's rows write, which a draft asks of every property.
    public function test_every_shape_the_rows_write_can_be_built()
    {
        $output = [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'description' => 'The headline, in the reader\'s language.'],
                'kind' => ['type' => 'string', 'enum' => ['answer', 'decline']],
                'score' => ['type' => 'number', 'enum' => [0, 1.5, 3]],
                'rank' => ['type' => 'integer', 'enum' => [1, 2, 3]],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'en' => [
                    'type' => 'object',
                    'description' => 'The text in English.',
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'source' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'pages' => ['type' => 'array', 'items' => ['type' => 'integer']]], 'required' => ['name']],
                    ],
                    'required' => ['source', 'title'],
                ],
                'links' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'url' => ['type' => 'string'],
                            'parts' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['at' => ['type' => 'number']]]],
                        ],
                        'required' => ['url'],
                    ],
                ],
            ],
            'required' => ['en', 'title'],
        ];

        $this->assertSame([], FlowAgent::unbuildable($output));
    }

    public function test_a_version_stored_with_such_a_schema_is_still_read_and_a_run_that_does_not_reach_the_node_completes()
    {
        $version = $this->drafted(['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]]);
        $graph = $version->graph($this->app->make(Registry::class))->toArray();
        foreach ($graph['nodes'] as $index => $node) {
            if ($node['id'] === 'agent') {
                $graph['nodes'][$index]['config']['output'] = $this->tuple();
            }
        }
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);
        $version = $version->fresh();

        $this->assertEquals($this->tuple(), $this->agentOutput($version->graph($this->app->make(Registry::class))->toArray()));

        $run = $this->app->make(Plexus::class)->run($version->flow->slug, ['text' => 'other'], null, $version);

        $this->assertSame('done', $run->status);
    }

    public function test_an_import_of_such_a_file_is_refused_with_the_same_sentence_and_stores_nothing()
    {
        try {
            $this->app->make(Plexus::class)->import($this->file($this->tuple()));
            $this->fail('The import was taken.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['agent: output.properties.tags cannot be built: '.$this->sdkSays()], $e->problems());
        }
        $this->assertSame(0, Version::count());
        $this->assertSame(0, Flow::count());
    }

    public function test_the_dashboards_save_refuses_such_a_graph_with_the_same_sentence_and_stores_nothing()
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $from = $this->app->make(Plexus::class)->import($this->file(['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]]));
        $count = Version::count();

        $response = $this->postJson('/plexus/api/flows/ao/versions', ['graph' => $this->graph($this->tuple()), 'from' => $from->getKey()]);

        $response->assertStatus(422);
        $this->assertSame(['agent: output.properties.tags cannot be built: '.$this->sdkSays()], $response->json('problems'));
        $this->assertSame($count, Version::count());
    }

    /** @return array<string, array{0: mixed}> */
    public static function requiredThatIsNoListOfNames(): array
    {
        return ['a string' => ['kind'], 'a list holding a list' => [[['kind']]], 'a list holding null' => [[null, 'kind']]];
    }

    // Fails without: FlowAgent::properties() flipping only the names of `required`, where it flipped the raw value.
    #[DataProvider('requiredThatIsNoListOfNames')]
    public function test_a_save_and_an_import_of_an_agent_whose_required_is_no_list_of_names_are_taken(mixed $required)
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $output = ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => $required];
        $from = $this->app->make(Plexus::class)->import($this->file($output));

        $response = $this->postJson('/plexus/api/flows/ao/versions', ['graph' => $this->graph($output), 'from' => $from->getKey()]);

        $response->assertOk();
    }

    /** @return list<array{0: string, 1: mixed}> */
    public static function propertiesThatAreNoSchema(): array
    {
        return [['a string', 'x'], ['a list', ['string']], ['null', null], ['a number', 3]];
    }

    #[DataProvider('propertiesThatAreNoSchema')]
    public function test_a_property_that_is_no_schema_object_is_refused_without_a_path_or_the_sdk_being_asked(string $why, mixed $property)
    {
        try {
            $this->drafted(['type' => 'object', 'properties' => ['a' => $property]]);
            $this->fail('The draft was taken.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['agent: output.properties.a must be a JSON Schema object'], $e->problems(), $why);
        }
    }

    public function test_a_property_written_as_an_empty_object_is_reported_with_the_sdks_own_reason()
    {
        // `{}` is a JSON Schema object, and decodes to an empty array. The SDK cannot say its type, and says so.
        try {
            Schema::fromArray([]);
            $this->fail('The SDK built an empty schema.');
        } catch (\Throwable $e) {
            $says = $e->getMessage();
        }

        try {
            $this->drafted(['type' => 'object', 'properties' => ['a' => []]]);
            $this->fail('The draft was taken.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['agent: output.properties.a cannot be built: '.$says], $e->problems());
        }
    }

    public function test_something_the_sdk_throws_that_is_an_error_is_reported_without_its_message()
    {
        // A TypeError of userland code names the file it was called in. No input makes the installed SDK raise one
        // below a property, so the build is replaced by one that does.
        $build = fn () => throw new \TypeError('f(): Argument #1 must be of type array, called in /srv/app/src/X.php on line 9');

        $this->assertSame(
            ['a' => 'output.properties.a cannot be built'],
            FlowAgent::unbuildable(['type' => 'object', 'properties' => ['a' => ['type' => 'string']]], $build),
        );
        $this->assertSame(
            ['a' => 'output.properties.a cannot be built: it said so'],
            FlowAgent::unbuildable(['type' => 'object', 'properties' => ['a' => ['type' => 'string']]], fn () => throw new \InvalidArgumentException('it said so')),
        );
    }

    /** A version of the flow `ao` drafted well, then written by query to hold the tuple schema, unchecked. */
    private function storedWithTheTuple(array $knowledge = []): Version
    {
        $good = ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]];
        $version = $this->app->make(Plexus::class)->import($this->file($good));
        $graph = $version->graph($this->app->make(Registry::class))->toArray();
        foreach ($graph['nodes'] as $index => $node) {
            if ($node['id'] === 'agent') {
                $graph['nodes'][$index]['config']['output'] = $this->tuple();
            }
        }
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)] + ($knowledge === [] ? [] : ['knowledge' => json_encode($knowledge)]));

        return $version->fresh();
    }

    public function test_a_run_of_a_stored_version_that_reaches_the_node_ends_as_it_did_before_the_check()
    {
        $version = $this->storedWithTheTuple();

        $run = $this->app->make(Plexus::class)->run('ao', ['text' => 'ask'], null, $version);

        // Whatever it is today, the check changed nothing of it: the run is the node's, not the draft's.
        $this->assertSame(['failed', 'provider', 'NeuroMomentum\\Plexus\\Exceptions\\AgentFailed: The model call ended in an error: '.$this->sdkSays()], [$run->status, $run->failure, $run->error]);
    }

    public function test_export_of_a_stored_version_still_works_and_the_import_of_that_export_is_refused_and_stores_nothing()
    {
        $version = $this->storedWithTheTuple();
        $file = $this->app->make(Plexus::class)->export($version);
        $this->assertEquals($this->tuple(), $this->agentOutput($file['version']['graph']));
        $count = [Version::count(), Flow::count()];
        unset($file['hash']);
        Flow::query()->delete();
        $this->assertSame(0, Version::count());

        try {
            $this->app->make(Plexus::class)->import($file);
            $this->fail('The import was taken.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['agent: output.properties.tags cannot be built: '.$this->sdkSays()], $e->problems());
        }
        $this->assertSame([0, 0], [Version::count(), Flow::count()]);
    }

    public function test_saving_a_stored_version_again_from_the_dashboard_is_refused_with_the_sentence()
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $version = $this->storedWithTheTuple();
        $count = Version::count();

        $response = $this->postJson('/plexus/api/flows/ao/versions', ['graph' => $this->graph($this->tuple()), 'from' => $version->getKey()]);

        $response->assertStatus(422);
        $this->assertSame(['agent: output.properties.tags cannot be built: '.$this->sdkSays()], $response->json('problems'));
        $this->assertSame($count, Version::count());
    }

    public function test_drafting_a_stored_version_anew_with_its_documents_is_refused_with_the_sentence()
    {
        $registry = $this->app->make(Registry::class);
        $registry->source('site', fn () => [['name' => 'a.md', 'text' => 'new']]);
        $version = $this->storedWithTheTuple(['docs' => ['driver' => 'in_context', 'source' => 'site', 'documents' => [['name' => 'a.md', 'text' => 'old']]]]);
        $count = Version::count();

        try {
            $version->draftWithCurrentDocuments(new Sources($registry));
            $this->fail('The draft was made.');
        } catch (CannotBeDrafted $e) {
            $this->assertSame(['agent: output.properties.tags cannot be built: '.$this->sdkSays()], $e->problems());
        }
        $this->assertSame($count, Version::count());
    }
}
