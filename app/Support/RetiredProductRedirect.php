<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where the URL of a switched-off product leads: its category, or the first
 * active parent of it, or the home page. Computed at each request, so it holds
 * for every product switched off from now on and ends by itself when the
 * product is back. Used by the product page and by the stored redirects
 * (LegacyRedirect::targetFor), which reach the category in one hop.
 */
final class RetiredProductRedirect
{
    /** The target for a product, or null when the product is on. */
    public static function forProduct(Product $product): ?string
    {
        if ($product->active && ! $product->trashed()) {
            return null;
        }
        $categories = $product->categories()->withTrashed()->orderByRaw('categories.parent_id IS NULL')->orderBy('categories.id')->get();
        foreach ($categories as $category) {
            // Two levels today; the limit only guards against a loop in the data.
            for ($depth = 0; $category instanceof Category && $depth < 10; $depth++) {
                if ($category->active && ! $category->trashed()) {
                    return Category::pathForSlug((string) $category->slug());
                }
                $category = $category->parent_id ? Category::withTrashed()->find($category->parent_id) : null;
            }
        }

        return '/';
    }

    /**
     * The target for a product path (`/prodotti/{slug}`, `/prodotti/{slug}/{sku}`),
     * or null when the path is not one or its product is on.
     *
     * @param  bool  $unknownToHome  a product nobody knows any more: the home page instead of null
     */
    public static function forPath(string $path, bool $unknownToHome = false): ?string
    {
        if (preg_match('#^/prodotti/(?!(?:marchi|id|configuratore)/)([^/?\#]+)(?:/([^/?\#]+))?#', $path, $m) !== 1) {
            return null;
        }
        $product = Product::withTrashed()->where('slug', rawurldecode($m[1]))->orderByRaw('deleted_at IS NOT NULL')->first();
        if ($product === null && isset($m[2])) {
            $productId = ProductVariant::withTrashed()->where('sku', rawurldecode($m[2]))->value('product_id');
            $product = $productId ? Product::withTrashed()->find($productId) : null;
        }
        if ($product === null) {
            return $unknownToHome ? '/' : null;
        }

        return self::forProduct($product);
    }

    /**
     * The product page for a variant path whose article is off or gone while its
     * product is on; null when the path is not one or the article is on.
     */
    public static function forVariantPath(string $path): ?string
    {
        if (preg_match('#^/prodotti/(?!(?:marchi|id|configuratore)/)([^/?\#]+)/([^?\#]+)#', $path, $m) !== 1) {
            return null;
        }
        $product = Product::query()->where('slug', rawurldecode($m[1]))->where('active', 1)->first();
        if ($product === null || ProductVariant::query()->where('sku', rawurldecode($m[2]))->where('active', 1)->exists()) {
            return null;
        }

        return Product::pathForSlug((string) $product->slug);
    }

    /** Only the ad and campaign parameters follow: the others belong to the product page. */
    public static function to(Request $request, string $path): RedirectResponse
    {
        $tracking = TrackingParameters::in($request->query->all());

        return redirect($path.($tracking === [] ? '' : '?'.http_build_query($tracking)), 301);
    }
}
