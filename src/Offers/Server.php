<?php

namespace NeuroMomentum\Plexus\Offers;

use Composer\InstalledVersions;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server as McpServer;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Http\Middleware\AgentToken as KnowsTheToken;
use NeuroMomentum\Plexus\Models\Flow;

/** The MCP server of the outside agents' address: a tool for each flow the request's token may call, and run_result. */
class Server extends McpServer
{
    /** What an agent is told where Plexus failed to read what it asked for. A run not started is RunNow::NOT_ASKED. */
    public const FAULT = 'The answer could not be read. Try again later.';

    private const PACKAGE = 'neuromomentum/plexus';

    private const PAGE = 200;

    public int $maxPaginationLength = self::PAGE;

    public int $defaultPaginationLength = self::PAGE;

    protected string $name = 'Plexus';

    protected string $instructions = 'The flows this application offers as tools. '
        .'A call starts a run and gives what it returned.';

    protected function boot(): void
    {
        if (InstalledVersions::isInstalled(self::PACKAGE)) {
            $this->version = InstalledVersions::getPrettyVersion(self::PACKAGE) ?? $this->version;
        }
    }

    /**
     * The tools are read here and not in boot(), which nothing guards: laravel/mcp lets an exception out where
     * app.debug is on, and a host's debug page shows the request's `Authorization` header.
     */
    protected function handleMessage(JsonRpcRequest $request, ServerContext $context): void
    {
        $listed = $request->method === 'tools/list';
        $called = $request->method === 'tools/call';
        $told = $called && $request->get('name') !== Offer::RESERVED ? RunNow::NOT_ASKED : self::FAULT;
        try {
            $this->tools = $listed || $called ? $this->offered($listed) : [];
            // From here on a run may have been started.
            $told = self::FAULT;
            parent::handleMessage($request, $this->createContext());
        } catch (JsonRpcException $said) {
            throw $said;
        } catch (\Throwable $thrown) {
            report($thrown);

            throw new JsonRpcException($told, ErrorCode::INTERNAL_ERROR->value, $request->id);
        }
    }

    /**
     * The tools of the token on the request; none without one. Of two flows with one name the first by id has it, for
     * every token.
     *
     * @param  bool  $listed  whether every tool's arguments will be asked, for which the versions are read at once
     * @return list<Tool>
     */
    private function offered(bool $listed): array
    {
        $token = KnowsTheToken::on(request());
        if ($token === null) {
            return [];
        }

        $flows = Offer::flows()
            // Strictly: `10` and `1e1` are two names.
            ->unique(fn (Flow $flow) => Offer::of($flow)?->name, true)
            ->filter(fn (Flow $flow) => Offer::shown($flow) && $token->mayCall($flow));
        if ($listed) {
            $flows->loadMissing('activeVersion');
        }

        $tools = [];
        foreach ($flows as $flow) {
            $tools[] = new FlowTool($flow, Offer::of($flow), $token);
        }
        $tools[] = new RunResult($token);

        return $tools;
    }
}
