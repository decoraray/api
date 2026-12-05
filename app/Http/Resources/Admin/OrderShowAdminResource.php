<?php

namespace App\Http\Resources\Admin;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethods;
use App\Http\Resources\Admin\AdminOrderItemResource;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderShowAdminResource extends JsonResource
{
    public function toArray($request)
    {
        if (is_object($this->status)) {
            $status = $this->status->value;
        } else {
            $status = $this->status;
        }

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'name' => $this->user->name . ' ' . $this->user->surname,
            'uuid' => $this->uuid,
            // The customer's contact details are absent, not null, without orders.contact (the city stays for shipping).
            'address' => $this->when($request->user()?->can('orders.contact'), $this->address),
            'city' => $this->city,
            'county' => $this->when($request->user()?->can('orders.contact'), $this->county),
            'postal_code' => $this->when($request->user()?->can('orders.contact'), $this->postal_code),
            'phone' => $this->when($request->user()?->can('orders.contact'), $this->phone),
            'status' => $status,
            'status_color' => OrderStatus::tryFrom($status)->color(),
            'shipping' => $this->shipping?->name,
            'shipping_price' => $this->when($request->user()?->can('prices.view'), $this->shipping?->price),
            // What this order was charged for shipping (`shipping_price` is the method's current price).
            'shipping_amount' => $this->when($request->user()?->can('prices.view'), fn () => (int) $this->total - (int) $this->items->sum(fn ($i) => $i->price * $i->quantity)),
            'items_total' => $this->when($request->user()?->can('prices.view'), $this->items->sum(fn ($i) => $i->price * $i->quantity)),
            'total' => $this->when($request->user()?->can('prices.view'), $this->total),
            'payment_method' => PaymentMethods::fromName($this->payment_method)->value, // its "cash , partial , online " in the db 
            'payableAmount' => $this->when($request->user()?->can('prices.view'), $this->payableAmount),
            'discount_amount' => $this->when($request->user()?->can('prices.view'), $this->discount_amount),
            'paid' => $this->when($request->user()?->can('prices.view'), fn () => (int) $this->payments->where('status', 'paid')->sum('amount')),
            'remaining' => $this->when($request->user()?->can('prices.view'), fn () => max(0, (int) $this->total - (int) $this->discount_amount - (int) $this->payments->where('status', 'paid')->sum('amount'))),
            'items' => $this->items ? AdminOrderItemResource::collection($this->items->loadMissing('images')) : null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'payments' => $this->when($request->user()?->can('prices.view'), $this->payments ? PaymentShowAdminResource::collection($this->payments->loadMissing('attachments', 'voidedBy')) : null),
            'description' => $this->description,
            'source' => $this->source,
            'channel' => $this->channel,
            'channel_label' => \App\Support\Channel::label($this->channel),
            'tracked_link' => $this->trackedLink ? ['code' => $this->trackedLink->code] : null,
            'quote_id' => $this->quote_id,
            'quote_number' => $this->quote_number,
            // What can still be done with the order; the permission for each action is checked by its route.
            'can_edit_details' => $this->canEditDetails(),
            'can_edit_lines' => $this->linesLockedReason() === null,
            'lines_locked_reason' => $this->linesLockedReason(),
            'can_record_payment' => !$this->isClosed() && $this->payableTotal() > $this->paidAmount(),
            'notifications' => $this->notifications()->latest('id')->get()
                ->map(fn ($n) => array_filter([
                    'event' => $n->event,
                    'phone' => $request->user()?->can('orders.contact') ? $n->phone : null,
                    'status' => $n->status,
                    'error' => $n->error,
                    'created_at' => $n->created_at,
                ], fn ($v, $k) => $k !== 'phone' || $v !== null, ARRAY_FILTER_USE_BOTH))->values(),
        ];
    }
}
