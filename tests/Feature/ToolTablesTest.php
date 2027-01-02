<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\ToolLimit;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\WithoutToolTablesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class ToolTablesTest extends TestCase
{
    use RefreshDatabase;
    use WithoutToolTablesMigration;

    /** @return list<array{list<string>, bool}> each index of the table as its columns and whether it is unique, sorted */
    private function indexesOf(string $table): array
    {
        $indexes = array_map(fn (array $index) => [$index['columns'], $index['unique']], Schema::getIndexes($table));
        sort($indexes);

        return $indexes;
    }

    /** @return list<array{list<string>, string, string}> each foreign key's columns, table and action, sorted */
    private function keysOf(string $table): array
    {
        $read = fn (array $key) => [$key['columns'], $key['foreign_table'], $key['on_delete']];
        $keys = array_map($read, Schema::getForeignKeys($table));
        sort($keys);

        return $keys;
    }

    private function playedRun(): Run
    {
        $file = (string) file_get_contents(__DIR__.'/../fixtures/decide.json');
        $version = $this->app->make(Plexus::class)->import(json_decode($file, true));

        return Run::query()->create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual',
            'status' => 'done', 'input' => [], 'started_at' => now(),
        ]);
    }

    // Fails without: the two tables with these columns, the unique name, the two indexes and the two foreign keys
    public function test_the_tools_tables_have_these_columns_indexes_and_keys(): void
    {
        $columns = fn (string $table) => array_column(Schema::getColumns($table), 'name');

        $this->assertSame(
            ['id', 'tool', 'most_calls', 'call_usd', 'evaluated', 'instead', 'actor', 'via', 'created_at', 'updated_at'],
            $columns('plexus_tool_limits'),
        );
        $this->assertSame([
            'id', 'run_id', 'step_id', 'tool', 'position', 'arguments', 'result', 'failed', 'refused', 'call_usd',
            'duration_ms', 'created_at',
        ], $columns('plexus_tool_calls'));
        $this->assertContains([['tool'], true], $this->indexesOf('plexus_tool_limits'));
        $this->assertContains([['run_id', 'tool'], false], $this->indexesOf('plexus_tool_calls'));
        $this->assertContains([['step_id'], false], $this->indexesOf('plexus_tool_calls'));
        $keys = [[['run_id'], 'plexus_runs', 'cascade'], [['step_id'], 'plexus_steps', 'cascade']];
        $this->assertSame($keys, $this->keysOf('plexus_tool_calls'));
    }

    // Fails without: a name kept by its bytes on MySQL and MariaDB, whose own collation refuses the second row
    public function test_two_names_that_differ_in_case_alone_are_two_tools(): void
    {
        foreach (['look_up', 'Look_up'] as $tool) {
            ToolLimit::query()->create(['tool' => $tool, 'most_calls' => 1, 'via' => 'code']);
        }

        $this->assertSame(1, ToolLimit::query()->where('tool', 'Look_up')->count());
    }

    // Fails without: the foreign keys' cascade, and the calls of a run and of a step read by their own ids
    public function test_the_calls_of_a_run_are_read_in_order_and_go_with_it(): void
    {
        $run = $this->playedRun();
        $step = $run->openStep(1, 'look', 'tool', []);
        foreach ([1, 2] as $position) {
            ToolCall::query()->create([
                'run_id' => $run->getKey(), 'step_id' => $step->getKey(), 'tool' => 'look_up', 'position' => $position,
                'arguments' => [], 'call_usd' => 0.002, 'created_at' => now(),
            ]);
        }

        $this->assertSame([1, 2], $run->toolCalls->pluck('position')->all());
        $this->assertSame([1, 2], $step->toolCalls->pluck('position')->all());
        $stored = (string) DB::table('plexus_tool_calls')->value('arguments');
        $this->assertSame('{}', $stored, 'No argument is an empty map.');

        $run->delete();

        $this->assertSame(0, ToolCall::query()->count());
    }

    // Fails without: migrated() asking for the table, or a migration that runs again after a kill between its parts
    public function test_the_migrations_add_two_tables_and_run_again_after_a_kill(): void
    {
        $others = ['plexus_runs', 'plexus_steps', 'plexus_options', 'plexus_option_changes'];
        $shape = fn () => array_map(fn (string $of) => [Schema::getColumns($of), Schema::getIndexes($of)], $others);
        $made = fn () => [
            $this->indexesOf('plexus_tool_limits'), $this->indexesOf('plexus_tool_calls'),
            $this->keysOf('plexus_tool_calls'),
        ];
        $there = [ToolLimit::migrated(), ToolCall::migrated()];
        $with = $shape();
        $whole = $made();

        [$gone, $without, $mended] = $this->withoutToolTablesMigration(function () use ($shape, $made) {
            $gone = [ToolLimit::migrated(), ToolCall::migrated()];
            $without = $shape();
            $this->toolLimitsMigration()->up();
            $this->toolCallsMigration()->up();
            Schema::table('plexus_tool_limits', fn ($table) => $table->dropUnique(['tool']));
            Schema::table('plexus_tool_calls', function ($table) {
                $table->dropForeign(['run_id']);
                $table->dropForeign(['step_id']);
            });
            Schema::table('plexus_tool_calls', function ($table) {
                $table->dropIndex(['run_id', 'tool']);
                $table->dropIndex(['step_id']);
            });
            $this->toolLimitsMigration()->up();
            $this->toolCallsMigration()->up();

            return [$gone, $without, $made()];
        });

        $this->assertSame([true, true], $there);
        $this->assertSame([false, false], $gone);
        $this->assertSame($with, $without, 'The migrations touched another table.');
        $this->assertSame($whole, $mended);
    }
}
