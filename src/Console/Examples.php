<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\UniqueConstraintViolationException;
use NeuroMomentum\Plexus\Exceptions\CannotActivate;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\SettingsAuthor;

class Examples extends Command
{
    use ConfirmableTrait;
    use PrintsUnreadableCases;

    /** What to run next, by the example's slug, in the order it is printed. */
    private const TRY_THEM = [
        'hello' => [
            'php artisan plexus:run hello --input="Hi"',
        ],
        'decide' => [
            "# a draft, with a model's key in .env:",
            'php artisan plexus:run decide 1 --input="What do you build?"',
        ],
        'news' => [
            "# a draft, with a model's key in .env and the feed laravel named in config/plexus.php.",
            "# It waits for a yes on the run's page, and goes on after it where the scheduler and a queue worker run:",
            'php artisan plexus:run news 1',
        ],
    ];

    protected $signature = 'plexus:examples {--force : Bring them in without asking, in production too}';

    protected $description = 'Bring in the example flows that ship with the package';

    public function handle(Plexus $plexus): int
    {
        $paths = glob($this->directory().'/*.json') ?: [];
        if ($paths === []) {
            $this->error("The package's examples were not found.");

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $brought = [];
        foreach ($paths as $path) {
            $slug = $this->bringIn($plexus, $path);
            if ($slug !== null) {
                $brought[$slug] = true;
            }
        }
        $this->tryThem($brought);

        return self::SUCCESS;
    }

    protected function directory(): string
    {
        return __DIR__.'/../../examples';
    }

    /** The slug of the flow this file made, or null where it made none. */
    private function bringIn(Plexus $plexus, string $path): ?string
    {
        $file = json_decode((string) @file_get_contents($path), true);
        if (! is_array($file)) {
            $this->error(basename($path).': not imported.');
            $this->error('The file cannot be read as JSON.');

            return null;
        }

        $slug = $file['flow']['slug'] ?? null;
        if (! is_string($slug) || $slug === '') {
            // The import says what is wrong with the slug; until it has one, the file goes by its own name.
            $slug = basename($path);
        } elseif ($this->isHere($slug)) {
            return $this->leave($slug);
        }

        try {
            [$version, $notes, $refusal] = $this->import($plexus, $file);
        } catch (FlowMadeMeanwhile) {
            return $this->leave($slug);
        } catch (UniqueConstraintViolationException $error) {
            // Another made the flow at the same moment; an index of the application's own is not this command's to answer.
            return $this->isHere($slug) ? $this->leave($slug) : throw $error;
        } catch (InvalidGraph $error) {
            $this->refused($slug, $error->problems());

            return null;
        } catch (InvalidCases $error) {
            $this->error("{$slug}: not imported.");
            $this->unreadableCases($slug, $error);

            return null;
        }

        $this->line($refusal === null
            ? "{$slug}: version {$version->number} imported and activated."
            : "{$slug}: version {$version->number} imported as a draft. {$refusal}");
        foreach ($notes as $note) {
            $this->line("Note: {$note}");
        }

        return $slug;
    }

    private function isHere(string $slug): bool
    {
        return Flow::query()->where('slug', $slug)->exists();
    }

    private function leave(string $slug): null
    {
        $this->line("{$slug}: already here, left as it is.");

        return null;
    }

    /**
     * The version made, the import's notes, and why the gate keeps the version a draft, or null where it is active now.
     * Both acts are one transaction, so a lock or a deadlock leaves nothing half done; it is tried three times in all.
     *
     * @return array{0: Version, 1: list<string>, 2: ?string}
     *
     * @throws FlowMadeMeanwhile when another made the flow since it was looked for; nothing is stored then
     */
    private function import(Plexus $plexus, array $file): array
    {
        // Asked here and held for the activation: a check that fails inside the transaction would abort it on PostgreSQL.
        Listener::migrated();

        return PlexusConfig::db()->transaction(function () use ($plexus, $file) {
            [$version, , $notes, $made] = SettingsAuthor::as('console', null, fn () => $plexus->importWith($file));
            if (! $made) {
                throw new FlowMadeMeanwhile;
            }

            try {
                $version->activate();
            } catch (CannotActivate $refused) {
                return [$version, $notes, $refused->getMessage()];
            }

            return [$version, $notes, null];
        }, 3);
    }

    /** @param list<string> $problems */
    private function refused(string $slug, array $problems): void
    {
        if (count($problems) === 1 && str_ends_with($problems[0], ': no tool is registered as "read_feed"')) {
            $this->line("{$slug}: left out until the tool read_feed is registered.");
            $this->line($problems[0]);
            $this->line('Register it where your application boots:');
            $this->line("  \\NeuroMomentum\\Plexus\\Facades\\Plexus::tool('read_feed', \\NeuroMomentum\\Plexus\\Tools\\ReadFeed::class, '1');");
            $this->line("Name the feed it reads, laravel, under 'feeds' in config/plexus.php. Then run plexus:examples again.");

            return;
        }

        $this->error("{$slug}: not imported.");
        foreach ($problems as $problem) {
            $this->error($problem);
        }
    }

    /** @param array<string, true> $brought by the slugs of the flows this run made */
    private function tryThem(array $brought): void
    {
        $lines = array_merge(...array_values(array_intersect_key(self::TRY_THEM, $brought)));
        if ($lines === []) {
            return;
        }

        $this->line('');
        $this->line('Try them:');
        foreach ($lines as $line) {
            $this->line("  {$line}");
        }
    }
}
