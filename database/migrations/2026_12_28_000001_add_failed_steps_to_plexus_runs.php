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
        // Asked first: MariaDB, MySQL and SQLite commit a schema change at once, so a start killed after it leaves the
        // column there, unrecorded, and the next start runs this again.
        if (! Schema::hasColumn('plexus_runs', 'failed_steps')) {
            Schema::table('plexus_runs', function (Blueprint $table) {
                // How many of the run's steps failed and were left by their port `error`.
                $table->unsignedInteger('failed_steps')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('plexus_runs', 'failed_steps')) {
            Schema::table('plexus_runs', fn (Blueprint $table) => $table->dropColumn('failed_steps'));
        }
    }
};
