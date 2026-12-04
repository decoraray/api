<?php

namespace App\Services\Inventory;

use App\Enums\FinishedGoodsReason;
use App\Models\User;
use App\Models\Variation;
use App\Models\VariationStockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The on-hand count of ready-made units per variation. It is separate from `variations.stock`, which the storefront
 * reads as "can be ordered"; nothing here touches it. The count only changes through a recorded movement.
 */
class FinishedGoodsService
{
    /**
     * A count sets the on-hand quantity to `$quantity`; the other reasons add the signed quantity.
     *
     * @throws ValidationException when the count would go below zero
     */
    public function record(Variation $variation, FinishedGoodsReason $reason, int $quantity, ?string $note, ?User $user): VariationStockMovement
    {
        return DB::transaction(function () use ($variation, $reason, $quantity, $note, $user) {
            $current = (int) DB::table('variations')->where('id', $variation->id)->lockForUpdate()->value('on_hand');
            $delta = $reason === FinishedGoodsReason::COUNT ? $quantity - $current : $quantity;
            $balance = $current + $delta;

            if ($balance < 0) {
                throw ValidationException::withMessages(['quantity' => ['موجودی نمی‌تواند منفی شود؛ فعلاً ' . $current . ' عدد موجود است.']]);
            }

            // Straight to the table: this is not a change to the product, so no search re-index or product audit entry.
            DB::table('variations')->where('id', $variation->id)->update(['on_hand' => $balance]);
            $variation->setAttribute('on_hand', $balance)->syncOriginalAttribute('on_hand');

            return VariationStockMovement::create([
                'variation_id' => $variation->id,
                'reason' => $reason,
                'quantity' => $delta,
                'balance_after' => $balance,
                'note' => $note,
                'user_id' => $user?->id,
            ]);
        });
    }
}
