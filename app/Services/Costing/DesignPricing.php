<?php

namespace App\Services\Costing;

use App\Models\Product;
use App\Models\ProductDesign;
use App\Models\User;
use App\Models\Variation;
use App\Services\Production\DesignService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a design's variations sell for against what the design suggests, and putting the suggestions on the site,
 * optionally together with approving the design. A price changes only here or through the per-variation apply, on
 * the owner's say-so. Only for users with `costs.view`; callers check.
 */
class DesignPricing
{
    public function __construct(private VariationEstimate $estimate, private DesignService $designs)
    {
    }

    /** One row per variation built from the design: {variation: {id, size, color}, material, price, estimated_cost, suggested_price, margin, incomplete, missing, sheets}. */
    public function rows(ProductDesign $design): array
    {
        return $this->estimate->forDesigns(new EloquentCollection([$design]))[$design->id];
    }

    /**
     * Sets the chosen variations' prices to their current suggestions and, when `$approve`, approves the design (an
     * existing approval is kept). The approval and the prices stand or fall together. Variations without a suggestion
     * are skipped; a price already at its suggestion is reported but not written.
     *
     * @param  int[]  $variationIds
     * @return array{applied: array<int, array{variation_id: int, from: int, to: int}>, skipped: array<int, array{variation_id: int, reason: string}>}
     *
     * @throws ValidationException when a variation is not built from the design
     */
    public function apply(ProductDesign $design, array $variationIds, bool $approve, ?User $user): array
    {
        $rows = collect($this->rows($design))->keyBy('variation.id');
        if ($foreign = array_values(array_diff($variationIds, $rows->keys()->all()))) {
            throw ValidationException::withMessages(['variation_ids' => ['این تنوع‌ها از این طرح ساخته نمی‌شوند: ' . implode('، ', $foreign)]]);
        }

        $changed = [];
        $result = DB::transaction(function () use ($design, $variationIds, $approve, $user, $rows, &$changed) {
            if ($approve && !$design->isApproved()) {
                $this->designs->setApproved($design, true, $user);
            }

            $applied = [];
            $skipped = [];
            foreach ($variationIds as $id) {
                $to = $rows[$id]['suggested_price'];
                if ($to === null) {
                    $skipped[] = ['variation_id' => $id, 'reason' => 'no_suggestion'];
                    continue;
                }
                $variation = Variation::lockForUpdate()->findOrFail($id);
                $from = (int) $variation->price;
                if ($from !== $to) {
                    $variation->update(['price' => $to]);
                    $changed[$variation->product_id] = true;
                }
                $applied[] = ['variation_id' => $id, 'from' => $from, 'to' => $to];
            }

            return ['applied' => $applied, 'skipped' => $skipped];
        });

        // After the commit: this re-indexes the product in search, which must not hold the transaction open.
        Product::whereIn('id', array_keys($changed))->get()->each->updateAveragePrice();

        return $result;
    }
}
