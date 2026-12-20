<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use NeuroMomentum\Plexus\Dashboard\Resources\SkillResource;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Knowledge\LibraryBase;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Skills\LibrarySkill;
use NeuroMomentum\Plexus\Triggers\RecordSource;

/**
 * What the application has registered, for the dashboard's pickers and forms; it reads and never runs a node. Each
 * registered tool is made, as a run makes it, only to read the description the model is given; it is never called.
 */
class RegistryController
{
    public function __invoke(Registry $registry, Container $container): JsonResponse
    {
        // Read once for the skills and for the tools they bring.
        $library = new Library;

        $types = $registry->types();
        sort($types);

        $catalog = app(ModelCatalog::class);

        return response()->json([
            'nodes' => array_map(function (string $type) use ($registry) {
                $node = $registry->nodeType($type);

                return [
                    'type' => $node->type(),
                    'trigger' => $node->trigger(),
                    'calls_model' => $node->callsModel(),
                    'form' => $node instanceof Node ? $node->form() : [],
                ];
            }, $types),
            'tools' => $registry->tools(),
            'guards' => $registry->guards(),
            'histories' => $registry->histories(),
            'sources' => $registry->sources(),
            'models' => $catalog->choosable(),
            'default_model' => $catalog->default(),
            'model_efforts' => $catalog->efforts(),
            'skills' => self::skills($library),
            'tool_details' => self::toolDetails($registry, $container, $library),
            'knowledge' => self::knowledge(new KnowledgeLibrary),
            'records' => array_map(function (string $name) use ($registry) {
                $source = $registry->recordSource($name);

                return ['name' => $name, 'fields' => $source->fields, 'typed' => RecordSource::typedAll($source->fields, $source->types)];
            }, $registry->records()),
            'events' => $registry->events(),
            'event_details' => array_map(function (string $name) use ($registry) {
                $holds = $registry->eventSource($name)->holds;

                return ['name' => $name, 'holds' => RecordSource::typedAll(array_keys($holds), $holds)];
            }, $registry->events()),
        ]);
    }

    /**
     * Each registered tool, sorted by name, with the description the model is given (null when the tool cannot be made
     * here or its description throws: making it runs the host's code), the usable skills of the library that bring it,
     * sorted, and the arguments it names (null when it cannot be made here, its schema cannot be read or names none).
     *
     * @return list<array{name: string, description: ?string, brought_by: list<string>, arguments: ?list<array{name: string, description: ?string}>}>
     */
    private static function toolDetails(Registry $registry, Container $container, Library $library): array
    {
        $bringers = [];
        foreach (self::usable($library) as $skill) {
            foreach (array_unique($skill->tools) as $tool) {
                $bringers[$tool][] = $skill->name;
            }
        }

        $descriptions = SkillResource::toolDescriptions($registry, $container);

        return array_map(function (string $tool) use ($descriptions, $bringers) {
            $brought = $bringers[$tool] ?? [];
            usort($brought, 'strcmp');

            return [
                'name' => $tool,
                'description' => $descriptions->of($tool),
                'brought_by' => $brought,
                'arguments' => $descriptions->arguments($tool),
            ];
        }, $registry->tools());
    }

    /** @return list<LibrarySkill> the skills an agent may be given: neither one with a problem nor one a file hides */
    private static function usable(Library $library): array
    {
        return array_values(array_filter($library->all(), fn (LibrarySkill $skill) => $skill->problem === null && ! $skill->hidden));
    }

    /**
     * The skills an agent may be given, sorted by name: neither one with a problem nor one a file of its name hides.
     * Their instructions are not sent: the form ticks names.
     *
     * @return list<array{name: string, description: string, tools: list<string>}>
     */
    private static function skills(Library $library): array
    {
        return array_map(fn (LibrarySkill $skill) => [
            'name' => $skill->name,
            'description' => $skill->description,
            'tools' => $skill->tools,
        ], self::usable($library));
    }

    /**
     * The bases of the library a node may name: those that hold a document, as an empty one cannot be taken, sorted by
     * name. What they hold is counted, never sent.
     *
     * @return list<array{name: string, description: ?string, documents: int, bytes: int}>
     */
    private static function knowledge(KnowledgeLibrary $library): array
    {
        return array_values(array_map(fn (LibraryBase $base) => [
            'name' => $base->name,
            'description' => $base->description,
            'documents' => $base->documents,
            'bytes' => $base->bytes,
        ], array_filter($library->bases(), fn (LibraryBase $base) => $base->documents > 0)));
    }
}
