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
        Schema::table('plexus_evaluation_results', function (Blueprint $table) {
            // The overrules of this play that were withdrawn, oldest first, each with who overruled it, when and why, and
            // who withdrew it and when; null when none was. The three overrul* columns say only what stands now.
            $table->json('overrule_history')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('plexus_evaluation_results', function (Blueprint $table) {
            $table->dropColumn('overrule_history');
        });
    }
};
