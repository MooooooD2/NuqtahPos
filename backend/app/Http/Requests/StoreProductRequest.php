<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        // Warehouse managers need add_product; cashiers can quick-add from the POS (view_pos).
        return $user->can('add_product') || $user->can('view_pos');
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('name')) {
            $this->merge(['name' => strip_tags($this->name)]);
        }
        // Price is optional at creation (e.g. product added from a barcode scan) — default to 0
        if (! $this->filled('price')) {
            $this->merge(['price' => 0]);
        }
        if ($this->has('description')) {
            $this->merge(['description' => strip_tags((string) $this->description)]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0|max:9999999',
            'wholesale_price' => 'nullable|numeric|min:0|max:9999999',
            'vip_price' => 'nullable|numeric|min:0|max:9999999',
            'cost_price' => 'nullable|numeric|min:0|max:9999999',
            'min_stock' => 'nullable|integer|min:0|max:999999',
            'reorder_point' => 'nullable|integer|min:0|max:999999',
            'reorder_qty' => 'nullable|integer|min:0|max:999999',
            'barcode' => 'nullable|string|max:100|unique:products,barcode',
            'category' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:15000', // TEXT column = 65,535 bytes; 15k chars is safe even at 4 bytes/char
            'supplier' => 'nullable|string|max:255',
            'unit_id' => 'nullable|integer|exists:units,id',
            'tax_category_id' => 'nullable|integer|exists:tax_categories,id',
            'track_batches' => 'nullable|boolean',
            'initial_quantity' => 'nullable|integer|min:0|max:999999',
            'warehouse_id' => 'nullable|integer|exists:warehouses,id',
        ];
    }
}
