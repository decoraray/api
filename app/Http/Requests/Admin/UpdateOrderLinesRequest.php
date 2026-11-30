<?php

namespace App\Http\Requests\Admin;

/** The full new line list of an order: lines with an `id` are kept, lines without one are new, the rest are removed. */
class UpdateOrderLinesRequest extends StoreOrderRequest
{
    protected function prepareForValidation()
    {
        // No phone here: only the lines and the money change.
    }

    public function rules()
    {
        return self::lineRules() + [
            'lines.*.id' => ['nullable', 'integer'],
            'shipping_price' => ['required', 'integer', 'min:0'],
            'discount_amount' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
