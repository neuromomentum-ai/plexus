<?php

namespace NeuroMomentum\Plexus\Tools;

use NeuroMomentum\Plexus\Models\ToolLimit;
use Throwable;

/**
 * What stands over the calls of each tool, as set on the dashboard. Scoped: the rows are read once a request or a
 * queued job. Without the table no tool has a limit of its own. When the read, or the question whether the table is
 * there, throws (reported), the limits are unread() for that request or job, and no tool is called under them: a cap,
 * a price or a tool kept out of evaluations may stand in the rows that could not be read.
 */
final class ToolLimits
{
    /** A tool with nothing set. */
    public const NONE = ['most_calls' => null, 'call_usd' => null, 'evaluated' => true, 'instead' => null];

    /** @var array<string, ToolLimit>|null */
    private ?array $rows = null;

    private bool $unread = false;

    /** @return array{most_calls: ?int, call_usd: ?float, evaluated: bool, instead: ?string} */
    public function of(string $tool): array
    {
        $row = $this->all()[$tool] ?? null;

        return $row === null ? self::NONE : self::said($row);
    }

    /** @return array{most_calls: ?int, call_usd: ?float, evaluated: bool, instead: ?string} */
    public static function said(ToolLimit $row): array
    {
        return [
            'most_calls' => $row->most_calls,
            'call_usd' => $row->call_usd === null ? null : (float) $row->call_usd,
            'evaluated' => $row->evaluated,
            'instead' => $row->instead,
        ];
    }

    /** Whether the table is there and its rows could not be read. */
    public function unread(): bool
    {
        $this->all();

        return $this->unread;
    }

    /**
     * Whether the table is there after all, asked of the schema once more: migrated() answers no for a schema that
     * could not be asked too, and then the limits are unread, not absent.
     */
    private function thereAskedAgain(): bool
    {
        try {
            $row = new ToolLimit;

            return $row->getConnection()->getSchemaBuilder()->hasTable($row->getTable());
        } catch (Throwable $unasked) {
            report($unasked);
            $this->unread = true;

            return false;
        }
    }

    /** @return array<string, ToolLimit> by the tool's name */
    public function all(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        // The schema is asked first: a failed statement aborts PostgreSQL's transaction, and the run's may be open.
        if (! ToolLimit::migrated() && ! $this->thereAskedAgain()) {
            return $this->rows = [];
        }

        try {
            return $this->rows = ToolLimit::query()->orderBy('id')->get()->keyBy('tool')->all();
        } catch (Throwable $unread) {
            report($unread);
            $this->unread = true;

            return $this->rows = [];
        }
    }
}
