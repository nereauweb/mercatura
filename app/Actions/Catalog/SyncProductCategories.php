<?php

declare(strict_types=1);

namespace App\Actions\Catalog;

use App\Enums\CategoryOrigin;
use App\Models\Category;
use App\Models\Product;
use App\Support\CatalogCache;

/**
 * Legacy rule (AdminProductsController::store, bulk change_category_action):
 * selecting a child category always attaches its parent too. What a person
 * chooses is of origin "manual", which the import never touches. Saving a
 * product with its categories unchanged is not a choice: the origins stay.
 */
final class SyncProductCategories
{
    /**
     * @param  list<int>  $categoryIds
     */
    public function handle(Product $product, array $categoryIds, bool $replace = true): void
    {
        $ids = self::withParents($categoryIds);
        $manual = ['origin' => CategoryOrigin::Manual->value];
        if (! $replace) {
            $product->categories()->syncWithPivotValues($ids, $manual, detaching: false);
        } elseif (self::changed($product, array_map('intval', $categoryIds))) {
            $product->categories()->syncWithPivotValues($ids, $manual);
        }
        CatalogCache::flush();
    }

    /**
     * Whether the person changed the list. Compared with what the form offers:
     * a parent that has children is not a choice there, it follows them, so one
     * missing or left over (a category moved under another parent) is not a change.
     *
     * @param  list<int>  $chosen
     */
    private static function changed(Product $product, array $chosen): bool
    {
        $current = $product->categories()->pluck('categories.id')->map(fn ($id) => (int) $id)->unique()->all();
        $parents = Category::query()->whereIn('id', [...$current, ...$chosen])->whereNull('parent_id')->whereHas('children')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $current = array_diff($current, $parents);
        $chosen = array_diff($chosen, $parents);

        return array_diff($current, $chosen) !== [] || array_diff($chosen, $current) !== [];
    }

    /**
     * @param  list<int>  $categoryIds
     * @return list<int>
     */
    public static function withParents(array $categoryIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $categoryIds)));
        $parents = Category::query()->whereIn('id', $ids)->whereNotNull('parent_id')->pluck('parent_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique([...$ids, ...$parents]));
    }
}
