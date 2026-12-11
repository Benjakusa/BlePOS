<?php

namespace App\Http\Requests\Printing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class QuotePreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'deadline_at' => ['nullable', 'date'],
            'rush' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_type' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]*$/'],
            'items.*.custom_item_type' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]*$/'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.specs' => ['nullable', 'array'],
            'items.*.artwork_status' => ['nullable', 'string', Rule::in(['client_provided', 'design_needed', 'design_done', 'approved'])],
            'items.*.design_fee_kes' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
