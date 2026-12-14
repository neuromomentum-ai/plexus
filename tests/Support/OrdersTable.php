<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The host's table `orders`, a temporary one: on MariaDB and MySQL making a lasting table commits the test's
 * transaction. It goes with the test and its rows; Schema::hasTable() and another session do not see it.
 */
trait OrdersTable
{
    private bool $ordersTableMade = false;

    /** Makes the table where this test has not made it yet. */
    private function makeOrdersTable(): void
    {
        if ($this->ordersTableMade) {
            return;
        }

        Schema::create('orders', function (Blueprint $table) {
            $table->temporary();
            $table->id();
            $table->string('status');
            $table->decimal('total');
            $table->text('note')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->float('rate')->nullable();
            $table->text('secret')->nullable();
            $table->timestamps();
        });
        $this->ordersTableMade = true;
    }
}
