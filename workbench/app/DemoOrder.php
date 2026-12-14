<?php

namespace Workbench\App;

use Illuminate\Database\Eloquent\Model;

/** For the demo only: an order of a shop, which the provider registers as the record `orders`. */
class DemoOrder extends Model
{
    protected $table = 'demo_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['total' => 'float'];
    }
}
