<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductInventorySettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tracking_mode' => ['required', Rule::in(['none', 'quantity_only', 'batch', 'serial'])],
            // Batch/serial tracking modes are schema-ready only in Phase
            // 1A (docs/erp/phase-1/proposed-architecture.md §14 scope) -
            // no batch/serial UI or posting exists yet, so this request
            // does not let a user select them until Phase 1D.
            'inventory_unit_id' => ['required_unless:tracking_mode,none', 'nullable', 'integer'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'default_warehouse_id' => ['nullable', 'integer'],
            'negative_stock_policy' => ['required', Rule::in(['inherit_company', 'block', 'allow'])],
        ];
    }
}
