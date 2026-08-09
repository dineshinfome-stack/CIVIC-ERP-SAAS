<?php

namespace Modules\RestAPI\Entities;

use App\Observers\SubTaskObserver;

class SubTask extends \App\Models\SubTask
{
    // region Properties

    protected $table = 'sub_tasks';

    protected $default = [
        'id',
        'title',
        'due_date',
        'status',
    ];

    protected $hidden = [
    ];

    protected $guarded = [
        'id',
        'task_id',
    ];

    protected $filterable = [
        'id',
        'title',
        'status',
    ];

    protected static function booted()
    {
        parent::booted();
        static::observe(SubTaskObserver::class);
    }
}
