<?php

namespace App\Http\Requests\Printing;

use App\Models\PrintJobItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePrintDesignRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'item_type' => ['required', 'string', Rule::in(PrintJobItem::ITEM_TYPES)],
            'item_name' => ['nullable', 'string', 'max:120'],
            'design_rate_kes' => ['required', 'numeric', 'min:0'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'active' => ['nullable', 'boolean'],
        ];
    }
}
