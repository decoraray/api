<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethods;
use App\Models\Item;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\Shipping;
use App\Models\User;
use App\Models\Variation;
use App\Support\Channel;
use App\Services\Production\DesignResolver;
use App\Services\Production\WorkOrderService;
use App\Services\Quotes\QuoteService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Creates an order on behalf of a customer (phone, Instagram, in person). Totals are computed here, never trusted from the client. */
class OrderCreationService
{
    /** @return array{lines:int, shipping:int, discount:int, total:int} */
    public function totals(array $lines, int $shipping, int $discount): array
    {
        $sum = 0;
        foreach ($lines as $line) {
            $sum += (int) $line['unit_price'] * (int) $line['quantity'];
        }

        return [
            'lines' => $sum,
            'shipping' => $shipping,
            'discount' => $discount,
            'total' => max(0, $sum + $shipping - $discount),
        ];
    }

    public function create(array $data, ?User $staff): Order
    {
        $receipts = app(\App\Services\Payment\PaymentReceiptRules::class);
        if (!empty($data['payment'])) {
            $receipts->assertAllowed(PaymentMethods::fromName($data['payment']['method']), $data['payment']['receipt_ids'] ?? [], 'payment.receipt_ids');
        }

        $order = DB::transaction(function () use ($data, $staff, $receipts) {
            $user = $this->customer($data['phone'], $data['customer_name'] ?? null);
            $shipping = Shipping::findOrFail($data['shipping_id']);
            $lines = $this->resolveLines($data['lines']);

            $shippingPrice = array_key_exists('shipping_price', $data) && $data['shipping_price'] !== null
                ? (int) $data['shipping_price']
                : $this->defaultShipping($shipping, $lines);
            $discount = (int) ($data['discount_amount'] ?? 0);
            $totals = $this->totals($lines, $shippingPrice, $discount);

            $payment = $data['payment'] ?? null;
            // Staff orders go to production when saved; waiting states are not offered (an old form may still send one).
            $status = isset($data['status']) ? OrderStatus::fromName($data['status']) : OrderStatus::CONFIRMED;
            if (in_array($status, [OrderStatus::PENDING, OrderStatus::PAID], true)) {
                $status = OrderStatus::CONFIRMED;
            }

            $channel = $data['channel'] ?? Channel::DIRECT;
            if (!array_key_exists($channel, Channel::labels())) {
                throw ValidationException::withMessages(['channel' => ['کانال فروش نامعتبر است.']]);
            }

            $order = Order::create([
                'uuid' => uniqid(),
                'user_id' => $user->id,
                'address' => $data['address'],
                'city' => $data['city'] ?? '',
                'county' => $data['county'] ?? '',
                'postal_code' => $data['postal_code'] ?? '',
                'phone' => $data['phone'],
                'status' => $status->value,
                'payment_method' => $data['payment_method'],
                'total' => $totals['lines'] + $totals['shipping'],
                'discount_amount' => $totals['discount'],
                'shipping_id' => $shipping->id,
                'description' => $data['description'] ?? null,
                'source' => 'staff',
                'channel' => $channel,
            ]);

            $images = app(OrderLineImages::class);
            $images->assertAvailable($lines, $staff);

            foreach ($lines as $line) {
                $item = Item::create(['order_id' => $order->id, 'discount' => 0] + $this->itemAttributes($line));
                $images->attach($item, $line['image_ids']);
            }

            if ($payment) {
                $method = PaymentMethods::fromName($payment['method']);
                $recorded = Payment::create([
                    'uuid' => (string) Str::uuid(),
                    'user_phone' => $data['phone'],
                    'amount' => (int) $payment['amount'],
                    'status' => 'paid',
                    'method' => $method->value,
                    'gateway' => null,
                    'ref_id' => $payment['reference'] ?? null,
                    'user_id' => $user->id,
                    'order_id' => $order->id,
                ]);
                $receipts->attach($recorded, $payment['receipt_ids'] ?? [], $staff, 'payment.receipt_ids');
            }

            activity()
                ->performedOn($order)
                ->causedBy($staff)
                ->withProperties(['source' => 'staff', 'total' => $totals['total'], 'status' => $status->value])
                ->log('manual-create');

            if (\App\Enums\ProductionStage::orderIsProducible($status)) {
                app(\App\Services\Production\WorkOrderService::class)->createForOrder($order);
            }

            return $order;
        });

        if (!empty($data['notify'])) {
            $status = $order->status instanceof OrderStatus ? $order->status : OrderStatus::from($order->status);
            $event = $status === OrderStatus::PAID ? 'paid' : OrderNotifier::eventForStatus($status);
            if ($event) {
                app(OrderNotifier::class)->notify($order, $event);
            }
        }

        return $order;
    }

    private function customer(string $phone, ?string $name): User
    {
        $user = User::whereIn('phone', \App\Support\Phone::variants($phone))->first();
        if ($user) {
            return $user;
        }
        if (!$name) {
            throw ValidationException::withMessages(['customer_name' => ['برای مشتری جدید نام لازم است.']]);
        }

        return User::create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'phone' => $phone,
            'password' => Hash::make(Str::random(32)),
        ]);
    }

    /**
     * Replaces the lines, shipping price and discount of a staff order before production starts. A line with an `id`
     * updates that line, a line without one is added, and a line left out is removed.
     *
     * @return array{order: Order, rebuilt: string[]} `rebuilt` names the lines whose work order plan was rebuilt
     */
    public function updateLines(Order $order, array $data, ?User $staff): array
    {
        return DB::transaction(function () use ($order, $data, $staff) {
            $order = Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            // Held until commit, so the workshop cannot start one of these while the lines change.
            $order->workOrders()->lockForUpdate()->get();

            if ($reason = $order->linesLockedReason()) {
                throw ValidationException::withMessages(['order' => [$reason]]);
            }

            $items = $order->items()->with('images')->orderBy('id')->get()->keyBy('id');
            $lines = $this->resolveLines($data['lines'], $items);

            $shipping = (int) $data['shipping_price'];
            $discount = (int) ($data['discount_amount'] ?? 0);
            $totals = $this->totals($lines, $shipping, $discount);
            $payable = $totals['lines'] + $shipping - $discount;
            if ($payable < 0) {
                throw ValidationException::withMessages(['discount_amount' => ['تخفیف نمی‌تواند بیشتر از مبلغ سفارش باشد.']]);
            }
            if ($payable < $order->paidAmount()) {
                throw ValidationException::withMessages(['lines' => ['مبلغ قابل پرداخت نمی‌تواند کمتر از مبلغ پرداخت‌شده باشد.']]);
            }

            $before = $this->snapshot($order, $items->values());

            $images = app(OrderLineImages::class);
            $images->assertAvailable($lines, $staff);

            $changed = [];
            $kept = [];
            foreach ($lines as $index => $line) {
                if ($line['id'] === null) {
                    $item = Item::create(['order_id' => $order->id, 'discount' => 0] + $this->itemAttributes($line));
                    $images->attach($item, $line['image_ids']);
                    continue;
                }

                $item = $items[$line['id']];
                $item->fill($this->itemAttributes($line));
                if ($item->isDirty(WorkOrderService::LINE_FIELDS)) {
                    $changed[$index] = ['item' => $item, 'rebuild' => $item->isDirty(WorkOrderService::PLAN_FIELDS)];
                }
                $item->save();
                $kept[] = $item->id;
            }

            $order->update([
                'total' => $totals['lines'] + $shipping,
                'discount_amount' => $discount,
            ]);

            $rebuilt = app(WorkOrderService::class)->syncLines($order, $changed, $items->except($kept)->values());

            if ($quote = Quote::where('order_id', $order->id)->lockForUpdate()->first()) {
                app(QuoteService::class)->syncPaymentStatus($quote);
            }

            $after = $this->snapshot($order, $order->items()->orderBy('id')->get());
            if ($before !== $after) {
                $diff = array_filter(array_keys($after), fn ($key) => $before[$key] !== $after[$key]);
                $diff = array_flip($diff);
                activity()
                    ->performedOn($order)
                    ->causedBy($staff)
                    ->withProperties([
                        'old' => array_intersect_key($before, $diff),
                        'attributes' => array_intersect_key($after, $diff),
                    ])
                    ->log('order-lines-updated');
            }

            return ['order' => $order, 'rebuilt' => $rebuilt];
        });
    }

    /** The audit view of an order's money and lines, readable as it is. */
    private function snapshot(Order $order, \Illuminate\Support\Collection $items): array
    {
        return [
            'lines' => $items->map(fn (Item $i) => "{$i->title} × {$i->quantity} — {$i->price}")->implode(' | '),
            'shipping_price' => (int) $order->total - (int) $items->sum(fn (Item $i) => $i->price * $i->quantity),
            'discount_amount' => (int) $order->discount_amount,
        ];
    }

    private function itemAttributes(array $line): array
    {
        return [
            'title' => $line['title'],
            'slug' => $line['slug'],
            'product_id' => $line['product_id'],
            'variation_id' => $line['variation_id'],
            'quantity' => $line['quantity'],
            'price' => $line['unit_price'],
            'description' => $line['description'],
            'dimensions' => $line['dimensions'],
            'color' => $line['color'],
            'color_id' => $line['color_id'],
            'design_id' => $line['design_id'],
        ];
    }

    /**
     * Fills title, slug, product and price from the catalog unless the staff overrode them.
     *
     * @param ?Collection<int, Item> $existing the order's lines by id, when editing
     */
    private function resolveLines(array $input, ?\Illuminate\Support\Collection $existing = null): array
    {
        $lines = [];
        $seen = [];
        foreach (array_values($input) as $index => $row) {
            $item = null;
            $id = $existing && !empty($row['id']) ? (int) $row['id'] : null;
            if ($id) {
                $item = $existing->get($id);
                if (!$item || isset($seen[$id])) {
                    throw ValidationException::withMessages(["lines.$index.id" => ['این ردیف متعلق به سفارش نیست یا تکرار شده است.']]);
                }
                $seen[$id] = true;
                if (!empty($row['image_ids'])) {
                    throw ValidationException::withMessages(["lines.$index.image_ids" => ['تصویر فقط به ردیف تازه افزوده می‌شود.']]);
                }
            }

            $variationId = !empty($row['variation_id']) ? (int) $row['variation_id'] : null;
            // A line that keeps its variation keeps its product too, even one named without a variation (from a quote).
            $sameProduct = $item && (int) $item->variation_id === (int) $variationId;
            $variation = $variationId ? Variation::with('product.deal')->findOrFail($variationId) : null;
            $productId = $sameProduct ? $item->product_id : $variation?->product->id;

            $designId = !empty($row['design_id']) ? (int) $row['design_id'] : null;
            // A design already on the line stays valid even if it was deactivated since.
            if (!($sameProduct && (int) $item->design_id === (int) $designId)) {
                app(DesignResolver::class)->assertAllowed($designId, $productId, "lines.$index.design_id");
            }

            $lines[] = [
                'id' => $id,
                'title' => $row['title'] ?? $variation?->product->title ?? $item?->title,
                'slug' => $sameProduct ? $item->slug : ($variation?->product->slug ?? 'custom'),
                'product_id' => $productId,
                'variation_id' => $variationId,
                'quantity' => (int) $row['quantity'],
                'unit_price' => (int) ($row['unit_price'] ?? ($sameProduct ? $item->price : $variation->calculatedPrice)),
                'description' => $row['description'] ?? null,
                'dimensions' => $row['dimensions'] ?? null,
                'color' => $row['color'] ?? null,
                'color_id' => \App\Support\Orders\LineColour::resolve($row['color_id'] ?? null, $variationId),
                'design_id' => $designId,
                'image_ids' => array_map('intval', array_values($row['image_ids'] ?? [])),
            ];
        }

        return $lines;
    }

    /** Checkout's formula: base price plus additional_percent of it for each unit beyond the first. */
    private function defaultShipping(Shipping $shipping, array $lines): int
    {
        $units = max(1, array_sum(array_column($lines, 'quantity')));

        return (int) round($shipping->price + ($shipping->price * ($units - 1) * $shipping->additional_percent / 100));
    }
}
