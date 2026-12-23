<?php

namespace App\Models;

use App\Models\Concerns\HasSeoFields;
use App\Models\Concerns\RedirectsOldSlugs;
use App\Support\CanonicalUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Two levels: roots and their children. A product in a child category is
 * always attached to the parent too (import: ProcessNormalizedProductData,
 * panel: SyncProductCategories), so a category's own pivot rows already
 * cover its subcategories.
 */
class Category extends Model
{
    use HasSeoFields;
    use RedirectsOldSlugs;
    use SoftDeletes;

    protected $casts = ['active' => 'boolean', 'noindex' => 'boolean', 'position' => 'integer'];

    public static function pathForSlug(string $slug): string
    {
        return '/categorie/'.$slug;
    }

    protected $table = 'categories';

    protected $fillable = [
        'parent_id',
        'icon',
        'icon_rev',
        'name',
        'description',
        'extra_text',
        'position',
        'active',
        'slug',
        'seo_title', // string
        'seo_description', // string
        'canonical_url',
        'noindex',
        'og_title',
        'og_description',
        'og_image',
    ];

    public $min_products_price;

    public $max_products_price;

    /** @return HasMany<CategoryImportAlias, $this> */
    public function aliases(): HasMany
    {
        return $this->hasMany(CategoryImportAlias::class, 'category_id', 'id');
    }

    /** @return BelongsTo<Category, $this> */
    public function parent_category(): BelongsTo
    {
        return $this->BelongsTo(Category::class, 'parent_id', 'id');
    }

    /** @return HasMany<Category, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id', 'id');
    }

    /** @return HasMany<Category, $this> */
    public function siblings(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id', 'parent_id');
    }

    /** @return HasMany<Category, $this> */
    public function ordered_children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id', 'id')->orderBy('position', 'asc');
    }

    /** @return BelongsToMany<Product, $this, ProductCategory> */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class)->using(ProductCategory::class)->withPivot('origin')->where('products.active', 1);
    }

    /** @return BelongsToMany<Product, $this, ProductCategory> */
    public function ordered_products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class)->using(ProductCategory::class)->withPivot('origin')->where('products.active', 1)->orderBy('category_product.position');
    }

    public function slug()
    {
        if (! $this->slug) {
            $this->slug = str_replace(' ', '-', \Normalizer::normalize($this->name, \Normalizer::FORM_C));
            $this->save();
        }

        return $this->slug;
    }

    public function canonical_url(): string
    {
        return $this->resolvedCanonicalUrl(CanonicalUrl::absolute('/categorie/'.$this->slug()));
    }

    public function get_products_min_max_prices($format = false)
    {
        // Use cached values if available
        if ($this->min_products_price && $this->max_products_price) {
            $min_price = $this->min_products_price;
            $max_price = $this->max_products_price;
        } else {
            // Build category IDs array (current category + children)
            $categories_ids = [$this->id];
            if ($this->children()->exists()) {
                $categories_ids = array_merge($categories_ids, $this->children()->pluck('id')->toArray());
            }

            // Lowest and highest "a partire da" price of the category (the price filter reads that column)
            $price_range = Product::selectRaw('MIN(products.variants_min_price) as min_price, MAX(products.variants_min_price) as max_price')
                ->join('category_product', 'products.id', '=', 'category_product.product_id')
                ->whereIn('category_product.category_id', $categories_ids)
                ->where('products.active', 1)
                ->whereNotNull('products.variants_min_price')
                ->where('products.variants_min_price', '>', 0)
                ->first();

            $min_price = $price_range->min_price ?? 0;
            $max_price = $price_range->max_price ?? 100;

            // Cache the results
            $this->min_products_price = $min_price;
            $this->max_products_price = $max_price;
        }

        if ($format) {
            return [
                $min_price ? number_format($min_price, 2, ',', '.') : '-',
                $max_price ? number_format($max_price, 2, ',', '.') : '-',
            ];
        }

        return [$min_price, $max_price];
    }

    public function get_seo_title(): string
    {
        return $this->resolvedSeoTitle((string) $this->name);
    }

    public function get_seo_description(): string
    {
        return $this->resolvedSeoDescription($this->description, __('frontend.catalog.category_description', ['category' => $this->name, 'site' => config('brand.name')]));
    }
}
