<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductDesign;
use App\Services\Costing\DesignPricing;
use App\Support\Production\Present;
use Illuminate\Http\Request;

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
        )]);
    }

    public function apply(Request $request, ProductDesign $design)
    {
        $data = $request->validate([
            'variation_ids' => ['present', 'array', 'max:200'],
            'variation_ids.*' => ['integer', 'distinct'],
            'approve' => ['required', 'boolean'],
        ]);
        abort_if($request->boolean('approve') && !$request->user()->can('designs.approve'), 403, 'This action is unauthorized.');

        $result = $this->pricing->apply($design, array_map('intval', $data['variation_ids']), $request->boolean('approve'), $request->user());

        return response()->json($result + ['design' => Present::design($design->refresh()->load('approver'))]);
    }
}
