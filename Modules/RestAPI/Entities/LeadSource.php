<?php

namespace Modules\RestAPI\Entities;

use App\Observers\LeadSourceObserver;

class LeadSource extends \App\Models\LeadSource
{
    protected $fillable = ['type'];

    protected $default = ['id', 'type'];

    protected $filterable = ['type'];

    protected static function booted()
    {
        parent::booted();
        static::observe(LeadSourceObserver::class);
    }
}
