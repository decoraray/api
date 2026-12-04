<?php

namespace App\Services\Costing;

use App\Models\CostAdder;
use App\Models\Material;
use App\Models\ProductDesign;
use App\Models\StockItem;
use App\Models\Variation;
use App\Services\Production\CuttingListService;
use App\Services\Production\DesignEstimate;
use App\Services\Production\MaterialBuild;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * What one unit of a variation costs to build, and the price that suggests: its design (else the product default)
 * built in its material, priced like a design. Nothing is stored, so it follows today's sheet prices. Only for users
 * with `costs.view`; callers check.
 */
class VariationEstimate
{
    public function __construct(
        private DesignEstimate $estimate,
        private SuggestedPrice $pricing,
        private MaterialBuild $build,
        private CuttingListService $cutting,
    ) {
    }

    public function forVariation(Variation $variation): array
    {
        return $this->forVariations(new EloquentCollection([$variation]))[$variation->id];
    }

    /**
     * Estimates for many variations with a fixed number of queries.
     *
     * `$forced` builds every variation from that design instead of resolving each one's own. `$shared` is the
     * stock sheets, adder unit costs and price settings already read by `shared()`, so a caller costing many designs
     * reads them once.
     *
     * @return array<int, array> keyed by variation id
     */
    public function forVariations(EloquentCollection $variations, ?ProductDesign $forced = null, ?array $shared = null): array
    {
        $variations->loadMissing(['material', 'design', 'color:id,name']);
        $defaults = $forced ? collect() : ProductDesign::whereIn('product_id', $variations->pluck('product_id')->unique()->all())
            ->where('is_default', true)->get()->keyBy('product_id');

        $designs = new EloquentCollection();
        $chosen = [];
        foreach ($variations as $variation) {
            $design = $forced ?? $variation->design ?? $defaults->get($variation->product_id);
            $chosen[$variation->id] = $design;
            if ($design && !$designs->contains($design)) {
                $designs->push($design);
            }
        }
        $designs->loadMissing(['parts', 'bomLines', 'adders']);

        ['sheets' => $sheets, 'unitCosts' => $unitCosts, 'multiplier' => $multiplier, 'rounding' => $rounding] = $shared ?? $this->shared();

        $out = [];
        foreach ($variations as $variation) {
            $design = $chosen[$variation->id] ? $designs->find($chosen[$variation->id]->id) : null;
            $price = (int) $variation->price ?: null;
            $base = [
                'variation_id' => $variation->id,
                'design' => $design ? ['id' => $design->id, 'name' => $design->name] : null,
                'material' => $variation->material ? ['id' => $variation->material->id, 'name' => $variation->material->name] : null,
                'price' => $price,
            ];
            if (!$design) {
                $out[$variation->id] = $base + [
                    'sheets' => [], 'estimated_cost' => null, 'suggested_price' => null, 'margin' => null,
                    'incomplete' => false, 'missing' => [],
                ];
                continue;
            }

            [$lines, $swaps] = $this->lines($design, $variation->material, $sheets);
            $adders = $design->adders->map(fn ($a) => ['cost_adder_id' => $a->cost_adder_id, 'quantity' => $a->quantity])->all();
            $costs = $this->estimate->costsUsing($lines, $adders, $sheets, $unitCosts);

            $out[$variation->id] = $base + [
                'sheets' => $swaps,
                'estimated_cost' => $costs['total'],
                'suggested_price' => $this->pricing->for($costs['total'], $multiplier, $rounding),
                'margin' => $costs['total'] > 0 ? SuggestedPrice::margin($price, $costs['total']) : null,
                'incomplete' => $costs['missing'] !== [],
                'missing' => $costs['missing'],
            ];
        }

        return $out;
    }

    /**
     * The variations built from each of the designs (see ProductDesign::builtVariations), costed from that design in
     * their own material, with a fixed number of queries however many designs there are. Each row is the variation
     * ({id, size, color}) beside its estimate, as the design page lists them.
     *
     * @return array<int, array<int, array>> design id => rows in variation order
     */
    public function forDesigns(EloquentCollection $designs): array
    {
        if ($designs->isEmpty()) {
            return [];
        }
        $designs->loadMissing(['parts', 'bomLines', 'adders']);
        $variations = Variation::whereIn('product_id', $designs->pluck('product_id')->unique()->all())
            ->with(['material', 'design', 'color:id,name'])->orderBy('id')->get();
        $shared = $this->shared();

        $out = [];
        foreach ($designs as $design) {
            $built = $variations->filter(fn (Variation $v) => (int) $v->product_id === (int) $design->product_id
                && ($v->design_id !== null ? (int) $v->design_id === (int) $design->id : (bool) $design->is_default))->values();
            $estimates = $this->forVariations(new EloquentCollection($built->all()), $design, $shared);
            $out[$design->id] = $built->map(fn (Variation $v) => [
                'variation' => ['id' => $v->id, 'size' => $v->size, 'color' => $v->color?->name],
            ] + array_diff_key($estimates[$v->id], array_flip(['variation_id', 'design'])))->all();
        }

        return $out;
    }

    /** What every estimate reads: all stock sheets, adder unit costs and the price settings. */
    private function shared(): array
    {
        return [
            'sheets' => StockItem::with('defaultEdgeBand')->get()->keyBy('id'),
            'unitCosts' => CostAdder::pluck('unit_cost', 'id'),
            'multiplier' => $this->pricing->multiplier(),
            'rounding' => $this->pricing->rounding(),
        ];
    }

    /**
     * The design's material lines when built in the material: sheet and edge band lines calculated from the moved
     * parts, plus what was added by hand or by an adder.
     *
     * @return array{0: array, 1: array} [lines for DesignEstimate, the sheets swapped as {from, to}]
     */
    private function lines(ProductDesign $design, ?Material $material, Collection $sheets): array
    {
        $quantities = [];
        $add = function (int $id, float $quantity) use (&$quantities) {
            $quantities[$id] = round(($quantities[$id] ?? 0) + $quantity, 3);
        };

        $parts = $this->build->parts($design->parts, $material, $sheets);
        foreach ($this->cutting->calculatedLines($parts, 1, $sheets) as $id => $line) {
            $add($id, $line['quantity']);
        }
        foreach ($design->bomLines as $line) {
            $hand = round($line->quantity - (float) $line->calculated_quantity, 3);
            if ($hand > 0) {
                $add($line->stock_item_id, $hand);
            }
        }

        $swaps = [];
        foreach ($design->parts->values() as $index => $part) {
            $to = $parts[$index]->stock_item_id;
            if ($to !== $part->stock_item_id && $sheets->has($part->stock_item_id) && $sheets->has($to)) {
                $swaps["{$part->stock_item_id}-{$to}"] = [
                    'from' => ['id' => $part->stock_item_id, 'code' => $sheets[$part->stock_item_id]->code, 'name' => $sheets[$part->stock_item_id]->name],
                    'to' => ['id' => $to, 'code' => $sheets[$to]->code, 'name' => $sheets[$to]->name],
                ];
            }
        }

        $lines = [];
        foreach ($quantities as $id => $quantity) {
            $lines[] = ['stock_item_id' => $id, 'quantity' => $quantity];
        }

        return [$lines, array_values($swaps)];
    }
}
