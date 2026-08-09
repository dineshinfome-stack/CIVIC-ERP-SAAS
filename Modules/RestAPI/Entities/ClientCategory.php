<?php

namespace Modules\RestAPI\Entities;

use App\Observers\ClientCategoryObserver;

class ClientCategory extends \App\Models\ClientCategory
{
    protected $fillable = ['category_name'];

    protected $default = ['id', 'category_name'];

    protected $guarded = ['id'];

    protected $filterable = ['category_name'];

    protected static function booted()
    {
        parent::booted();
        static::observe(ClientCategoryObserver::class);
    }
}
