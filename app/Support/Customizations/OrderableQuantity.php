<?php

declare(strict_types=1);

namespace App\Support\Customizations;

use App\Models\ProductVariant;

/**
 * The first quantity of an article's price list is the minimum purchasable
 * quantity (decision of 10/12/2026): it applies to each article (colour and
 * size) on its own. A sample (one piece of one article, docs/04 §4.6) is the
 * deliberate exception: LinePricer prices it on the first tier.
 * Checked wherever a line enters (configurator summary, add to cart) and
 * again before an order is placed; the configurator applies the same rule
 * in the browser.
 */
final class OrderableQuantity
{
    /**
     * Why the line cannot be ordered, or null when it can.
     *
     * @param  list<array{0: int, 1: int}>  $articles  [variant id, quantity]
     */
    public static function error(array $articles, bool $sample = false): ?string
    {
        if ($sample) {
            // One piece of one article: otherwise the sample flag would skip the minimum.
            return count($articles) === 1 && (int) $articles[0][1] === 1 ? null : __('frontend.cart.sample_one_piece');
        }
        foreach ($articles as [$variantId, $quantity]) {
            $variant = ProductVariant::query()->find((int) $variantId);
            if (! $variant instanceof ProductVariant) {
                continue;
            }
            $minimum = (int) $variant->min_quantity();
            if ((int) $quantity < $minimum) {
                return __('frontend.cart.below_minimum', ['sku' => $variant->sku, 'min' => $minimum]);
            }
        }

        return null;
    }
}
