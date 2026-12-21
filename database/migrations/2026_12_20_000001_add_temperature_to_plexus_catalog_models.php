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
        if (! Schema::hasColumn('plexus_catalog_models', 'temperature')) {
            Schema::table('plexus_catalog_models', function (Blueprint $table) {
                // The highest temperature the model takes, set here; null when none is set.
                $table->decimal('temperature', 3, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('plexus_catalog_models', 'temperature')) {
            Schema::table('plexus_catalog_models', fn (Blueprint $table) => $table->dropColumn('temperature'));
        }
    }
};
