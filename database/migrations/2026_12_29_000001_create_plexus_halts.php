<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The foreign keys of plexus_halts, each with the table it names. */
    private const KEYS = ['run_id' => 'plexus_runs', 'flow_id' => 'plexus_flows'];

    /** The indexes of plexus_halts; why each is there is said where the table is made. */
    private const INDEXES = [['run_id'], ['flow_id', 'taken_at']];

    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // Each part is asked first: MariaDB, MySQL and SQLite commit a schema change at once (MariaDB and MySQL one ALTER
        // for each key and index), and on PostgreSQL the record is written after the migration's transaction. So a start
        // killed in between leaves some of it there, unrecorded, and the next start runs this again and adds what is
        // missing.
        if (! Schema::hasTable('plexus_halts')) {
            $this->create();

            return;
        }

        $there = array_column(Schema::getForeignKeys('plexus_halts'), 'columns');
        $keys = array_filter(self::KEYS, fn (string $column) => ! in_array([$column], $there, true), ARRAY_FILTER_USE_KEY);
        if ($keys !== []) {
            Schema::table('plexus_halts', fn (Blueprint $table) => $this->addKeys($table, $keys));
        }

        // Asked by name and not by columns: MariaDB and MySQL make an index of their own for a foreign key, and drop it
        // once one of ours serves the key. By the name's end, since a host may have its tables' prefix put before it.
        $names = array_column(Schema::getIndexes('plexus_halts'), 'name');
        $indexes = array_filter(self::INDEXES, fn (array $columns) => array_filter($names, fn (string $name) => str_ends_with($name, 'plexus_halts_'.implode('_', $columns).'_index')) === []);
        if ($indexes !== []) {
            Schema::table('plexus_halts', fn (Blueprint $table) => $this->addIndexes($table, $indexes));
        }
    }

    /** One row for each time a run ended failed or was stopped, with what it needs to go on from there. */
    private function create(): void
    {
        Schema::create('plexus_halts', function (Blueprint $table) {
            $table->id();
            // Whose it is; the rows go with either.
            $table->foreignId('run_id');
            $table->foreignId('flow_id');
            // The code the run ended with, and when.
            $table->string('failure')->nullable();
            $table->timestamp('halted_at')->nullable();
            // Where the run goes on: a HaltPlace.
            $table->string('place', 16);
            // The step it goes on from, or the one that ended it.
            $table->string('node_id')->nullable();
            // The row of the failed or stopped step, null at a limit; and the last step row at the ending.
            $table->unsignedInteger('from_step')->nullable();
            $table->unsignedInteger('after_step')->default(0);
            // The answered or the stopped wait. No foreign key.
            $table->unsignedBigInteger('wait_id')->nullable();
            // The length of a stopped person's limit, and what the stopped wait showed.
            $table->unsignedInteger('limit_seconds')->nullable();
            $table->longText('shown')->nullable();
            // What the run held, to go on from; null once it is taken on.
            $table->json('context')->nullable();
            // How often a going on was asked for from this row.
            $table->unsignedInteger('turn')->default(0);
            // The last press, when the run was taken on, and who asked for the last one.
            $table->timestamp('went_on_at')->nullable();
            $table->timestamp('taken_at')->nullable();
            $table->string('by', 255)->nullable();

            $this->addKeys($table, self::KEYS);

            // A foreign key makes no index on PostgreSQL or SQLite: a run's rows, and a flow's rows by when taken on.
            $this->addIndexes($table, self::INDEXES);
        });
    }

    /** @param  array<string, string>  $keys  the table each column names */
    private function addKeys(Blueprint $table, array $keys): void
    {
        foreach ($keys as $column => $named) {
            $table->foreign($column)->references('id')->on($named)->cascadeOnDelete();
        }
    }

    /** @param  array<int, list<string>>  $indexes  the columns of each, named as Laravel names them */
    private function addIndexes(Blueprint $table, array $indexes): void
    {
        foreach ($indexes as $columns) {
            $table->index($columns);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_halts');
    }
};
