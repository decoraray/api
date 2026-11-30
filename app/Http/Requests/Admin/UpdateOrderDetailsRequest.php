<?php

namespace App\Http\Requests\Admin;

use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;

class UpdateOrderDetailsRequest extends FormRequest
{
    public function authorize()
    {
        return true; // gated by the orders.create permission middleware
    }

    protected function prepareForValidation()
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => Phone::normalize($this->input('phone'))]);
        }
    }

    public function rules()
    {
        // A website order may carry a number in another shape; it only has to be valid once someone changes it.
        $order = $this->route('order');
        $unchanged = $order && $this->input('phone') === Phone::normalize($order->phone);

        return [
            'address' => ['required', 'string', 'max:1000'],
            'city' => ['sometimes', 'nullable', 'string', 'max:255'],
            'county' => ['sometimes', 'nullable', 'string', 'max:255'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'phone' => array_merge(['required', 'string', 'max:20'], $unchanged ? [] : ['regex:/^0\d{10}$/']),
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    protected function failedValidation(\Illuminate\Contracts\Validation\Validator $validator)
    {
        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
            'message' => 'The given data was invalid.',
            'errors' => $validator->errors(),
        ], 422));
    }
}
