<?php

namespace App\Http\Requests;

use App\Enums\SalesChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Placing a sales order. Prices are NOT accepted from the browser: the service
 * copies them from the product, so nobody can send their own price.
 */
class OrderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('is_active', true)],
            'channel' => ['required', Rule::enum(SalesChannel::class)],
            'paid' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            // Inactive products are no longer sold (that's what "inactive" means)
            'items.*.product_id' => [
                'required', 'integer', 'distinct',
                Rule::exists('products', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one product.',
            'items.*.product_id.distinct' => 'Each product can only appear once.',
            'items.*.product_id.exists' => 'This product is inactive or no longer exists.',
            'items.*.quantity.min' => 'Each quantity must be at least 1.',
            'warehouse_id.exists' => 'Choose an active warehouse.',
        ];
    }
}
