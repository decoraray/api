<?php

namespace App\Models;

use App\Enums\FinishedGoodsReason;
use Illuminate\Database\Eloquent\Model;

/** One change to a variation's on-hand count. Never edited or deleted. */
class VariationStockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['variation_id', 'reason', 'quantity', 'balance_after', 'note', 'user_id'];

    protected $casts = [
        'reason' => FinishedGoodsReason::class,
        'quantity' => 'integer',
        'balance_after' => 'integer',
    ];

    public function variation()
    {
        return $this->belongsTo(Variation::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
