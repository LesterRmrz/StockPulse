<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Creating a purchase order, or editing one while it's still a draft. */
class PurchaseOrderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('is_active', true)],
            'expected_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            // decimal:0,2 = a number with at most 2 decimal places ("12.5" or "12.50")
            'items.*.unit_cost' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one product.',
            'items.*.product_id.distinct' => 'Each product can only appear once.',
            'items.*.quantity.min' => 'Each quantity must be at least 1.',
            'warehouse_id.exists' => 'Choose an active warehouse.',
        ];
    }
}
