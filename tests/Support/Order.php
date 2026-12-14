<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/** A record of the host's application, on the host's default connection. {@see OrdersTable} makes its table. */
class Order extends Model
{
    protected $guarded = [];

    protected $casts = ['rate' => 'float', 'paid_at' => 'datetime'];
}
