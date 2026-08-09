<?php

namespace Modules\RestAPI\Entities;

use App\Observers\CurrencyObserver;

class Currency extends \App\Models\Currency
{
    // region Properties

    protected $table = 'currencies';

    protected $default = [
        'id',
        'company_id',
    ];

    protected static function booted()
    {
        parent::booted();
        static::observe(CurrencyObserver::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }
}
