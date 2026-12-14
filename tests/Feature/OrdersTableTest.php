<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\OrdersTable;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The host's table of the tests leaves nothing of one test to another, on every database. */
class OrdersTableTest extends TestCase
{
    use OrdersTable;
    use RefreshDatabase;

    // Fails without: temporary() in makeOrdersTable(), on MariaDB and MySQL
    #[DataProvider('turns')]
    public function test_an_order_made_in_one_test_is_gone_in_the_next(): void
    {
        Flow::create(['slug' => 'before', 'name' => 'Written before the table is made']);
        $this->makeOrdersTable();
        $this->makeOrdersTable();

        $this->assertSame([1, 0], [Flow::count(), Order::count()]);

        Order::create(['status' => 'paid', 'total' => 12.5]);
        $this->assertTrue(DB::connection()->getPdo()->inTransaction(), 'The table is made inside the transaction the test is rolled back by.');
    }

    public static function turns(): array
    {
        return ['in one test' => [], 'in the next' => []];
    }
}
