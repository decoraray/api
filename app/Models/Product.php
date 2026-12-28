<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;


class Product extends Model
{
    use HasFactory;
    use LogsActivity;
    use Searchable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'title',
        'slug',
        'search_title',
        'tag',
        'description',
        'active',
        'code',
        'dimensions',
        'average_price',
        'thumbnail_id',
    ];

    protected $casts = [
        'one_off' => 'boolean',
    ];


    /**
     * Get the indexable data array for the model.
     *
     * @return array<string, mixed>
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** One-off products are made for a single customer and never reach the storefront or the search index. */
    public function shouldBeSearchable(): bool
    {
        return !$this->one_off;
    }

    public function toSearchableArray()
    {
        return array_merge($this->toArray(), [
            'id' => (string) $this->id,
            'search_title' => $this->search_title,
            'created_at' => $this->created_at->timestamp,
        ]);
    }

    /**
     * Set the search_title attribute whenever the title is set or updated.
     *
     * @param  string  $value
     * @return void
     */
    public function setTitleAttribute($value)
    {
        $this->attributes['title'] = $value;

        $spaceLikeChars = [' ', '‌', "\t", "\n", "\r", "\0", "\x0B"]; // Normal space and ZWNJ (Zero Width Non-Joiner)

        $this->attributes['search_title'] = strtolower(str_replace($spaceLikeChars, '', $value)); // Remove spaces for the search_title
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }

    public function carts()
    {
        return $this->belongsToMany(Cart::class)
            ->withPivot('quantity', 'description')
            ->withTimestamps();
    }

    /**
     * Scope a query to only include active users.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return void
     */
    public function scopeActive($query)
    {
        $query->where('active', 1);
    }

    /** What the storefront may show: active, not a one-off, with an active variation. */
    public function scopeStorefront($query)
    {
        $query->where('active', 1)->where('one_off', false)->hasActiveVariation();
    }

    public function scopeNotOneOff($query)
    {
        $query->where('one_off', false);
    }

    public function scopeHasActiveVariation($query)
    {
        $query->whereHas('variations', function ($query) {
            $query->where('active', 1);
        });
    }

    public function rating()
    {
        return $this->hasOne(Rating::class);
    }

    // relations
    public function images()
    {
        return $this->hasMany(Image::class)->orderBy('sort', 'asc');
    }

    /**
     * Picked from the `images` relation so that a list of products costs no
     * extra query per product once `images` is eager-loaded (every caller reads
     * `images` first anyway). Falls back to a lookup only if the chosen
     * thumbnail is not one of this product's images.
     */
    public function getThumbnailAttribute()
    {
        if ($this->thumbnail_id) {
            return $this->images->firstWhere('id', $this->thumbnail_id)
                ?? Image::find($this->thumbnail_id);
        }

        return $this->images->sortByDesc('id')->first();
    }

    public function metas()
    {
        return $this->hasMany(ProductMeta::class);
    }

    public function materials()
    {
        return $this->hasMany(Material::class);
    }

    /** Build designs («طرح ساخت»). Each holds its own cutting list and BOM. */
    public function designs()
    {
        return $this->hasMany(ProductDesign::class)->orderByDesc('is_default')->orderBy('name');
    }

    public function variations()
    {
        return $this->hasMany(Variation::class);
    }

    public function tag()
    {
        return $this->belongsTo(Tag::class);
    }

    public function deal()
    {
        return $this->belongsTo(Deal::class)->where('active', 1);
    }

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    // attributes
    public function getOldAveragePriceAttribute()
    {
        $avgPrice = $this->variations->avg('price');
        return $avgPrice ? round($avgPrice) : 0;
    }

    public function getOldPriceAttribute()
    {
        $minPrice = $this->variations->min('oldPrice');
        return $minPrice ?: 0;
    }

    public function getAveragePriceAttribute()
    {
        $discount = 0;
        if ($this->deal) {
            $discount = $this->oldAveragePrice * $this->deal->discount / 100;
        }
        return $this->oldAveragePrice - $discount;
    }

    public function getPriceAttribute()
    {
        $discount = 0;
        if ($this->deal) {
            $discount = $this->oldAveragePrice * $this->deal->discount / 100;
        }
        return $this->oldPrice - $discount;
    }

    /**
     * The cheapest active variation before any deal: the price the storefront shows for a product as a whole.
     * Unpriced (0) variations are ignored.
     */
    public function getLowestOldPriceAttribute()
    {
        return $this->variations->where('active', 1)->where('price', '>', 0)->min('price') ?? 0;
    }

    /** The lowest price after the product's active deal. */
    public function getLowestPriceAttribute()
    {
        $discount = $this->deal ? $this->lowestOldPrice * $this->deal->discount / 100 : 0;

        return $this->lowestOldPrice - $discount;
    }

    public function getAvailabilityAttribute()
    {
        return $this->variations->sum('stock') > 0 ? 'instock' : 'outofstock';
    }

    public function updateAveragePrice()
    {
        $this->average_price = round($this->variations->avg('price'), 1);
        $this->save();
    }

    public function getColorsAttribute()
    {
        return $this->variations->pluck('color')->unique();
    }

    // scopes

    /**
     * Relations the product list/card resources read. Eager-load these on any
     * query that feeds ProductListResource / ProductLightShowResource, or each
     * product in the list fires ~6 lazy queries of its own.
     */
    public function scopeWithListRelations($query)
    {
        $query->with(['variations', 'deal', 'categories', 'rating', 'images']);
    }

    public function scopePopular($query)
    {
        $query->where('active', 1)->orderBy('id', 'desc');
    }

    public function scopeByCategory($query, $category)
    {
        if (!$category || $category == 'null') {
            return;
        }

        $query->whereHas('categories', function ($query) use ($category) {
            $query->where('category_id', $category)
                ->orWhere('slug', 'like', "%$category%");
        });
    }

    public function scopeByTag($query, $tag)
    {
        if (!$tag) {
            return;
        }

        $query->where('tag_id', 'like', $tag);
    }


    /**
     * The method will look up the sort parameter from the request. If it matches one of the keys in $sortOptions,
     * it will call the corresponding scope method (priceAsc, priceDesc, newest, or oldest) on the query.
     */
    public function scopeSort($query)
    {
        $sortOptions = [
            'price_asc' => 'priceAsc',
            'price_desc' => 'priceDesc',
            'newest' => 'newest',
            'oldest' => 'oldest',
            'by_title' => 'byTitle',
        ];

        $sort = request()->get('sort', 'newest'); // Default to 'newest' if no sort parameter provided

        if (array_key_exists($sort, $sortOptions)) {
            $query->{$sortOptions[$sort]}();
        } else {
            $query->newest(); // Default to sorting by newest
        }
    }

    /** SQL twin of lowestOldPrice, so sorting by price follows the price shown on the cards. */
    private static function lowestPriceQuery()
    {
        return Variation::selectRaw('min(price)')
            ->whereColumn('variations.product_id', 'products.id')
            ->where('active', 1)
            ->where('price', '>', 0);
    }

    public function scopePriceAsc($query)
    {
        $query->orderBy(self::lowestPriceQuery(), 'asc');
    }

    public function scopePriceDesc($query)
    {
        $query->orderBy(self::lowestPriceQuery(), 'desc');
    }

    public function scopeNewest($query)
    {
        $query->orderBy('id', 'desc');
    }

    public function scopeOldest($query)
    {
        $query->orderBy('id', 'asc');
    }

    // Alphabetical (A→Z); id breaks ties so pages don't shuffle.
    public function scopeByTitle($query)
    {
        $query->orderBy('title', 'asc')->orderBy('id', 'asc');
    }

    // relatedProducts
    public function getRelatedProductsAttribute()
    {
        // get 10 random from same category and tag and not the same product.
        // Memoised: the resource reads this twice, which used to run the random
        // query twice and could return two different sets.
        if ($this->relationLoaded('relatedProducts')) {
            return $this->getRelation('relatedProducts');
        }

        $related = Product::active()
            ->withListRelations()
            ->byCategory($this->categories->first()->id)
            ->byTag($this->tag_id)
            ->where('id', '<>', $this->id)
            ->inRandomOrder()
            ->limit(10)
            ->get();

        $this->setRelation('relatedProducts', $related);

        return $related;
    }
}
