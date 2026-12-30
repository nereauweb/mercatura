<?php

namespace App\Models;

use App\Models\Concerns\HasSeoFields;
use App\Models\Concerns\RedirectsOldSlugs;
use App\Support\CanonicalUrl;
use App\Support\CaughtExceptionLogger;
use App\Support\Connectors\CustomizationPipeline;
use App\Support\ImportConnectors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Laravel\Scout\Attributes\SearchUsingFullText;
use Laravel\Scout\Attributes\SearchUsingPrefix;
use Laravel\Scout\Searchable;

/**
 * @property string|null $default_customization_technique
 * @property string|null $default_customization_position
 * @property bool $quote_only
 */
class Product extends Model
{
    use HasSeoFields;
    use RedirectsOldSlugs;
    use Searchable;
    use SoftDeletes;

    // isGreen/isPromo/isBestseller and isSale are not booleans: the import and the
    // legacy admin store forced values (-1, 2) in them. They stay integers until v2b.3.
    protected $casts = [
        'active' => 'boolean',
        'full_update' => 'boolean',
        'noindex' => 'boolean',
    ];

    public static function pathForSlug(string $slug): string
    {
        return '/prodotti/'.$slug;
    }

    protected $table = 'products';

    protected $attributes = [
        'isGreen' => false,
        'isBestseller' => false,
    ];

    protected $fillable = [
        'sku', // string
        'source', // connector key (or its legacy spelling) or 'own'
        'subsource',
        'source_sku',
        'active',
        'forced_status', // enum: 'none','active', 'disabled'
        'name', // string
        'description', // text
        'cover_url', // bigint unsigned
        'slug', // string
        'seo_title', // string
        'seo_description', // string
        'main_variant_id',  // bigint unsigned
        'variants_min_price',
        'variants_max_price',
        'variants_colors',
        'brand',
        'brand_image',
        'brand_id',
        'canonical_url',
        'noindex',
        'og_title',
        'og_description',
        'og_image',
        'supplier_info', // text
        'default_customization_technique',
        'default_customization_position',
        'full_update',
        'isGreen', // boolean
        'isPromo', // boolean
        'isBestseller', // boolean
        'quote_only', // boolean: no direct purchase, quote requests only (docs/04 §4.3)
    ];

    public function searchableAs(): string
    {
        return 'products';
    }

    public function shouldBeSearchable(): bool
    {
        return $this->active ? true : false;
    }

    /**
     * Drop switched-off products from the search index. scout:import only
     * adds the active ones and query updates (import, bulk actions) skip the
     * model events that would remove them.
     */
    public static function removeInactiveFromSearch(): void
    {
        self::query()->where('active', 0)->chunkById(500, function ($products): void {
            $first = $products->first();
            if ($first instanceof self) {
                $first->searchableUsing()->delete($products);
            }
        });
    }

    #[SearchUsingPrefix(['sku'])]
    #[SearchUsingFullText(['name', 'description'])]
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'variants_sku' => implode(',', $this->variants()->pluck('sku')->toArray()),
            'name' => $this->name,
            'description' => $this->description,
            'cover' => url('/').$this->cover(true),
            'link' => url('/').'/prodotti/'.$this->slug(),
            'price' => $this->formatted_min_price(),
        ];
    }

    // todo: implement cover
    public function cover($url = false, $regenerate = false, $regenerate_main_variant = false, $full_image = false)
    {
        if ($url && $this->cover_url && ! $regenerate && ! $full_image) {
            return $this->cover_url;
        }
        $main_variant = $this->main_variant($regenerate_main_variant);
        if (! $main_variant) {
            return false;
        }
        if ($url) {
            $cover = $main_variant->getFirstMedia('image');
            if (! $cover) {
                return false;
            }
            $this->cover_url = $full_image ? $cover->getUrl() : $main_variant->conversionUrl($cover, ProductVariant::MEDIA_CONVERSION_THUMB);
            $this->cover_url = str_replace(url('/'), '', $this->cover_url);
            $this->save();

            return $this->cover_url;
        }

        return $main_variant->getFirstMedia('image');
    }

    public function slug($regenerate = false)
    {
        if (! $this->slug || $regenerate) {
            /*
            $this->slug = str_replace(' ','-',\Normalizer::normalize( $this->name, \Normalizer::FORM_C )) . '-' . str_replace(' ','-',$this->sku);
            */
            $this->slug = urlencode(preg_replace('/[^A-Za-z0-9\-]/', '', str_replace(' ', '-', $this->name).'-'.$this->sku));
            $this->save();
        }

        return $this->slug;
    }

    public function canonical_url(): string
    {
        return $this->resolvedCanonicalUrl(CanonicalUrl::absolute('/prodotti/'.$this->slug()));
    }

    /**
     * Ottiene le informazioni dell'immagine per Open Graph
     *
     * @return array|null Array con 'url', 'width', 'height', 'type' oppure null se l'immagine non è disponibile
     */
    public function getOpenGraphImageInfo()
    {
        $cover_path = $this->cover(true, false, false, true);
        if (! $cover_path) {
            return null;
        }

        // Genera URL assoluto HTTPS per l'immagine
        // Se il percorso inizia con /, usa secure_asset, altrimenti usa secure_url
        if (str_starts_with($cover_path, '/')) {
            $cover_url = secure_asset(ltrim($cover_path, '/'));
        } elseif (str_starts_with($cover_path, 'http://') || str_starts_with($cover_path, 'https://')) {
            // Se è già un URL completo, assicurati che sia HTTPS
            $cover_url = str_replace('http://', 'https://', $cover_path);
        } else {
            $cover_url = secure_url($cover_path);
        }
        $image_width = 1200;
        $image_height = 630;
        $image_type = 'image/jpeg';

        $main_variant = $this->main_variant();
        if ($main_variant) {
            $cover_media = $main_variant->getFirstMedia('image');
            if ($cover_media) {
                try {
                    $image_path = $cover_media->getPath();
                    if (file_exists($image_path)) {
                        $image_info = getimagesize($image_path);
                        if ($image_info) {
                            $image_width = $image_info[0];
                            $image_height = $image_info[1];
                            $image_type = $image_info['mime'];
                        }
                    }
                } catch (\Exception $e) {
                    CaughtExceptionLogger::error('Product::cover_metadata getimagesize failed', $e, [
                        'product_id' => $this->id,
                    ]);
                }
            }
        }

        return [
            'url' => $cover_url,
            'width' => $image_width,
            'height' => $image_height,
            'type' => $image_type,
        ];
    }

    /* CATEGORIES */

    /** @return BelongsToMany<Category, $this, ProductCategory> */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class)->using(ProductCategory::class)->withPivot('origin');
    }

    /** The subcategory of the product, or its root category when it has none. */
    public function mainCategory(): ?Category
    {
        return $this->categories()->orderByRaw('categories.parent_id IS NULL')->orderBy('categories.id')->first();
    }

    public function breadcrumb_categories()
    {
        $breadcrumb_categories = [];
        $first_category = $this->categories()->orderBy('parent_id', 'desc')->first();
        if ($first_category) {
            $breadcrumb_categories[] = $first_category;
            if ($first_category->parent_id) {
                $breadcrumb_categories[] = $first_category->parent_category()->first();
            }
        }

        return $breadcrumb_categories;
    }

    public function hasCategory($category)
    {
        return $this->categories->contains($category);
    }

    /* VARIANTS */

    /** @return HasMany<ProductVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id');
    }

    public function active_variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id')->where('active', '1');
    }

    /** @return HasMany<ProductVariant, $this> */
    public function color_variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id')->groupBy('color_id')->where('active', '1');
    }

    /** @return HasMany<ProductVariant, $this> */
    public function size_variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id')->groupBy('size_id')->where('active', '1');
    }

    public function size_variants_count()
    {
        return count($this->size_variants->toArray());
    }

    public function color_variants_stock($color_id)
    {
        return $this->variants()->where('active', '1')->where('color_id', $color_id)->sum('stock');
    }

    public function size_variants_stock($size_id)
    {
        return $this->variants()->where('active', '1')->where('size_id', $color_id)->sum('stock');
    }

    public function variant_by_color_and_size_stock($color_id, $size_id)
    {
        return $this->variants()->where('active', '1')->where('size_id', $color_id)->where('size_id', $color_id)->sum('stock');
    }

    public function all__variants_stock()
    {
        return $this->variants()->where('active', '1')->sum('stock');
    }

    // todo: implement order / main_variant_id
    public function main_variant($regenerate = false)
    {
        // If we have a main_variant_id, check if the variant exists and is active
        if ($this->main_variant_id) {
            $variant = ProductVariant::find($this->main_variant_id);
            // If variant exists and is active → use it (regenerate or not)
            if ($variant && $variant->active) {
                return $variant;
            }
            // Variant not found or not active → fall through to fallback
        }

        // Fallback: try to set another active variant (with media and prices) as main
        $result = $this->set_main_variant(false, true);

        return $result; // ProductVariant or null if no valid variant
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function main_variant_relationship(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'main_variant_id');
    }

    /** @return BelongsToMany<ProductAttribute, $this> */
    public function variant_attributes(): BelongsToMany
    {
        return $this->belongsToMany(ProductAttribute::class, 'products_variants_attributes', 'product_id', 'attribute_id')->withPivot('value');
    }

    /** @return BelongsTo<Brand, $this> */
    public function brandRecord(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function formatted_min_price()
    {
        return $this->variants_min_price && $this->variants_min_price != 0 ? number_format($this->variants_min_price, 2, ',', '.') : '-';
    }

    /**
     * Set the main variant and update price fields and cover
     *
     * @param  int|false  $new_main_variant_id  The new main variant ID, or false to choose randomly
     * @param  bool  $save  Whether to save the changes
     * @return ProductVariant|null The main variant instance
     */
    public function set_main_variant($new_main_variant_id = false, $save = true)
    {
        // If specific variant is provided, use it
        if ($new_main_variant_id !== false) {
            $this->main_variant_id = $new_main_variant_id;
        } else {
            // No specific variant provided, choose one randomly
            // Valid variants must be: active, have media, and have prices
            $valid_variants = $this->active_variants()
                ->whereHas('media')
                ->whereHas('prices')
                ->get();
            if ($valid_variants->isEmpty()) {
                // No valid variants found, reset everything
                $this->variants_min_price = 0;
                $this->variants_max_price = 0;
                $this->cover_url = null;
                $this->active = false;
                if ($save) {
                    $this->save();
                }

                return null;
            }

            // Choose a random variant from valid ones
            $variant = $valid_variants->random();
            $this->main_variant_id = $variant->id;
        }

        // Get the main variant to update prices and cover
        $main_variant = ProductVariant::find($this->main_variant_id);
        if (! $main_variant) {
            // Main variant not found, reset everything
            $this->variants_min_price = 0;
            $this->variants_max_price = 0;
            $this->cover_url = null;
            $this->active = false;
            if ($save) {
                $this->save();
            }

            return null;
        }

        // Get lowest and highest prices from main variant
        $lowest_price = $main_variant->lowestPrice;
        $highest_price = $main_variant->highestPrice;

        // Update price fields
        $this->variants_min_price = $lowest_price ? $lowest_price->price : 0;
        $this->variants_max_price = $highest_price ? $highest_price->price : 0;

        // Update cover from new main variant
        $this->cover(true, true, true); // regenerate cover from new main variant

        // Save changes
        if ($save) {
            $this->save();
        }

        return $main_variant;
    }

    /* LABEL ATTRIBUTES */

    public function isNew()
    {
        return strtotime($this->created_at) > self::newSince()->getTimestamp();
    }

    /** Products created after this moment are "novità" (config mercatura.catalog.new_days). */
    public static function newSince(): \Illuminate\Support\Carbon
    {
        return now()->subDays(max(1, (int) config('mercatura.catalog.new_days', 30)));
    }

    public function isSale()
    {
        return Cache::remember('product_'.$this->id.'_is_sale', now()->addDays(1), function () {
            return self::query()->whereKey($this->id)->onSale()->exists();
        });
    }

    /**
     * "In offerta": an active variant flagged on sale, by the import (1) or
     * forced in the panel (2). Badge, listing filter and CMS page filter.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<self>  $query
     */
    public function scopeOnSale(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->whereHas('variants', fn ($q) => $q->where('active', 1)->whereIn('isSale', [1, 2]));
    }

    public function isBestseller(): bool
    {
        return (bool) ($this->attributes['isBestseller'] ?? false);
    }

    public function isGreen(): bool
    {
        return (bool) ($this->attributes['isGreen'] ?? false);
    }

    public function isPromo(): bool
    {
        return (bool) ($this->attributes['isPromo'] ?? false);
    }

    /** @return HasMany<\App\Models\Customizations\Customization, $this> */
    public function customizations(): HasMany
    {
        $relation = $this->HasMany(\App\Models\Customizations\Customization::class, 'product_id');
        CustomizationPipeline::apply($relation->getQuery());

        return $relation;
    }

    public function defaultCustomization()
    {
        return $this->customizations()->where('is_default', true)->first();
    }

    public function defaultCustomizationTechniqueLabel()
    {
        return $this->defaultCustomization() ? $this->defaultCustomization()->technique_label : false;
    }

    /** Delivery days: the source connector's rule (or 7) plus the default printing's days. */
    public function processing_days($printing = 'default')
    {
        $connector = app(ImportConnectors::class)->forSource($this->source);
        $processing_days = $connector ? $connector->processingDays($this) : \App\Support\Connectors\BaseConnector::DEFAULT_PROCESSING_DAYS;
        if ($this->defaultCustomization() && $printing == 'default') {
            $processing_days += $this->defaultCustomization()->processing_days;
        }

        return $processing_days;
    }

    //
    /** Raw supplier data kept by the source connector, for the admin. @return array<string, mixed> */
    public function raw_import_data()
    {
        return app(ImportConnectors::class)->forSource($this->source)?->rawProductData($this) ?? [];
    }

    public function get_seo_title(): string
    {
        return $this->resolvedSeoTitle($this->nameWithDistinguishingColour());
    }

    /**
     * Suppliers give one name to several products: an article split by colour
     * into separate codes (white or natural edition) is told apart by its colour
     * when it has exactly one and no other active product of that name offers it.
     * Every other duplicate keeps the plain name (content work, not code).
     */
    private function nameWithDistinguishingColour(): string
    {
        $name = (string) $this->name;
        if (! $this->active || ! isset(self::sharedNames()[mb_strtolower(trim($name))])) {
            return $name;
        }
        $colourIds = ProductVariant::query()->where('product_id', $this->id)->where('active', 1)->distinct()->pluck('color_id');
        if ($colourIds->count() !== 1) {
            return $name;
        }
        $colourId = (int) $colourIds->first();
        $sharedByAnother = ProductVariant::query()->where('active', 1)->where('color_id', $colourId)
            ->whereIn('product_id', self::query()->select('id')->where('active', 1)->where('name', $name)->whereKeyNot($this->id))
            ->exists();
        $label = trim((string) ProductColor::query()->whereKey($colourId)->value('label'));

        return $sharedByAnother || $label === '' ? $name : __('frontend.product.seo_title_colour', ['name' => $name, 'colour' => $label]);
    }

    /** @return array<string, bool> lower-cased names of more than one active product (cached for an hour) */
    private static function sharedNames(): array
    {
        return Cache::remember('products.shared_names', now()->addHour(), fn (): array => self::query()
            ->where('active', 1)->select('name')->groupBy('name')->havingRaw('COUNT(*) > 1')->pluck('name')
            ->mapWithKeys(fn ($name): array => [mb_strtolower(trim((string) $name)) => true])->all());
    }

    public function get_seo_description(): string
    {
        return $this->resolvedSeoDescription(
            $this->description,
            __('frontend.product.seo_description_fallback', ['product' => $this->name, 'site' => config('brand.name')]),
            __('frontend.product.seo_description_suffix', ['site' => config('brand.name')]),
            (string) $this->name,
        );
    }
}
