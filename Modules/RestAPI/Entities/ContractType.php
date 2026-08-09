<?php

namespace Modules\RestAPI\Entities;

use App\Observers\ContractTypeObserver;

class ContractType extends \App\Models\ContractType
{
    // region Properties

    protected $table = 'contract_types';

    protected $default = [
        'id',
        'name',
    ];

    protected $guarded = [
        'id',
    ];

    protected $filterable = [
        'id',
        'name',
    ];

    //endregion

    //region Boot
    protected static function booted()
    {
        parent::booted();
        static::observe(ContractTypeObserver::class);
    }
}
