<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Brand;
use App\Models\Product;

/**
 * `/prodotti?brand=X` is the brand page under another URL when the brand is the
 * only parameter: the path of that page, or null when the request must stay on
 * the filtered listing (other parameters, several brands, a brand without an
 * active, indexable record or without active products: the sitemap rule).
 */
final class BrandListingRedirect
{
    /** @param  array<string, mixed>  $query */
    public static function pathFor(array $query): ?string
    {
        if (array_keys($query) !== ['brand'] || ! is_string($query['brand'])) {
            return null;
        }
        $label = trim($query['brand']);
        if ($label === '' || str_contains($label, ',')) {
            return null;
        }
        $brand = Brand::query()->where('name', $label)->where('active', true)->where('noindex', false)->first();
        if ($brand === null || ! Product::query()->where('active', 1)->where('brand', $brand->name)->exists()) {
            return null;
        }

        return $brand->defaultPath();
    }
}
