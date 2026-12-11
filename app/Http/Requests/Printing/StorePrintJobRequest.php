<?php

namespace App\Http\Requests\Printing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePrintJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'client_id' => ['nullable', 'integer'],
            'client_name' => ['required_without:client_id', 'nullable', 'string', 'max:255'],
            'client_phone' => ['required_without:client_id', 'nullable', 'string', 'max:20'],
            'client_email' => ['nullable', 'email', 'max:255'],
            'client_company' => ['nullable', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'deadline_at' => ['nullable', 'date'],
            'rush' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_type' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]*$/'],
            'items.*.custom_item_type' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]*$/'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.specs' => ['nullable', 'array'],
            'items.*.artwork_status' => ['nullable', 'string', Rule::in(['client_provided', 'design_needed', 'design_done', 'approved'])],
            'items.*.design_fee_kes' => ['nullable', 'numeric', 'min:0'],
            // Server-side price enforcement: reject any client-supplied prices
            'items.*.unit_price' => ['prohibited'],
            'items.*.line_total' => ['prohibited'],
            'quoted_total' => ['prohibited'],
        ];
    }
}
