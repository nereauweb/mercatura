<?php

declare(strict_types=1);

namespace App\Actions\Catalog;

use App\Enums\CategoryOrigin;
use App\Models\Category;
use App\Models\Product;

/**
 * Puts a product in the category its supplier alias points to, and in its
 * parent. Only rows of origin "import" are replaced, and only by new ones: a
 * product with a manual category is left exactly as it is.
 */
final class SyncImportedCategories
{
    /** True when the import may (re)assign the categories: none yet, or only its own and $refresh. */
    public static function appliesTo(Product $product, bool $refresh): bool
    {
        $origins = $product->categories()->pluck('category_product.origin');

        return $origins->isEmpty() || ($refresh && ! $origins->contains(CategoryOrigin::Manual->value));
    }

    public function handle(Product $product, Category $category): void
    {
        $ids = array_values(array_filter([(int) $category->id, (int) $category->parent_id]));
        // A row already right is kept, with its position in the category.
        $product->categories()->syncWithPivotValues($ids, ['origin' => CategoryOrigin::Import->value]);
    }
}
