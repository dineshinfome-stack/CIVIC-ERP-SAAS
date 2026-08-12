<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWarehouseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $warehouseId = $this->route('warehouse');

        return [
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('warehouses', 'code')
                    ->where('company_id', company()->id)
                    ->when($warehouseId, fn ($rule) => $rule->ignore($warehouseId)),
            ],
            'name' => ['required', 'string', 'max:191'],
            'address_line' => ['nullable', 'string', 'max:255'],
        ];
    }
}
