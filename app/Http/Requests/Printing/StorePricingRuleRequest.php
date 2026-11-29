<?php

namespace App\Http\Requests\Printing;

use App\Models\PrintJobItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePricingRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'item_type' => ['required', 'string', Rule::in(PrintJobItem::ITEM_TYPES)],
            'pricing_model' => ['required', 'string', Rule::in(['per_sqm', 'per_unit', 'tiered'])],
            'base_rate_kes' => ['required', 'numeric', 'min:0'],
            'min_charge_kes' => ['nullable', 'numeric', 'min:0'],
            'design_fee_kes' => ['nullable', 'numeric', 'min:0'],
            'mounting_rate_kes' => ['nullable', 'numeric', 'min:0'],
            'rush_multiplier' => ['nullable', 'integer', 'min:10000', 'max:50000'],
            'rush_threshold_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'spec_modifiers_json' => ['nullable', 'string'],
            'finishing_rates_json' => ['nullable', 'string'],
            'tier_breaks_json' => ['nullable', 'string'],
            'active' => ['nullable', 'boolean'],
        ];
    }
}
