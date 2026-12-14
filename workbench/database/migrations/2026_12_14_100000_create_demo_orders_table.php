<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The table of Workbench\App\DemoOrder. A migration and not the seeder's: on MariaDB and MySQL a table made commits the transaction of the test that seeds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_orders', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('new');
            $table->decimal('total', 10, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_orders');
    }
};
