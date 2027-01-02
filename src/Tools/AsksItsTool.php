<?php

namespace NeuroMomentum\Plexus\Tools;

use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** The approval of the tool a LimitedTool stands around. */
trait AsksItsTool
{
    public function requireApproval(?string $reason = null): static
    {
        $this->tool = $this->approvable()->requireApproval($reason);

        return $this;
    }

    public function withoutApproval(): static
    {
        $this->tool = $this->approvable()->withoutApproval();

        return $this;
    }

    public function shouldRequestApproval(Request $request): ?Approval
    {
        return $this->approvable()->shouldRequestApproval($request);
    }

    private function approvable(): Approvable&Tool
    {
        return $this->tool instanceof Approvable ? $this->tool : throw new \LogicException('The tool asks for no approval.');
    }
}
