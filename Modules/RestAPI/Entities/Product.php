<?php

namespace Modules\RestAPI\Entities;

use App\Observers\ProductObserver;

class Product extends \App\Models\Product
{
    // region Properties

    protected $table = 'products';

    protected $default = [
        'id',
        'name',
        'description',
        'price',
        'taxes',
    ];

    protected $filterable = [
        'id',
        'name',
        'description',
        'price',
        'taxes',
    ];

    protected static function booted()
    {
        parent::booted();
        static::observe(ProductObserver::class);
    }
}
