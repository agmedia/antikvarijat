<?php

namespace App\Models\Front\Catalog;

use App\Helpers\Currency;
use App\Helpers\LocaleHelper;
use App\Models\Concerns\CachesRouteBinding;
use App\Models\Back\Catalog\Product\ProductAction;
use App\Models\Back\Settings\Settings;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Bouncer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use App\Models\ProductReview;
use App\Models\ProductAnchorPrice;

/**
 *
 */
class Product extends Model
{
    use CachesRouteBinding;

    /**
     * @var string
     */
    protected $table = 'products';

    protected $casts = [
        'tags' => 'array',   // onda $prod->tags vraća array
        'delivery_in_7_days' => 'boolean',
    ];

    /**
     * @var array
     */
    protected $guarded = ['id', 'created_at', 'updated_at'];

    /**
     * @var array
     */
    protected $hidden = ['skl', 'anchorPrice'];

    /**
     * @var string[]
     */
    protected $appends = [
        'eur_price',
        'eur_special',
        'main_price',
        'main_price_text',
        'main_special',
        'main_special_text',
        'secondary_price',
        'secondary_price_text',
        'secondary_special',
        'secondary_special_text',
        'anchor_price_text',
    ];

    /**
     * @var
     */
    protected $eur;

    protected bool $resolvedCategoryLoaded = false;

    protected bool $resolvedSubcategoryLoaded = false;

    protected ?Category $resolvedCategory = null;

    protected ?Category $resolvedSubcategory = null;

    protected static function booted()
    {
        static::addGlobalScope('anchor-price', function (Builder $query) {
            if (config('price_lists.enabled')) {
                // One indexed batch lookup per collection, never one query per tile.
                $query->with('anchorPrice');
            }
        });
    }

    public function anchorPrice()
    {
        return $this->hasOne(ProductAnchorPrice::class, 'product_id');
    }

    public function getAnchorPriceTextAttribute(): ?string
    {
        if (! config('price_lists.enabled') || ! $this->relationLoaded('anchorPrice') || ! $this->anchorPrice) {
            return null;
        }
        $anchor = $this->anchorPrice;
        $date = Carbon::parse($anchor->reference_date)->format('d.m.Y.');
        $amount = number_format((float) $anchor->price, 2, ',', '.') . ' €';

        return (LocaleHelper::isEnglish() ? 'Price on ' : 'Cijena na ') . $date . ': ' . $amount;
    }


    /**
     * Get the route key for the model.
     *
     * @return string
     */
    public function getRouteKeyName()
    {
        return 'slug';
    }

    public function reviews()
    {
        return $this->hasMany(ProductReview::class, 'product_id');
    }

    public function approvedReviews()
    {
        return $this->reviews()->approved()->latest('approved_at');
    }

    public function scopeWithReviewSummary(Builder $query): Builder
    {
        return $query
            ->withCount([
                'reviews as approved_reviews_count' => fn ($reviews) => $reviews->approved(),
            ])
            ->withAvg([
                'reviews as approved_reviews_average' => fn ($reviews) => $reviews->approved(),
            ], 'rating');
    }

    public function getNameAttribute($value)
    {
        return LocaleHelper::localizedField($this, 'name', true);
    }

    public function getDescriptionAttribute($value)
    {
        return LocaleHelper::localizedProductDescription($this);
    }

    public function getSlugAttribute($value)
    {
        return LocaleHelper::isEnglish() ? LocaleHelper::routeKey($this, LocaleHelper::ENGLISH_LOCALE) : $value;
    }

    public function getUrlAttribute($value)
    {
        return LocaleHelper::productPath($this, $value);
    }

    public function getMetaTitleAttribute($value)
    {
        return LocaleHelper::localizedField($this, 'meta_title', true);
    }

    public function getMetaDescriptionAttribute($value)
    {
        return LocaleHelper::localizedField($this, 'meta_description', true);
    }

    public function getCategoryStringAttribute($value)
    {
        return LocaleHelper::categoryString($this, $value);
    }


    /**
     * @return Collection|string
     */
    public function getMainPriceAttribute()
    {
        return Currency::main($this->price);
    }


    /**
     * @return Collection|string
     */
    public function getMainPriceTextAttribute()
    {
        return Currency::main($this->price, true);
    }


    /**
     * @return Collection|string
     */
    public function getMainSpecialAttribute()
    {
        return Currency::main($this->special());
    }


    /**
     * @return Collection|string
     */
    public function getMainSpecialTextAttribute()
    {
        return Currency::main($this->special(), true);
    }


    /**
     * @return Collection|string
     */
    public function getSecondaryPriceAttribute()
    {
        return Currency::secondary($this->price);
    }


    /**
     * @return Collection|string
     */
    public function getSecondaryPriceTextAttribute()
    {
        return Currency::secondary($this->price, true);
    }


    /**
     * @return Collection|string
     */
    public function getSecondarySpecialAttribute()
    {
        return Currency::secondary($this->special());
    }


    /**
     * @return Collection|string
     */
    public function getSecondarySpecialTextAttribute()
    {
        return Currency::secondary($this->special(), true);
    }


    /**
     * @return string
     */
    public function getEurPriceAttribute()
    {
        $this->eur = Settings::get('currency', 'list')->where('code', 'EUR')->first();

        if (isset($this->eur->status) && $this->eur->status) {
            return number_format(($this->price * $this->eur->value), 2);
        }

        return null;
    }

    /**
     * @return string
     */
    public function getEurSpecialAttribute()
    {
        $this->eur = Settings::get('currency', 'list')->where('code', 'EUR')->first();

        if (isset($this->eur->status) && $this->eur->status) {
            return number_format(($this->special() * $this->eur->value), 2);
        }

        return null;
    }


    /**
     * @param $value
     *
     * @return array|string|string[]
     */
    public function getImageAttribute($value)
    {
        return config('settings.images_domain') . str_replace('.jpg', '.webp', $value);
    }


    /**
     * @param $value
     *
     * @return array|string|string[]
     */
    public function getThumbAttribute($value)
    {
        return str_replace('.webp', '-thumb.webp', $this->image);
    }


    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function images()
    {
        return $this->hasMany(ProductImage::class, 'product_id')->where('published', 1)->orderBy('sort_order');
    }



    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function action()
    {
        return $this->belongsTo(ProductAction::class, 'action_id', 'id')
            ->where('status', 1);
    }

    /**
     * @return false|float|int|mixed
     */
    public function special()
    {
        $action = $this->action;
        $coupon_session_key = config('session.cart') . '_coupon';
        $coupon_ok = false;

        if ( ! $action || ($action && ! $action->coupon)) {
            $coupon_ok = true;
        }

        if (isset($action->status) && $action->status) {
            if ((isset($action->coupon) && $action->coupon) && session()->has($coupon_session_key) && session($coupon_session_key) == $action->coupon) {
                $coupon_ok = true;
            }
        }

        // If special is set, return special.
        if ($this->special && $coupon_ok) {
            $from = now()->subDay();
            $to = now()->addDay();

            if ($this->special_from && $this->special_from != '0000-00-00 00:00:00') {
                $from = Carbon::make($this->special_from);
            }
            if ($this->special_to && $this->special_to != '0000-00-00 00:00:00') {
                $to = Carbon::make($this->special_to);
            }

            if ($from <= now() && now() <= $to) {
                return $this->special;
            }
        }

        return $this->price;
    }


    /**
     * @return string
     */
    public function coupon(): string
    {
        $action = $this->action;
        $coupon_session_key = config('session.cart') . '_coupon';
        $coupon_ok = '';

        if ( ! $action || ($action && ! $action->coupon)) {
            $coupon_ok = '';
        }

        if ($action && $action->status) {
            if ((isset($action->coupon) && $action->coupon) && session()->has($coupon_session_key) && session($coupon_session_key) == $action->coupon) {
                $coupon_ok = true;
            }
        }

        return $coupon_ok;
    }



    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function author()
    {
        return $this->hasOne(Author::class, 'id', 'author_id');
    }


    /**
     * Translators credited for this product, in display order.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function translators()
    {
        return $this->belongsToMany(
            Translator::class,
            'product_translator',
            'product_id',
            'translator_id'
        )
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('product_translator.sort_order')
            ->orderBy('translators.id');
    }


    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function publisher()
    {
        return $this->hasOne(Publisher::class, 'id', 'publisher_id');
    }


    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
     */
    public function categories()
    {
        return $this->hasManyThrough(Category::class, CategoryProducts::class, 'product_id', 'id', 'id', 'category_id');
    }


    /**
     * @return Model|\Illuminate\Database\Eloquent\Relations\HasOneThrough|\Illuminate\Database\Query\Builder|mixed|object|null
     */
    public function category()
    {
        if ($this->resolvedCategoryLoaded) {
            return $this->resolvedCategory;
        }

        $this->resolvedCategoryLoaded = true;

        if ($this->relationLoaded('categories')) {
            return $this->resolvedCategory = $this->categories->firstWhere('parent_id', 0);
        }

        return $this->resolvedCategory = $this->hasOneThrough(Category::class, CategoryProducts::class, 'product_id', 'id', 'id', 'category_id')
            ->where('parent_id', 0)
            ->first();
    }


    /**
     * @return Model|\Illuminate\Database\Eloquent\Relations\HasOneThrough|\Illuminate\Database\Query\Builder|mixed|object|null
     */
    public function subcategory()
    {
        if ($this->resolvedSubcategoryLoaded) {
            return $this->resolvedSubcategory;
        }

        $this->resolvedSubcategoryLoaded = true;

        if ($this->relationLoaded('categories')) {
            return $this->resolvedSubcategory = $this->categories->first(function ($category) {
                return (int) $category->parent_id !== 0;
            });
        }

        return $this->resolvedSubcategory = $this->hasOneThrough(Category::class, CategoryProducts::class, 'product_id', 'id', 'id', 'category_id')
            ->where('parent_id', '!=', 0)
            ->first();
    }


    /**
     * @return string
     */
    public function priceString(?string $price = null)
    {
        if ($price) {
            $set = explode('.', $price);

            if ( ! isset($set[1])) {
                $set[1] = '00';
            }

            return number_format($price, 0, '', '.') . ',' . substr($set[1], 0, 2) . ' kn';
        }

        $set = explode('.', $this->price);

        return number_format($this->price, 0, '', '.') . ',' . substr($set[1], 0, 2) . ' kn';
    }


    /**
     * @param int $id
     *
     * @return mixed
     */
    public function tax(int $id)
    {
        return Settings::get('tax', 'list')->where('id', $id)->first();
    }


    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeOnAction($query)
    {
        $actions = ProductAction::active()->pluck('product_id');

        if ($actions->count() < 8) {
            $count = 8 - $actions->count();

            for ($i = 0; $i < $count; $i++) {
                $product = Product::whereNotIn('id', $actions)->inRandomOrder()->limit(1)->pluck('id');
                $actions->push($product[0]);
            }
        }

        return $query->whereIn('id', $actions)->with('action');
    }


    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 1)->where('price', '!=', 0);
    }


    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeInactive(Builder $query): Builder
    {
        return $query->where('status', 0);
    }


    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeHasStock(Builder $query): Builder
    {
        return $query->where('quantity', '>', 0);
    }


    /**
     * Exclude products without a configured primary image from visual widgets.
     */
    public function scopeHasImage(Builder $query): Builder
    {
        return $query->whereNotNull('image')->where('image', '!=', '');
    }


    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeLast(Builder $query, $count = 12): Builder
    {
        return $query->where('status', 1)->orderBy('updated_at', 'desc')->limit($count);
    }


    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeCreated($query, $count = 9)
    {
        return $query->where('status', 1)->orderBy('created_at', 'desc')->limit($count);
    }


    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('quantity', '>', 0);
    }


    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopePopular(Builder $query, $count = 12): Builder
    {
        return $query->where('status', 1)->orderBy('viewed', 'desc')->limit($count);
    }


    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeTopPonuda(Builder $query, $count = 12): Builder
    {
        return $query->where('status', 1)->where('topponuda', 1)->orderBy('updated_at', 'desc')->limit($count);
    }


    /**
     * @param Builder $query
     *
     * @return Builder
     */
    public function scopeBasicData(Builder $query): Builder
    {
        return $query->select('id', 'name', 'name_en', 'slug', 'slug_en', 'url', 'url_en', 'image', 'price', 'special', 'author_id');
    }

    /*******************************************************************************
    *                                Copyright : AGmedia                           *
    *                              email: filip@agmedia.hr                         *
    *******************************************************************************/

    /**
     * @param Request         $request
     * @param Collection|null $ids
     *
     * @return Builder
     */
    public function filter(Request $request, ?Collection $ids = null): Builder
    {
        $query = $this->newQuery();

        $query->active();

        $searchTerm = trim((string) $request->input(config('settings.search_keyword', 'pojam'), ''));
        $exactSkuIds = $searchTerm !== ''
            ? self::query()->active()->where('sku', $searchTerm)->pluck('id')
            : collect();

        if ($searchTerm !== '' && LocaleHelper::isEnglish()) {
            $query->where(function ($query) use ($searchTerm) {
                $query->where('name', 'like', '%' . $searchTerm . '%')
                    ->orWhere('name_en', 'like', '%' . $searchTerm . '%')
                    ->orWhere('description_en', 'like', '%' . $searchTerm . '%')
                    ->orWhere('sku', $searchTerm)
                    ->orWhereHas('translators', function (Builder $translators) use ($searchTerm) {
                        $translators->where('title', 'like', '%' . $searchTerm . '%');
                    });
            });
        }

        if ($exactSkuIds->isNotEmpty()) {
            $query->where(function ($query) use ($exactSkuIds) {
                $query->hasStock()->orWhereIn('id', $exactSkuIds);
            });
        } else {
            $query->hasStock();
        }

        if ($ids && $ids->count() && ! \request()->has('pojam')) {
            $query->whereIn('id', $ids->unique());
        }

        if ($request->has('ids') && $request->input('ids') != '') {
            $_ids = explode(',', substr($request->input('ids'), 1, -1));
            $query->whereIn('id', collect($_ids)->unique());
        }

        if ($request->has('group')) {
            // Akcije
            if ($request->input('group') == 'snizenja') {
                $query->where('special', '!=', '')
                      ->where(function ($query) {
                          $query->whereDate('special_from', '<=', now())->orWhereNull('special_from');
                      })
                      ->where(function ($query) {
                          $query->whereDate('special_to', '>=', now())->orWhereNull('special_to');
                      });
            } else {
                // Kategorija...
                $group = $request->input('group');

                if ($group == 'zemljovidi-i-vedute') {
                    $group = 'Zemljovidi i vedute';
                }

                $query->whereHas('categories', function ($query) use ($group) {
                    $query->where('group', $group);
                });
            }
        }

        if ($request->has('cat')) {
            $query->whereHas('categories', function ($query) use ($request) {
                $query->where('category_id', $request->input('cat'));
            });
        }

        if ($request->has('subcat')) {
            $query->whereHas('categories', function ($query) use ($request) {
                $query->where('category_id', $request->input('subcat'));
            });
        }

        if ($request->has('autor')) {
            $auts = [];

            foreach ($request->input('autor') as $key => $item) {
                if (isset($item->id)) {
                    array_push($auts, $item->id);
                } else {
                    array_push($auts, $key);
                }
            }

            $query->whereIn('author_id', $auts);
        }

        if ($request->has('nakladnik')) {
            $pubs = [];

            foreach ($request->input('nakladnik') as $key => $item) {
                if (isset($item->id)) {
                    array_push($pubs, $item->id);
                } else {
                    array_push($pubs, $key);
                }
            }

            $query->whereIn('publisher_id', $pubs);
        }

        if ($request->has('prevoditelj')) {
            $translatorInput = $request->input('prevoditelj', []);

            if (is_string($translatorInput)) {
                $translatorInput = explode('+', $translatorInput);
            }

            $translatorIds = collect($translatorInput)
                ->map(function ($item, $key) {
                    if (is_object($item) && isset($item->id)) {
                        return (int) $item->id;
                    }

                    if (is_array($item) && isset($item['id'])) {
                        return (int) $item['id'];
                    }

                    if (is_numeric($item)) {
                        return (int) $item;
                    }

                    return is_numeric($key) ? null : (int) $key;
                })
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values();

            if ($translatorIds->isNotEmpty()) {
                $query->whereHas('translators', function (Builder $translators) use ($translatorIds) {
                    $translators->whereIn('translators.id', $translatorIds);
                });
            }
        }

        if ($request->has('start')) {
            $query->where('year', '>=', $request->input('start'));
        }

        if ($request->has('end')) {
            $query->where('year', '<=', $request->input('end'));
        }

        foreach ([
            'pismo' => 'letter',
            'stanje' => 'condition',
            'uvez' => 'binding',
        ] as $parameter => $column) {
            if ($request->filled($parameter)) {
                $query->where($column, (string) $request->input($parameter));
            }
        }

        $sort = $request->input('sort');

        if (is_string($sort) && $sort !== '' && $this->applyCatalogSort($query, $sort)) {
            return $query;
        }

        if ($request->boolean('_default_sort_latest')) {
            $query->orderBy('updated_at', 'desc');

            return $query;
        }

        $query->orderBy('updated_at', 'desc');

        return $query;
    }

    private function applyCatalogSort(Builder $query, string $sort): bool
    {
        switch ($sort) {
            case 'price_up':
                $query->orderBy('price');
                return true;

            case 'price_down':
                $query->orderBy('price', 'desc');
                return true;

            case 'naziv_up':
                $query->orderBy('name');
                return true;

            case 'naziv_down':
                $query->orderBy('name', 'desc');
                return true;

            case 'novi':
                $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');
                return true;
        }

        return false;
    }


    /*******************************************************************************
     *                                Copyright : AGmedia                           *
     *                              email: filip@agmedia.hr                         *
     *******************************************************************************/
    // Static functions

    /**
     * @return mixed
     */
    public static function getMenu()
    {
        return self::where('status', 1)->select('id', 'name')->get();
    }


    /**
     * Return the list usually for
     * select or autocomplete html element.
     *
     * @return \Illuminate\Database\Eloquent\Builder[]|\Illuminate\Database\Eloquent\Collection
     */
    public static function list()
    {
        $query = (new self())->newQuery();

        return $query->where('status', 1)->select('id', 'name')->get();
    }

}
