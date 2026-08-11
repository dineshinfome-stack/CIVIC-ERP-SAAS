<?php

namespace App\Models;

use App\Traits\HasCompany;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md): see the
 * 2026_08_11_100001 migration's docblock for the full rationale.
 */
class IdempotencyKey extends BaseModel
{
    use HasCompany;

    protected $guarded = ['id'];

    protected $casts = [
        'response' => 'array',
    ];
}
