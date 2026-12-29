<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Hooks\Config;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Nodes\WebhookTrigger;
use NeuroMomentum\Plexus\Registry;

class HookTokens extends Command
{
    protected $signature = 'plexus:hook-token {flow} {name? : The token\'s name; without one the flow\'s tokens are listed} {--revoke : Delete the token of that name} {--by= : Who makes it}';

    protected $description = 'Make a token for a flow\'s webhook and print it once, revoke one, or list a flow\'s tokens';

    public function handle(Tokens $tokens, Registry $registry): int
    {
        $slug = (string) $this->argument('flow');
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            $this->error("There is no flow {$slug}.");

            return self::FAILURE;
        }

        $name = $this->argument('name');
        $revoke = (bool) $this->option('revoke');

        if ($name === null) {
            if ($revoke) {
                $this->error('Name the token to revoke.');

                return self::FAILURE;
            }

            return $this->list($tokens, $flow, $registry);
        }

        $name = (string) $name;

        if ($revoke) {
            if (! $tokens->revoke($flow, $name)) {
                $this->error("The flow {$flow->slug} has no token named {$name}.");

                return self::FAILURE;
            }
            $this->line("Revoked the token {$name} of {$flow->slug}.");

            return self::SUCCESS;
        }

        try {
            [, $token] = $tokens->make($flow, $name, Actor::named($this->option('by')) ?? 'console');
        } catch (HookTokenRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }

        // The one place a token is said: here, once, on a line of its own.
        $this->line("Token {$name} of {$flow->slug}, shown only now and stored nowhere in clear:");
        $this->line($token);
        $this->address($flow, $registry);

        return self::SUCCESS;
    }

    private function list(Tokens $tokens, Flow $flow, Registry $registry): int
    {
        $rows = $tokens->of($flow);

        if ($rows->isEmpty()) {
            $this->line("{$flow->slug} has no hook tokens.");
        } else {
            $this->table(
                ['Name', 'Ends in', 'Made by', 'Made', 'Last used'],
                $rows->map(fn ($row) => [
                    $row->name,
                    '…'.$row->last_four,
                    $row->author ?? '',
                    $row->created_at?->utc()->format('Y-m-d H:i').' UTC',
                    $row->last_used_at === null ? 'never' : $row->last_used_at->utc()->format('Y-m-d H:i').' UTC',
                ])->all(),
            );
        }

        $this->address($flow, $registry);

        return self::SUCCESS;
    }

    /** Where the hook answers, or why no address does on this host; and whether the flow's version would answer. */
    private function address(Flow $flow, Registry $registry): void
    {
        if (Route::has('plexus-hook')) {
            $this->line('Send it as the header "Authorization: Bearer <token>" with POST '.route('plexus-hook', ['slug' => $flow->slug]).'.');
        } else {
            $this->line('Hooks are off on this host: '.(Config::fault() ?? 'no address answers until plexus.hooks.path names a path.'));
        }

        if ($flow->activeVersion?->startsAt($registry) !== WebhookTrigger::TYPE) {
            $this->line("The hook of {$flow->slug} answers 409 until its active version starts at a webhook trigger.");
        }
    }
}
