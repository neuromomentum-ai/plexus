<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Models\Version;

/** A version made while a tool its skill brings was registered, read where that tool no longer is. */
trait HoldsAToolGone
{
    /** The problem the version is told by. */
    private const TOOL_GONE = 'decide: skill "draft-message" brings the tool "gone", which is not registered.';

    /**
     * Writes the stored row past the frozen guard, as an earlier save would have left it: the agent `decide` names the
     * skill `draft-message` with the turns it needs, and the version holds its copy, which brings the tool `gone`.
     */
    private function holdingAToolGone(Version $version): Version
    {
        $graph = $version->graph;
        foreach ($graph['nodes'] as &$node) {
            if ($node['id'] === 'decide') {
                $node['config']['skills'] = ['draft-message'];
                $node['config']['max_steps'] = 3;
            }
        }
        unset($node);

        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update([
            'graph' => json_encode($graph),
            'skills' => json_encode(['draft-message' => ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => ['gone']]]),
        ]);

        return $version->fresh();
    }
}
