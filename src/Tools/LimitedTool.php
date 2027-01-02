<?php

namespace NeuroMomentum\Plexus\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\ToolCall;
use Stringable;

/**
 * A tool called by a step of a run, under the limits set for it: to the model it is the tool itself. The SDK's events
 * carry this class, and inner() answers the application's own tool.
 */
class LimitedTool implements Tool
{
    /** @param array{most_calls: ?int, call_usd: ?float, evaluated: bool, instead: ?string} $limits */
    final protected function __construct(
        private readonly string $registered,
        protected Tool $tool,
        private readonly bool $forAgent,
        private readonly Step $step,
        private readonly ToolCalls $calls,
        private readonly array $limits,
        private readonly bool $unread,
    ) {}

    /**
     * The tool registered as $name for the step being played, or the tool itself where none is. The step is taken now:
     * the tool's own code may play another run before the next call.
     */
    public static function around(string $name, Tool $tool, bool $forAgent): Tool
    {
        $calls = app(ToolCalls::class);
        $step = $calls->step();
        if ($step === null) {
            return $tool;
        }
        $strict = Strict::isAppliedTo($tool);
        $class = $tool instanceof Approvable
            ? ($strict ? StrictApprovableLimitedTool::class : ApprovableLimitedTool::class)
            : ($strict ? StrictLimitedTool::class : self::class);

        $limits = app(ToolLimits::class);

        return new $class($name, $tool, $forAgent, $step, $calls, $limits->of($name), $limits->unread());
    }

    /** The application's own tool. */
    public function inner(): Tool
    {
        return $this->tool;
    }

    public function name(): string
    {
        return ToolNameResolver::resolve($this->tool);
    }

    public function description(): Stringable|string
    {
        return $this->tool->description();
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }

    public function handle(Request $request): Stringable|string
    {
        // Before all else: the rows that could not be read may hold a cap, a price, or keep the tool out of evaluations.
        if ($this->unread) {
            $this->write($request, null, ['refused' => ToolCall::UNREAD]);

            return $this->forAgent ? self::UNREAD_FOR_THE_MODEL : throw new CallRefused(self::unreadForTheStep($this->registered));
        }
        $most = $this->limits['most_calls'];
        if ($most !== null && $this->calls->made($this->step, $this->registered) >= $most) {
            $this->write($request, null, ['refused' => ToolCall::LIMIT]);

            return $this->forAgent ? self::forTheModel($most) : throw new CallRefused(self::forTheStep($this->registered, $most));
        }
        if (! $this->limits['evaluated'] && app(Playing::class)->evaluating()) {
            $instead = (string) $this->limits['instead'];
            $this->write($request, $instead, ['refused' => ToolCall::EVALUATION]);

            return $instead;
        }

        $started = hrtime(true);
        $result = null;
        try {
            return $result = $this->tool->handle($request);
        } finally {
            $this->write($request, $result, [
                'failed' => $result === null,
                'call_usd' => $this->limits['call_usd'],
                'duration_ms' => Step::since($started),
            ]);
        }
    }

    /** Writes the call down; of a tool step without what it was given and gave, which its step holds, masked. */
    private function write(#[\SensitiveParameter] Request $request, #[\SensitiveParameter] Stringable|string|null $result, array $facts): void
    {
        $texts = $this->forAgent ? ['arguments' => $request->all(), 'result' => $result === null ? null : (string) $result] : [];

        $this->calls->add($this->step, $this->registered, $texts + $facts);
    }

    private const UNREAD_FOR_THE_MODEL = 'Not called: the limits of this tool could not be read. Go on without it.';

    private static function unreadForTheStep(string $tool): string
    {
        return "The limits of the tool {$tool} could not be read, so it was not called. The error is in the application's log.";
    }

    private static function forTheModel(int $most): string
    {
        $times = $most === 1 ? 'once' : "{$most} times";

        return "Not called: this tool may be called at most {$times} in a run, and the limit is reached. Go on without it.";
    }

    private static function forTheStep(string $tool, int $most): string
    {
        [$times, $called] = $most === 1 ? ['1 time', 'it'] : ["{$most} times", "it {$most} times"];

        return "The tool {$tool} may be called at most {$times} in a run, and this run has called {$called}. The page Tools sets the limit.";
    }
}
