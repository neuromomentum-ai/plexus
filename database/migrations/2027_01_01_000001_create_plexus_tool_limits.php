<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // Each part is asked first: on MySQL and MariaDB the table and its index are statements of their own, and a
        // start killed between them leaves the migration to run again.
        if (! Schema::hasTable('plexus_tool_limits')) {
            // What stands over every call of a tool, one row a tool that has a limit, a price or a say on evaluations.
            Schema::create('plexus_tool_limits', function (Blueprint $table) {
                $table->id();
                // Two names that differ in case alone are two tools, so the column is compared by its bytes.
                $tool = $table->string('tool', 255);
                if (in_array(DB::connection($this->getConnection())->getDriverName(), ['mysql', 'mariadb'], true)) {
                    $tool->collation('utf8mb4_bin');
                }
                $table->unsignedInteger('most_calls')->nullable();
                $table->decimal('call_usd', 12, 6)->nullable();
                $table->boolean('evaluated')->default(true);
                // What its step is given while an evaluation does not call the tool.
                $table->mediumText('instead')->nullable();
                // Who set it: the dashboard's actor, cut to 191 characters; null from the console and from code.
                $table->string('actor', 191)->nullable();
                // How it was set: dashboard, console or code.
                $table->string('via', 16);
                $table->timestamps();
            });
        }
        if (! Schema::hasIndex('plexus_tool_limits', ['tool'], 'unique')) {
            Schema::table('plexus_tool_limits', fn (Blueprint $table) => $table->unique('tool'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_tool_limits');
    }
};
