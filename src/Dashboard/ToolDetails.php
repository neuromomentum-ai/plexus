<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Contracts\Container\Container;
use NeuroMomentum\Plexus\Dashboard\Resources\SkillResource;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Support\UtcSeconds;
use NeuroMomentum\Plexus\Tools\ToolLimits;

/** What the dashboard says of each registered tool. */
final class ToolDetails
{
    /**
     * Each registered tool, sorted by name, with the description the model is given (null when the tool cannot be made
     * here or its description throws: making it runs the host's code), the usable skills of the library that bring it,
     * sorted, the arguments it names, as ToolDescriptions::arguments() answers them, and its limits, null with none.
     *
     * @return list<array{name: string, description: ?string, brought_by: list<string>, arguments: ?list<array<string, mixed>>, limits: ?array<string, mixed>}>
     */
    public static function all(Registry $registry, Container $container, Library $library): array
    {
        $bringers = [];
        foreach ($library->usable() as $skill) {
            foreach (array_unique($skill->tools) as $tool) {
                $bringers[$tool][] = $skill->name;
            }
        }

        $limits = app(ToolLimits::class)->all();
        $descriptions = SkillResource::toolDescriptions($registry, $container);

        return array_map(function (string $tool) use ($descriptions, $bringers, $limits) {
            $row = $limits[$tool] ?? null;
            $brought = $bringers[$tool] ?? [];
            usort($brought, 'strcmp');

            return [
                'name' => $tool,
                'description' => $descriptions->of($tool),
                'brought_by' => $brought,
                'arguments' => $descriptions->arguments($tool),
                'limits' => $row === null ? null : ToolLimits::said($row) + ['set_at' => UtcSeconds::of($row->updated_at)],
            ];
        }, $registry->tools());
    }
}
