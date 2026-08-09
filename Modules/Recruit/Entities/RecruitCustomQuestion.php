<?php

namespace Modules\Recruit\Entities;

use App\Models\BaseModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\HasCompany;

class RecruitCustomQuestion extends BaseModel
{
    use HasFactory, HasCompany;

    protected $guarded = ['id'];

    protected $fillable = [];
}
