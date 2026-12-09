<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\BrandListingRedirect;
use App\Support\CanonicalRedirect;
use App\Support\CanonicalUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class FrontendListController extends Controller
{
    // by id
    public function index(Request $request, $id)
    {
        return $this->list_page(Category::find($id));
    }

    // by slug
    public function show(Request $request, $slug)
    {
        $category = Category::where('slug', $slug)->first();
        if (! $category) {
            abort(404); // an unknown slug may have a stored redirect (Handler); the full listing lives at /prodotti
        }
        if ($category->slug !== $slug) {
            // The slug lookup ignores case: one URL per category (CLAUDE.md "SEO rules").
            return CanonicalRedirect::to($request, Category::pathForSlug($category->slug));
        }

        return $this->list_page($category);
    }

    // all products; a lone brand filter is the brand page (one URL per entity)
    public function all(Request $request)
    {
        $brandPath = BrandListingRedirect::pathFor($request->query->all());
        if ($brandPath !== null) {
            return redirect($brandPath, 301);
        }

        return $this->list_page();
    }

    // by brand
    public function brand(Request $request, $brand)
    {
        return $this->list_page(false, $brand);
    }

    // prepare variables and render page
    public function list_page($category = false, $selected_brand = false)
    {

        if ($category) {
            // Own pivot rows only: products of a child category are attached to the parent too (Category).
            $categories_ids_filter[] = $category->id;
            $product_ids = Product::select('id')->where('active', 1)->whereHas('categories', function ($q) use ($categories_ids_filter) {
                $q->whereIn('categories.id', $categories_ids_filter);
            })->pluck('products.id')->toArray();
        } elseif ($selected_brand) {
            /*
            $product_ids = Product::whereHas('variant_attributes', function($q) use ($selected_brand) {
                    $q->where('attribute_id',3)
                        ->where('value', $selected_brand);
                })
            */
            $product_ids = Product::where('active', 1)->where('brand', $selected_brand)
                ->pluck('products.id')->toArray();
        } else {
            $product_ids = Product::where('active', 1)->inRandomOrder()->pluck('products.id')->toArray();
        }

        if ($category) {
            $bestsellers = Cache::remember('cat_'.$category->id.'_bestellers', now()->addDays(1), function () use ($product_ids) {
                return Product::whereIn('id', $product_ids)->where('active', 1)->where('isBestseller', 1)->with(['color_variants.color', 'main_variant_relationship'])->inRandomOrder()->limit(16)->get();
            });
        } elseif ($selected_brand) {
            $bestsellers = Cache::remember('brand_'.$selected_brand.'_bestellers', now()->addDays(1), function () use ($selected_brand) {
                /*
                return Product::whereHas('variant_attributes', function($q) use ($selected_brand) {
                        $q->where('attribute_id',3)
                        ->where('value', 'LIKE', $selected_brand);
                    })->whereHas('variant_attributes', function($sq) {
                        $sq->where('attribute_id',18)
                        ->where('value', 'LIKE', '%bestseller%');
                    })->inRandomOrder()->limit(16)->get();
                */
                return Product::where('brand', $selected_brand)
                    ->where('active', 1)->where('isBestseller', 1)->with(['color_variants.color', 'main_variant_relationship'])->inRandomOrder()->limit(16)->get();
            });
        } else {
            $bestsellers = Cache::remember('brand_'.$selected_brand.'_bestellers', now()->addDays(1), function () {
                return Product::where('active', 1)->where('isBestseller', 1)->with(['color_variants.color', 'main_variant_relationship'])->inRandomOrder()->limit(16)->get();
            });
        }

        $count = count($product_ids);

        // Page identity and SEO
        if ($category) {
            $page_title = $category->get_seo_title();
            $page_description = $category->get_seo_description();
            $canonical = $category->canonical_url();
            $noindex = false;
        } elseif ($selected_brand) {
            // The listing filters on the product label; the brand record with that name carries the SEO fields.
            $brandRecord = Brand::query()->where('name', $selected_brand)->first();
            $defaultDescription = __('frontend.catalog.brand_description', ['brand' => $selected_brand, 'site' => config('brand.name')]);
            $page_title = $brandRecord ? $brandRecord->resolvedSeoTitle($selected_brand) : $selected_brand;
            $page_description = $brandRecord ? $brandRecord->resolvedSeoDescription($brandRecord->description, $defaultDescription) : $defaultDescription;
            $canonical = CanonicalUrl::absolute('/prodotti/marchi/'.rawurlencode($selected_brand));
            $noindex = false;
        } else {
            $page_title = __('frontend.catalog.all_products');
            $page_description = __('frontend.catalog.all_products_description', ['site' => config('brand.name')]);
            $canonical = CanonicalUrl::absolute('/prodotti');
            $noindex = true;
        }

        // Page N of a listing is its own page for search engines: self-canonical (page only, no filters)
        // and a distinct title. Filtered or sorted listings keep the base canonical (CLAUDE.md "SEO rules").
        $requestedPage = request()->query('page');
        $page = is_string($requestedPage) && ctype_digit($requestedPage) ? (int) $requestedPage : 1;
        $canonical_page = $page > 1 && array_keys(request()->query()) === ['page'] ? $page : 1;
        $page_suffix = $page > 1 ? __('frontend.catalog.page_suffix', ['page' => $page]) : '';

        // Breadcrumb: ordine corretto root -> ... -> pagina corrente (position 1 = primo nella navigazione)
        $breadcrumbs = [['name' => config('brand.name'), 'url' => CanonicalUrl::absolute('/')]];
        if ($category) {
            if ($category->parent_category) {
                $breadcrumbs[] = ['name' => $category->parent_category->name, 'url' => $category->parent_category->canonical_url()];
            }
            $breadcrumbs[] = ['name' => $category->name, 'url' => $canonical];
        } elseif ($selected_brand) {
            $breadcrumbs[] = ['name' => $selected_brand, 'url' => $canonical];
        } else {
            $breadcrumbs[] = ['name' => __('frontend.catalog.all_products'), 'url' => $canonical];
        }
        $breadcrumbStructuredData = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => collect($breadcrumbs)->map(fn ($crumb, $index) => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $crumb['name'],
                'item' => $crumb['url'],
            ])->values()->all(),
        ];

        $seoModel = $category ?: ($brandRecord ?? null);

        return view('frontend.pages.list', compact('count', 'category', 'selected_brand', 'bestsellers', 'page_title', 'page_description', 'canonical', 'canonical_page', 'page_suffix', 'noindex', 'breadcrumbs', 'breadcrumbStructuredData', 'seoModel'));

    }

    public function get_variant_cover(Request $request, $id)
    {
        $variant = ProductVariant::query()->find($id);
        if ($variant === null) {
            abort(404);
        }

        return $variant->cover(true) ?: '';
    }
}
