<?php

namespace App\Services\Costing;

use App\Models\Product;
use App\Models\ProductDesign;
use App\Models\User;
use App\Models\Variation;
use App\Services\Production\DesignEstimate;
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
    /** Where a chosen variation's new price comes from: its own suggestion, the design's, or a typed amount. */
    public const SOURCE_OWN = 'own';
    public const SOURCE_DESIGN = 'design';
    public const SOURCE_CUSTOM = 'custom';

    public function __construct(
        private VariationEstimate $estimate,
        private DesignService $designs,
        private DesignEstimate $designEstimate,
        private SuggestedPrice $suggested,
    ) {
    }

    /** The saved design's own suggested price, on the sheets it is drawn with; null when it costs nothing. */
    public function designPrice(ProductDesign $design): ?int
    {
        return $this->suggested->for($this->designEstimate->forDesign($design));
    }

    /** One row per variation built from the design: {variation: {id, size, color}, material, price, estimated_cost, suggested_price, margin, incomplete, missing, sheets}. */
    public function rows(ProductDesign $design): array
    {
        return $this->estimate->forDesigns(new EloquentCollection([$design]))[$design->id];
    }

    /**
     * Sets the chosen variations' prices and, when `$approve`, approves the design (an existing approval is kept).
     * A variation gets its own current suggestion unless `$choices` names another source for it. The approval and the
     * prices stand or fall together. Variations whose source has no price are skipped; a price that would not change
     * is reported but not written.
     *
     * @param  int[]  $variationIds
     * @param  array<int, array{source: string, price?: ?int}>  $choices  keyed by variation id
     * @return array{applied: array<int, array{variation_id: int, from: int, to: int}>, skipped: array<int, array{variation_id: int, reason: string}>}
     *
     * @throws ValidationException when a variation is not built from the design
     */
    public function apply(ProductDesign $design, array $variationIds, bool $approve, ?User $user, array $choices = []): array
    {
        $rows = collect($this->rows($design))->keyBy('variation.id');
        if ($foreign = array_values(array_diff($variationIds, $rows->keys()->all()))) {
            throw ValidationException::withMessages(['variation_ids' => ['این تنوع‌ها از این طرح ساخته نمی‌شوند: ' . implode('، ', $foreign)]]);
        }

        $designPrice = in_array(self::SOURCE_DESIGN, array_column($choices, 'source'), true) ? $this->designPrice($design) : null;

        $changed = [];
        $result = DB::transaction(function () use ($design, $variationIds, $approve, $user, $rows, $choices, $designPrice, &$changed) {
            if ($approve && !$design->isApproved()) {
                $this->designs->setApproved($design, true, $user);
            }

            $applied = [];
            $skipped = [];
            foreach ($variationIds as $id) {
                $to = match ($choices[$id]['source'] ?? self::SOURCE_OWN) {
                    self::SOURCE_DESIGN => $designPrice,
                    self::SOURCE_CUSTOM => (int) $choices[$id]['price'],
                    default => $rows[$id]['suggested_price'],
                };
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
