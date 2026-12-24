<?php

namespace Workbench\App;

use Illuminate\Database\Eloquent\Model;

/** For the demo only: a product of a shop, which the provider registers as the record `products`. */
class DemoProduct extends Model
{
    protected $table = 'demo_products';

    protected $guarded = [];
}
