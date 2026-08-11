<?php

namespace App\Http\Requests;

use App\Traits\CustomFieldsRequestTrait;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEstimate extends FormRequest
{
    use CustomFieldsRequestTrait;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Phase A.1 (docs/erp/phase-a1/estimate-numbering-audit.md): number_mode is
     * the explicit automatic/manual contract - is_numeric($estimate_number) is
     * no longer used to infer intent, since the field is editable and a user
     * can legitimately type a plain numeric MANUAL value (that used to be
     * indistinguishable from "the untouched auto-suggestion").
     *
     * Defaulted here, not required from every caller, so this shared
     * FormRequest (used by both store() and update()) needs no Blade changes
     * on the update/edit side: an update request (detected via
     * $this->route('estimate'), the same signal the pre-existing unique-rule
     * exclusion already used) defaults to 'manual', preserving update()'s
     * exact original, always-verbatim behavior. A create request with no
     * explicit number_mode (defense in depth - the real create form always
     * sends one) defaults to 'automatic', the new safe default.
     */
    protected function prepareForValidation()
    {
        if (!$this->filled('number_mode')) {
            /** @phpstan-ignore-next-line */
            $this->merge(['number_mode' => $this->route('estimate') ? 'manual' : 'automatic']);
        }

        if ($this->number_mode === 'manual' && $this->estimate_number && is_numeric($this->estimate_number)) {
            $this->merge([
                'estimate_number' => \App\Helper\NumberFormat::estimate($this->estimate_number),
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $rules = [
            'number_mode' => 'required|in:automatic,manual',
            'client_id' => 'required',
            'valid_till' => 'required',
            'sub_total' => 'required',
            'total' => 'required',
            'currency_id' => 'required'
        ];

        // In automatic mode, whatever the client submitted for estimate_number
        // (typically a stale GET-time suggestion) is never trusted as
        // allocation authority and is ignored entirely by the controller - so
        // it must not be validated as required/unique either; validating it
        // here would reject a submission over a value nobody is going to use.
        if ($this->number_mode === 'manual') {
            $rules['estimate_number'] = [
                'required',
                /** @phpstan-ignore-next-line */
                Rule::unique('estimates')->where('company_id', company()->id)
                    ->when($this->route('estimate'), function ($q) {
                        /** @phpstan-ignore-next-line */
                        $q->where('id', '<>', $this->route('estimate'));
                    })
            ];
        }

        $rules = $this->customFieldRules($rules);

        return $rules;
    }

    public function attributes()
    {
        $attributes = [];

        $attributes = $this->customFieldsAttributes($attributes);

        return $attributes;
    }

    public function messages()
    {
        return [
            'client_id.required' => __('modules.projects.selectClient')
        ];
    }

}
