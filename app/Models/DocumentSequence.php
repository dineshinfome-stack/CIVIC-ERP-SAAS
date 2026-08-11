<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * The row-locked allocation state behind App\Services\DocumentNumberService.
 * See docs/erp/phase-a/numbering-design.md. Not intended to be queried or
 * written to directly outside that service - go through allocate() instead.
 */
class DocumentSequence extends Model
{
    use HasCompany;

    protected $table = 'document_sequences';

    protected $guarded = ['id'];
}
