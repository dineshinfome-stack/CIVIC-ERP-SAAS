<?php

namespace Modules\RestAPI\Entities;

use App\Observers\DesignationObserver;

class Designation extends \App\Models\Designation
{
    protected $table = 'designations';

    protected $default = [
        'id',
        'name',
    ];

    protected $guarded = [
        'id',
        'created_at',
        'updated_at',
    ];

    protected $filterable = [
        'id',
        'team_name',
    ];

    protected static function booted()
    {
        parent::booted();
        static::observe(DesignationObserver::class);
    }
}
