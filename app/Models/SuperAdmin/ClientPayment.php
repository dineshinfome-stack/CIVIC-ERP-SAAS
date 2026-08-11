<?php

namespace App\Models\SuperAdmin;

use App\Models\Invoice;
use App\Models\BaseModel;

class ClientPayment extends BaseModel
{

    protected $table = 'payments';

    protected $dates = ['paid_on'];

    protected $casts = [
        'paid_on' => 'datetime',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

}
