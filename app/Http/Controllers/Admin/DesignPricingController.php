<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductDesign;
use App\Services\Costing\DesignPricing;
use App\Support\Production\Present;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** A design's variation prices against its suggestions (costs.view), and putting them on the site, optionally while approving it. */
class DesignPricingController extends Controller
{
    public function __construct(private DesignPricing $pricing)
    {
    }

    public function show(Request $request, ProductDesign $design)
    {
        return response()->json(['data' => array_map(
            fn (array $row) => $request->user()->can('prices.view') ? $row : array_diff_key($row, ['price' => 1, 'margin' => 1]),
            $this->pricing->rows($design),
        ), 'design_price' => $this->pricing->designPrice($design)]);
    }

    public function apply(Request $request, ProductDesign $design)
    {
        $data = $request->validate([
            'variation_ids' => ['present', 'array', 'max:200'],
            'variation_ids.*' => ['integer', 'distinct'],
            'approve' => ['required', 'boolean'],
            // Only for variations that should not get their own suggestion; each must also be in variation_ids.
            'choices' => ['sometimes', 'array', 'max:200'],
            'choices.*.variation_id' => ['required', 'integer', 'distinct'],
            'choices.*.source' => ['required', 'string', Rule::in([DesignPricing::SOURCE_OWN, DesignPricing::SOURCE_DESIGN, DesignPricing::SOURCE_CUSTOM])],
            'choices.*.price' => ['required_if:choices.*.source,custom', 'nullable', 'integer', 'min:1', 'max:2000000000'],
        ], [
            'choices.*.price.*' => 'قیمت دلخواه باید یک عدد صحیح بزرگ‌تر از صفر به تومان باشد.',
        ]);
        abort_if($request->boolean('approve') && !$request->user()->can('designs.approve'), 403, 'This action is unauthorized.');

        $ids = array_map('intval', $data['variation_ids']);
        $choices = collect($data['choices'] ?? [])->keyBy(fn (array $c) => (int) $c['variation_id'])->all();
        if (array_diff(array_keys($choices), $ids)) {
            throw ValidationException::withMessages(['choices' => ['برای تنوعی که انتخاب نشده قیمت فرستاده شده است.']]);
        }
        // A typed amount is a manual price edit, not a suggestion.
        abort_if(in_array(DesignPricing::SOURCE_CUSTOM, array_column($choices, 'source'), true) && !$request->user()->can('prices.edit'), 403, 'This action is unauthorized.');

        $result = $this->pricing->apply($design, $ids, $request->boolean('approve'), $request->user(), $choices);

        return response()->json($result + ['design' => Present::design($design->refresh()->load('approver'))]);
    }
}
