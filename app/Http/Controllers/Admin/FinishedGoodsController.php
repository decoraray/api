<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FinishedGoodsReason;
use App\Http\Controllers\Controller;
use App\Models\Variation;
use App\Models\VariationStockMovement;
use App\Services\Inventory\FinishedGoodsService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Ready-made units per variation (inventory.view to read, inventory.manage to record). Selling prices only with prices.view. */
class FinishedGoodsController extends Controller
{
    public function __construct(private FinishedGoodsService $goods)
    {
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'on_hand' => ['nullable', 'boolean'],
        ]);
        $showPrice = (bool) $request->user()->can('prices.view');

        $page = Variation::query()
            ->with(['product:id,title', 'color:id,name', 'material:id,name'])
            ->when(trim((string) ($filters['search'] ?? '')), fn ($q, $s) => $q->whereHas('product', fn ($p) => $p->where('title', 'like', '%' . $s . '%')))
            ->when($request->boolean('on_hand'), fn ($q) => $q->where('on_hand', '>', 0))
            ->orderBy('product_id')->orderBy('id')
            ->paginate(40);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Variation $v) => [
                'id' => $v->id,
                'product' => ['id' => $v->product_id, 'title' => $v->product?->title],
                'size' => $v->size,
                'color' => $v->color?->name,
                'material' => $v->material?->name,
                'on_hand' => (int) $v->on_hand,
            ] + ($showPrice ? ['price' => (int) $v->price] : []))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'reasons' => FinishedGoodsReason::values(),
        ]);
    }

    public function movements(Variation $variation)
    {
        $page = $variation->hasMany(VariationStockMovement::class)->with('user:id,name')->latest('id')->paginate(40);

        return response()->json([
            'data' => $page->getCollection()->map(fn (VariationStockMovement $m) => $this->present($m))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'on_hand' => (int) $variation->on_hand,
        ]);
    }

    public function record(Request $request, Variation $variation)
    {
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_column(FinishedGoodsReason::cases(), 'value'))],
            'quantity' => ['required', 'integer', 'between:-1000000,1000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'quantity.required' => 'تعداد را وارد کنید.',
        ]);
        $reason = FinishedGoodsReason::from($data['reason']);
        if ($reason === FinishedGoodsReason::COUNT && $data['quantity'] < 0) {
            return response()->json(['message' => 'The given data was invalid.', 'errors' => ['quantity' => ['تعداد شمارش‌شده نمی‌تواند منفی باشد.']]], 422);
        }
        if ($reason !== FinishedGoodsReason::COUNT && $data['quantity'] === 0) {
            return response()->json(['message' => 'The given data was invalid.', 'errors' => ['quantity' => ['تعداد نمی‌تواند صفر باشد.']]], 422);
        }

        $movement = $this->goods->record($variation, $reason, (int) $data['quantity'], $data['note'] ?? null, $request->user());

        return response()->json(['data' => $this->present($movement->load('user:id,name')) + ['variation_id' => $variation->id]], 201);
    }

    private function present(VariationStockMovement $m): array
    {
        return [
            'id' => $m->id,
            'reason' => $m->reason->value,
            'reason_label' => $m->reason->label(),
            'quantity' => $m->quantity,
            'balance_after' => $m->balance_after,
            'note' => $m->note,
            'user' => $m->user ? ['id' => $m->user->id, 'name' => $m->user->name] : null,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }
}
