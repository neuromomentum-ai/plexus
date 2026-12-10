<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // The dashboard counts the runs of the flows it lists by flow and by trigger, with the failed ones apart. With
        // this index that count is answered from the index and reads no run row. It alters no column and no row.
        // The index is made before this migration is recorded: MariaDB, MySQL and SQLite commit a schema change at
        // once, and on PostgreSQL the record is written after the migration's transaction. So a start killed in
        // between leaves the index there and the next start runs this again: hence the guard.
        if (! Schema::hasIndex('plexus_runs', 'plexus_runs_flow_trigger_status_index')) {
            Schema::table('plexus_runs', function (Blueprint $table) {
                $table->index(['flow_id', 'triggered_by', 'status'], 'plexus_runs_flow_trigger_status_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('plexus_runs', 'plexus_runs_flow_trigger_status_index')) {
            Schema::table('plexus_runs', function (Blueprint $table) {
                $table->dropIndex('plexus_runs_flow_trigger_status_index');
            });
        }
    }
};
