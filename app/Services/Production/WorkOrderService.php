<?php

namespace App\Services\Production;

use App\Enums\OrderStatus;
use App\Enums\ProductionStage;
use App\Enums\WorkOrderState;
use App\Models\Item;
use App\Models\Order;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Owns every change to a work order, and keeps the order's production status in step with its work orders. */
class WorkOrderService
{
    /** Line fields a work order copies or builds from; a change to any of them reaches the work order. */
    public const LINE_FIELDS = ['title', 'quantity', 'dimensions', 'color', 'color_id', 'description', 'product_id', 'variation_id', 'design_id'];

    /** Line fields that decide the parts and materials: changing one rebuilds the plan. */
    public const PLAN_FIELDS = ['quantity', 'product_id', 'variation_id', 'design_id'];

    /**
     * Makes sure every line of the order has a work order. Safe to call repeatedly.
     * Work orders cancelled with the order go back to waiting when the order is reinstated.
     *
     * @return Collection<int, WorkOrder> all work orders of the order
     */
    public function createForOrder(Order $order): Collection
    {
        if (!ProductionStage::orderIsProducible($order->status)) {
            throw ValidationException::withMessages([
                'order' => ['دستور تولید فقط برای سفارش تایید شده یا در حال تولید ساخته می‌شود.'],
            ]);
        }

        return DB::transaction(function () use ($order) {
            $existing = WorkOrder::where('order_id', $order->id)->lockForUpdate()->get()->keyBy('item_id');

            // Numbers are never shared: a new line takes the one after the highest in use.
            $last = (int) $existing->max(fn (WorkOrder $w) => (int) Str::afterLast($w->number, '-'));

            foreach ($order->items()->orderBy('id')->get() as $item) {
                $workOrder = $existing->get($item->id);

                if ($workOrder) {
                    if ($workOrder->state === WorkOrderState::CANCELLED) {
                        $workOrder->update(['state' => WorkOrderState::WAITING, 'stage' => null, 'started_at' => null]);
                    }
                    continue;
                }

                $created = WorkOrder::create([
                    'number' => 'WO-' . $order->id . '-' . (++$last),
                    'order_id' => $order->id,
                    'item_id' => $item->id,
                    'title' => $item->title,
                    'quantity' => $item->quantity,
                    'dimensions' => $item->dimensions,
                    'color' => $item->color,
                    // The line's colour as a label; it does not change the parts.
                    'color_id' => $item->color_id,
                    'description' => $item->description,
                ]);

                // Parts and materials start as a copy of the line's design; a line without one starts empty.
                app(WorkOrderDesignService::class)->fill($created, $item);
            }

            return $order->workOrders()->get();
        });
    }

    /**
     * Keeps work orders in step with edited order lines, all of which must still be waiting. Call inside the edit's
     * transaction, after added lines are saved and changed ones updated.
     *
     * A change to quantity, product, variation or design rebuilds the plan, and is refused on a work order the
     * workshop customised. Other changes only update the text.
     *
     * @param array<int, array{item: Item, rebuild: bool}> $changed keyed by the line's position in the request
     * @param Collection<int, Item> $removed lines to delete together with their work orders
     * @return string[] titles of the lines whose plan was rebuilt
     */
    public function syncLines(Order $order, array $changed, Collection $removed): array
    {
        return DB::transaction(function () use ($order, $changed, $removed) {
            $materials = app(WorkOrderMaterialService::class);
            $designs = app(WorkOrderDesignService::class);
            $rebuilt = [];

            foreach ($changed as $index => ['item' => $item, 'rebuild' => $rebuild]) {
                $workOrder = WorkOrder::where('item_id', $item->id)->lockForUpdate()->first();
                if (!$workOrder) {
                    continue;
                }

                if ($rebuild && $workOrder->customized) {
                    throw ValidationException::withMessages(["lines.$index.quantity" => [
                        "دستور تولید {$workOrder->number} دستی تغییر کرده است. ابتدا کارگاه آن را «ذخیره به‌عنوان طرح» کند، سپس تعداد، تنوع یا طرح را تغییر دهید.",
                    ]]);
                }

                $workOrder->update($item->only(['title', 'quantity', 'dimensions', 'color', 'color_id', 'description']));

                if ($rebuild) {
                    // A line whose product, variation and design stayed keeps the design the workshop last put on it.
                    $sameDesign = !$item->wasChanged(['product_id', 'variation_id', 'design_id']);
                    $design = $sameDesign ? $workOrder->design : null;
                    $materials->release($workOrder);
                    $designs->rebuild($workOrder, $item, $design);
                    $rebuilt[] = $item->title;
                }
            }

            if (ProductionStage::orderIsProducible($order->status)) {
                $this->createForOrder($order);
            }

            foreach ($removed as $item) {
                if ($workOrder = WorkOrder::where('item_id', $item->id)->lockForUpdate()->first()) {
                    $materials->release($workOrder);
                    $workOrder->update(['state' => WorkOrderState::CANCELLED]);
                }

                // Files go only once the change is committed; the model's deleting hook removes them.
                $images = $item->images;
                $item->delete(); // takes the work order with it
                DB::afterCommit(fn () => $images->each->delete());
            }

            return $rebuilt;
        });
    }

    public function moveToStage(WorkOrder $workOrder, ProductionStage $stage, ?User $user, ?string $note = null): WorkOrder
    {
        return DB::transaction(function () use ($workOrder, $stage, $user, $note) {
            $workOrder = WorkOrder::lockForUpdate()->findOrFail($workOrder->id);

            if ($workOrder->state === WorkOrderState::CANCELLED) {
                throw ValidationException::withMessages(['stage' => ['این دستور تولید لغو شده است.']]);
            }

            // A second tap on the same stage must not add a log entry.
            if ($workOrder->state === WorkOrderState::IN_PROGRESS && $workOrder->stage === $stage) {
                return $workOrder;
            }

            $now = now();
            $this->closeOpenLog($workOrder, $now);

            $workOrder->logs()->create([
                'stage' => $stage,
                'user_id' => $user?->id,
                'note' => $note ?: null,
                'entered_at' => $now,
            ]);

            $workOrder->update([
                'stage' => $stage,
                'state' => WorkOrderState::IN_PROGRESS,
                'started_at' => $workOrder->started_at ?? $now,
                'finished_at' => null,
            ]);

            $this->syncOrderStatus($workOrder->order);

            return $workOrder;
        });
    }

    public function complete(WorkOrder $workOrder): WorkOrder
    {
        return DB::transaction(function () use ($workOrder) {
            $workOrder = WorkOrder::lockForUpdate()->findOrFail($workOrder->id);

            if ($workOrder->state === WorkOrderState::DONE) {
                return $workOrder;
            }
            if ($workOrder->state !== WorkOrderState::IN_PROGRESS) {
                throw ValidationException::withMessages([
                    'state' => ['فقط دستور تولیدِ در حال تولید را می‌توان تمام کرد.'],
                ]);
            }

            $now = now();
            $this->closeOpenLog($workOrder, $now);
            $workOrder->update(['state' => WorkOrderState::DONE, 'finished_at' => $now]);
            app(WorkOrderMaterialService::class)->release($workOrder);

            $this->syncOrderStatus($workOrder->order);

            return $workOrder;
        });
    }

    /** The order was cancelled or returned: stop whatever is not finished. */
    public function cancelForOrder(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $open = WorkOrder::where('order_id', $order->id)
                ->whereIn('state', [WorkOrderState::WAITING->value, WorkOrderState::IN_PROGRESS->value])
                ->lockForUpdate()
                ->get();

            $now = now();
            foreach ($open as $workOrder) {
                $this->closeOpenLog($workOrder, $now);
                $workOrder->update(['state' => WorkOrderState::CANCELLED]);
                app(WorkOrderMaterialService::class)->release($workOrder);
            }
        });
    }

    /**
     * The order shows the stage of its least advanced work order that has started.
     * Written directly: no production status has a customer notification, and this change must stay silent.
     */
    private function syncOrderStatus(Order $order): void
    {
        if (!ProductionStage::orderIsProducible($order->status)) {
            return;
        }

        $sequence = ProductionStage::orderStatuses();
        $rank = null;

        $started = WorkOrder::where('order_id', $order->id)
            ->whereIn('state', [WorkOrderState::IN_PROGRESS->value, WorkOrderState::DONE->value])
            ->get();

        foreach ($started as $workOrder) {
            $status = $workOrder->state === WorkOrderState::DONE || !$workOrder->stage
                ? OrderStatus::PACKAGING
                : $workOrder->stage->toOrderStatus();
            $position = array_search($status, $sequence, true);
            $rank = $rank === null ? $position : min($rank, $position);
        }

        if ($rank === null) {
            return;
        }

        $current = $order->status instanceof OrderStatus ? $order->status->value : $order->status;
        if ($current !== $sequence[$rank]->value) {
            $order->update(['status' => $sequence[$rank]->value]);
        }
    }

    private function closeOpenLog(WorkOrder $workOrder, $now): void
    {
        $workOrder->logs()->whereNull('left_at')->update(['left_at' => $now]);
    }
}
