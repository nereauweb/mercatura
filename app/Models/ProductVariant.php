<?php

namespace App\Models;

use App\Support\CaughtExceptionLogger;
use App\Support\Connectors\CustomizationPipeline;
use App\Support\Connectors\MarkupRules;
use App\Support\ImportConnectors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property-read \App\Models\Customizations\Customization|null $highestMinimumCustomization
 */
class ProductVariant extends Model implements HasMedia
{
    use InteractsWithMedia;
    use SoftDeletes;

    protected $casts = [
        'active' => 'boolean',
        'stock' => 'integer',
        'next_stock_quantity' => 'integer',
    ];

    public const MEDIA_CONVERSION_THUMB = 'thumb';

    public const MEDIA_CONVERSION_WEB = 'web';

    public const MEDIA_CONVERSION_LARGE = 'large';

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion(self::MEDIA_CONVERSION_THUMB)
            ->width(320)
            ->height(320)
            ->format('webp')
            ->quality(80)
            ->nonQueued();

        $this->addMediaConversion(self::MEDIA_CONVERSION_WEB)
            ->queued()
            ->width(800)
            ->format('webp')
            ->quality(80);

        $this->addMediaConversion(self::MEDIA_CONVERSION_LARGE)
            ->queued()
            ->width(1600)
            ->format('webp')
            ->quality(80);
    }

    /** URL of a named conversion, falling back to the original when it has not been generated yet. */
    public function conversionUrl(Media $media, string $conversion): string
    {
        return $media->hasGeneratedConversion($conversion) ? $media->getUrl($conversion) : $media->getUrl();
    }

    protected $table = 'products_variants';

    protected $fillable = [
        'product_id', // bigint unsigned
        'sku',
        'active',
        'isSale', // boolean
        'color_id', // bigint unsigned
        'size_id', // bigint unsigned
        'stock',
        'next_stock_date',
        'next_stock_quantity',
        'source',
        'source_sku',
        'gtin', // EAN/UPC, valid codes only (App\Support\Gtin)
    ];

    /** Fallback size id ("one size") when a variant is saved without one; see mercatura.catalog.one_size_id. */
    public const DEFAULT_UNIQUE_SIZE_ID = 52;

    protected static function booted(): void
    {
        static::saving(function (self $variant) {
            if ($variant->size_id === null) {
                $variant->size_id = (int) config('mercatura.catalog.one_size_id', self::DEFAULT_UNIQUE_SIZE_ID);
            }
        });
    }

    public static function nextId()
    {
        return static::max('id') + 1;
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /** @return BelongsTo<ProductColor, $this> */
    public function color(): BelongsTo
    {
        return $this->belongsTo(ProductColor::class, 'color_id');
    }

    /** @return BelongsTo<ProductSize, $this> */
    public function size(): BelongsTo
    {
        return $this->belongsTo(ProductSize::class, 'size_id');
    }

    /** The second image of the variant, for the card hover (docs/04 §4.3); null when there is one image only. */
    public function hoverImage(bool $thumb = true): ?string
    {
        $media = $this->getMedia('image')->get(1);
        if ($media === null) {
            return null;
        }

        return $thumb ? $this->conversionUrl($media, self::MEDIA_CONVERSION_THUMB) : $media->getUrl();
    }

    public function cover($thumb_url = false)
    {
        $images = $this->getMedia('image');
        if (! isset($images) || ! isset($images[0]) || empty($images)) {
            return false;
        }
        if ($thumb_url) {
            return $this->conversionUrl($images[0], self::MEDIA_CONVERSION_THUMB);
        }

        return $images[0]->getUrl();
    }

    public function attributes(): BelongsToMany
    {
        return $this->belongsToMany('App\Models\ProductAttribute', 'products_variants_attributes', 'variant_id', 'attribute_id')->using(ProductAttributeVariantValue::class)->withPivot('value');
    }

    public function attribute($id)
    {
        $attribute_query = DB::table('products_variants_attributes')
            ->where('products_variants_attributes.attribute_id', $id)
            ->where('products_variants_attributes.variant_id', $this->id)
            ->first();

        return $attribute_query;
    }

    public function attribute_value($id)
    {
        $attribute = $this->attribute($id);
        if ($attribute) {
            return $attribute->value;
        }

        return false;
    }

    /** @return HasMany<ProductVariantPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany('App\Models\ProductVariantPrice', 'variant_id');
    }

    public function ordered_prices($order = 'asc')
    {
        return $this->prices()->orderBy('from_quantity', $order)->get();
    }

    public function min_quantity()
    {
        // return $this->prices()->orderBy('price','DESC')->first()->price;
        $lowestQuantity = $this->lowestQuantity;
        if (! $lowestQuantity) {
            return 0;
        }

        return $lowestQuantity->from_quantity;
    }

    public function minCustomizationQuantity()
    {
        $default_printing = $this->defaultCustomization();
        if ($default_printing) {
            if ($default_printing->minimum_quantity > 0) {
                return $default_printing->minimum_quantity;
            }
        }

        return 1;
    }

    /** @return HasOne<ProductVariantPrice, $this> */
    public function lowestQuantity(): HasOne
    {
        return $this->hasOne(ProductVariantPrice::class, 'variant_id')->ofMany('from_quantity', 'min');
    }

    public function highestQuantity()
    {
        return $this->stock + $this->next_stock_quantity;
    }

    /** @return HasOne<ProductVariantPrice, $this> */
    public function lowestPrice(): HasOne
    {
        return $this->hasOne(ProductVariantPrice::class, 'variant_id')->ofMany('price', 'min');
    }

    public function min_price()
    {
        return $this->lowestPrice->price ?? 0;
    }

    /** @return HasOne<ProductVariantPrice, $this> */
    public function highestPrice(): HasOne
    {
        return $this->hasOne(ProductVariantPrice::class, 'variant_id')->ofMany('price', 'max');
    }

    public function max_price()
    {
        return $this->highestPrice->price ?? 0;
    }

    /**
     * The markup percent of a line of this article: the band is chosen on the line value
     * (MarkupRules::condition), which includes the unit cost of the chosen customizations
     * when config pricing.markup_basis is 'line'.
     */
    public function get_markup_percent($quantity, $original_price = false, float $customization_unit_cost = 0.0)
    {
        if (! $original_price) {
            $original_price = 0;
            foreach ($this->prices()->orderBy('from_quantity', 'desc')->get() as $price) {
                if (intval($price->from_quantity) <= intval($quantity)) {
                    $original_price = $price->original_price;
                    break;
                }
            }
        }

        return app(MarkupRules::class)->percent(MarkupRules::condition($quantity, (float) $original_price, $customization_unit_cost), $this->source, $this->sku);
    }

    public function price_per_quantity($quantity, $use_original_price = false, $markup_percent = false, $with_default_printing = false, $with_default_princing_setup = false)
    {
        $original_price = 0;
        foreach ($this->prices()->orderBy('from_quantity', 'desc')->get() as $price) {
            if (intval($price->from_quantity) <= intval($quantity)) {
                // return floatval($use_original_price ? $price->original_price : $price->price);
                $original_price = $price->original_price;
                if ($use_original_price) {
                    return $original_price;
                }
                $neutral_price = $original_price;

                $default_print_color = null;
                if ($with_default_printing) {
                    $default_printing = $this->defaultCustomization();
                    if (! $default_printing) {
                        Log::warning('ProductVariant price_per_quantity: skipped default printing add-on', [
                            'reason' => 'no_printing',
                            'variant_id' => $this->id,
                            'sku' => $this->sku,
                            'quantity' => $quantity,
                        ]);
                    } else {
                        $default_area = $default_printing->areas()->first();
                        if (! $default_area) {
                            Log::warning('ProductVariant price_per_quantity: skipped default printing add-on', [
                                'reason' => 'no_print_size',
                                'variant_id' => $this->id,
                                'sku' => $this->sku,
                                'printing_id' => $default_printing->id,
                                'quantity' => $quantity,
                            ]);
                        } else {
                            $default_print_color = $default_area->options()->first();
                            if (! $default_print_color) {
                                Log::warning('ProductVariant price_per_quantity: skipped default printing add-on', [
                                    'reason' => 'no_print_color',
                                    'variant_id' => $this->id,
                                    'sku' => $this->sku,
                                    'printing_size_id' => $default_area->id,
                                    'quantity' => $quantity,
                                ]);
                            } else {
                                try {
                                    $default_print_costs = $default_print_color->priceFor($quantity, $quantity, $with_packaging = false, $use_original_price = true);
                                    $original_price += $default_print_costs['unit_price'];
                                } catch (\Throwable $e) {
                                    CaughtExceptionLogger::error('ProductVariant::price_per_quantity priceFor failed', $e, [
                                        'reason' => 'print_price_failed',
                                        'variant_id' => $this->id,
                                        'sku' => $this->sku,
                                        'printing_color_id' => $default_print_color->id,
                                        'quantity' => $quantity,
                                    ]);
                                }
                            }
                        }
                    }
                }
                if (! $markup_percent) {
                    // The band follows the line value, customization included (pricing.markup_basis).
                    $markup_percent = $this->get_markup_percent($quantity, $neutral_price, (float) $original_price - (float) $neutral_price);
                }
                $markup = round($original_price * ($markup_percent / 100), 2);
                if ($with_default_princing_setup && $default_print_color) {
                    return $original_price + $markup + ($default_print_color->setup / $quantity);
                }

                return $original_price + $markup;
            }
        }

        return 0;
    }

    public function additional_unit_costs_per_quantity($quantity)
    {
        foreach ($this->prices()->orderBy('from_quantity', 'desc')->get() as $price) {
            if (intval($price->from_quantity) <= intval($quantity)) {
                return $price->included_additional_costs;
            }
        }

        return 0;
    }

    public function defaultCustomization()
    {
        $default_printing = $this->customizations()->where('is_default', true)->first();
        if ($default_printing) {
            return $default_printing;
        }

        return $this->customizations()->first();
    }

    /** @return HasMany<\App\Models\Customizations\Customization, $this> */
    public function customizations(): HasMany
    {
        $relation = $this->HasMany(\App\Models\Customizations\Customization::class, 'variant_id');
        CustomizationPipeline::apply($relation->getQuery());

        return $relation;
    }

    /**
     * Live-pipeline rows including the inactive ones (admin).
     *
     * @return HasMany<\App\Models\Customizations\Customization, $this>
     */
    public function allCustomizations(): HasMany
    {
        $relation = $this->HasMany(\App\Models\Customizations\Customization::class, 'variant_id');
        CustomizationPipeline::apply($relation->getQuery(), false);

        return $relation;
    }

    public function maxCustomizationMinimumQuantity()
    {
        return $this->highestMinimumCustomization->minimum_quantity ?? 0;
    }

    /**
     * The live customization with the highest minimum quantity. The pipeline
     * constraints go inside ofMany's aggregate subqueries: applied only to the
     * outer query, the aggregate could pick an inactive or non-live row (e.g.
     * the highest id among equal minimums) that the outer filter then drops,
     * leaving the relation null while live rows exist.
     *
     * @return HasOne<\App\Models\Customizations\Customization, $this>
     */
    public function highestMinimumCustomization(): HasOne
    {
        return $this->hasOne(\App\Models\Customizations\Customization::class, 'variant_id')
            ->ofMany(['minimum_quantity' => 'max'], function (\Illuminate\Database\Eloquent\Builder $query): void {
                CustomizationPipeline::apply($query);
            });
    }

    /** Raw supplier data kept by the source connector, for the admin. @return array<string, mixed> */
    public function raw_import_data()
    {
        return app(ImportConnectors::class)->forSource($this->source)?->rawVariantData($this) ?? [];
    }

    public function normalized_variant()
    {
        return \App\Models\ImportData\NormalizedProductVariant::where('source_id', $this->source_sku)->orderBy('last_seen_active', 'desc')->first();
    }

    /** Dimensions label from the source connector, or false when none. */
    public function dimensions()
    {
        return app(ImportConnectors::class)->forSource($this->source)?->variantDimensions($this) ?? false;
    }

    /* LABEL ATTRIBUTES */

    /** Same window as the product (config mercatura.catalog.new_days). */
    public function isNew()
    {
        return strtotime($this->created_at) > Product::newSince()->getTimestamp();
    }

    public function isSale()
    {
        return $this->isSale == 1 || $this->isSale == 2 ? true : false;
    }
}
