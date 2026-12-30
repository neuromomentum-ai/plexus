<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Nodes\ChatTrigger;
use NeuroMomentum\Plexus\Nodes\EventTrigger;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\MailTrigger;
use NeuroMomentum\Plexus\Nodes\ManualTrigger;
use NeuroMomentum\Plexus\Nodes\RecordTrigger;
use NeuroMomentum\Plexus\Nodes\ScheduleTrigger;
use NeuroMomentum\Plexus\Nodes\SubflowNode;
use NeuroMomentum\Plexus\Nodes\TransformNode;
use NeuroMomentum\Plexus\Nodes\WebhookTrigger;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

class NodeTypeNamesTest extends TestCase
{
    // Fails without: each built-in class that names its type holding, as TYPE, the name it is registered under.
    public function test_each_built_in_type_is_registered_under_the_name_its_class_holds(): void
    {
        $classes = [
            ChatTrigger::class, ManualTrigger::class, WebhookTrigger::class, ScheduleTrigger::class,
            RecordTrigger::class, EventTrigger::class, FlowTrigger::class, MailTrigger::class, SubflowNode::class,
            TransformNode::class, ForEachNode::class,
        ];

        foreach ($classes as $class) {
            $this->assertInstanceOf($class, $this->app->make(Registry::class)->nodeType($class::TYPE));
        }
    }
}
