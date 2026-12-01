<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\WorkOrderState;
use App\Http\Requests\CheckoutRequest;
use App\Support\Attribution;
use App\Support\Channel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class Order extends Model
{
    use HasFactory;
    use LogsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'uuid',
        'user_id',
        'address',
        'city',
        'county',
        'postal_code',
        'phone',
        'status',
        'payment_method',
        'total',
        'discount_amount',
        'discount_id',
        'address_id',
        'shipping_id',
        'description',
        'source',
        'quote_id',
        'channel',
        'tracked_link_id',
        'attribution',
    ];

    protected $casts = [
        'attribution' => 'array',
    ];

    public function trackedLink()
    {
        return $this->belongsTo(TrackedLink::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'address', 'city', 'county', 'postal_code', 'phone', 'description'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function costs()
    {
        return $this->hasMany(OrderCost::class)->orderBy('id');
    }

    public function workOrders()
    {
        return $this->hasMany(WorkOrder::class)->orderBy('id');
    }

    public function notifications()
    {
        return $this->hasMany(OrderNotification::class);
    }

    public function quote()
    {
        return $this->belongsTo(Quote::class);
    }

    /** Delivery details stay editable until the order has shipped or is closed. */
    public function canEditDetails(): bool
    {
        return !in_array($this->statusValue(), [
            OrderStatus::SHIPPING->value,
            OrderStatus::DELIVERED->value,
            OrderStatus::RETURNED->value,
            OrderStatus::CANCELED->value,
        ], true);
    }

    /** Why the lines cannot be edited, or null when they can. */
    public function linesLockedReason(): ?string
    {
        if ($this->source !== 'staff') {
            return 'ردیف‌های سفارش سایت قابل ویرایش نیست.';
        }
        if (!in_array($this->statusValue(), [OrderStatus::PENDING->value, OrderStatus::PAID->value, OrderStatus::CONFIRMED->value], true)) {
            return 'ردیف‌ها فقط پیش از شروع تولید قابل ویرایش است.';
        }

        $started = $this->workOrders()
            ->where(fn ($q) => $q->where('state', '!=', WorkOrderState::WAITING->value)
                ->orWhereHas('materials', fn ($m) => $m->where('consumed_quantity', '>', 0)->orWhere('wasted_quantity', '>', 0)))
            ->exists();

        return $started ? 'تولید این سفارش شروع شده است و ردیف‌ها قابل ویرایش نیست.' : null;
    }

    public function isClosed(): bool
    {
        return in_array($this->statusValue(), [OrderStatus::CANCELED->value, OrderStatus::RETURNED->value], true);
    }

    public function paidAmount(): int
    {
        return (int) $this->payments()->where('status', Payment::STATUS_PAID)->sum('amount');
    }

    /** What the customer owes in all: lines and shipping, less the discount. */
    public function payableTotal(): int
    {
        return (int) round($this->total - $this->discount_amount);
    }

    private function statusValue(): string
    {
        return $this->status instanceof OrderStatus ? $this->status->value : (string) $this->status;
    }

    public function getQuoteNumberAttribute()
    {
        return $this->quote_id ? $this->quote?->number : null;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function products()
    {
        return $this->belongsToMany(Product::class)
            ->withPivot('quantity', 'description')
            ->withTimestamps();
    }

    public function discount()
    {
        return $this->hasOne(Discount::class);
    }

    public function items()
    {
        return $this->hasMany(Item::class);
    }

    public function address()
    {
        return $this->hasOne(Address::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function shipping()
    {
        return $this->belongsTo(Shipping::class);
    }

    public function getPayableAmount()
    {
        $method = $this->payment_method;
        $payable = $this->total - $this->discount_amount;
        switch ($method) {
            case 'online':
                return round($payable);
            case 'partial':
                return round($payable * 0.6);
            case 'door':
                return $payable;
            default:
                return $payable;
        }
    }

    /** channel, tracked_link_id and attribution for a website order, from the client's attribution payload. */
    public static function channelAttributes($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        $link = TrackedLink::resolve($payload['link'] ?? null);
        $channel = Channel::resolve($link, $payload['channel'] ?? null, true);

        return [
            'channel' => $channel,
            'tracked_link_id' => $link?->id,
            'attribution' => Attribution::clean($payload),
        ];
    }

    public static function createFromRequest(CheckoutRequest $request)
    {

        $addressId = $request->address_id;

        $paymentMethod = $request->payment_method;

        $user = auth()->user();

        $address = Address::where('uuid', $addressId)->first();

        $cart = $user->cart;

        $shipping = City::where('id', $address->city_id)->first()->shipping; // gets overided by user in the db if exists
        $shippingPrice = $shipping->price + ($shipping->price * ($cart->totalQuantity - 1) * $shipping->additional_percent / 100);

        // create order
        $order = Order::make([
            'user_id' => $user->id,
            'uuid' => uniqid(),
            'address' => $address->address,
            'city' => $address->city,
            'county' => $address->county,
            'postal_code' => $address->postal_code,
            'phone' => $address->phone,
            'status' => OrderStatus::PENDING,
            'total' =>  $cart->total + $shippingPrice,
            'payment_method' => $paymentMethod,
            // Only what comes off on top of the item prices. Items are saved at sale prices, so the cart's deal
            // saving (`discountAmount`) is already in `total` and must not be taken off again.
            'discount_amount' => $cart->campaignAmount,
            'discount_id' => $cart->discount_id,
            'address_id' => $address->id,
            'shipping_id' => $shipping->id,
            'description' => $request->description,
            'source' => 'site',
        ] + self::channelAttributes($request->input('attribution')));

        $order->save();

        // add items to order
        for ($i = 0; $i < $cart->variations->count(); $i++) {
            Item::create([
                'title' => $cart->variations[$i]->product->title,
                'slug' => $cart->variations[$i]->product->slug,
                'order_id' => $order->id, // order must be saved to have id
                'product_id' => $cart->variations[$i]->product->id,
                'variation_id' => $cart->variations[$i]->id,
                'quantity' => $cart->variations[$i]->pivot->quantity,
                'price' => $cart->variations[$i]->calculatedPrice,
                'discount' => $cart->variations[$i]->product->deal ? $cart->variations[$i]->product->deal->discount : 0,
                // The customer's line note (the chosen colour) first, then any
                // deal text. Previously only the deal text was kept, so the
                // colour picked on the storefront never reached the order.
                'description' => implode(' | ', array_filter([
                    $cart->variations[$i]->pivot->description,
                    $cart->variations[$i]->product->deal?->description,
                ])),
            ]);
        }

        return $order;
    }
}
