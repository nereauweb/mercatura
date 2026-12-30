<?php

declare(strict_types=1);

namespace App\Support\Tracking;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;

/**
 * The dataLayer events of the storefront, with the GA4 e-commerce parameters.
 * One item per article (colour and size); `item_id` is the article's sku, the
 * id a product feed must use too. Never personal data: no name, address,
 * email, phone or customer id, and item texts come from the catalogue or the
 * order rows, never from what the visitor typed.
 */
final class EcommerceEvent
{
    private const CURRENCY = 'EUR';

    /** @return array<string, mixed> the article at its minimum purchasable quantity, without customizations */
    public static function viewItem(Product $product, ProductVariant $article): array
    {
        $tier = $product->quote_only ? null : $article->ordered_prices()->first();
        $quantity = max(1, (int) ($tier->from_quantity ?? 1));
        $price = $tier !== null ? (float) $tier->price : null;

        return self::event('view_item', $price !== null ? $price * $quantity : null, [self::item($product, $article, $price, $quantity)]);
    }

    /**
     * @param  array<string, mixed>  $item  one line of CartData::build
     * @return array<string, mixed>
     */
    public static function addToCart(array $item): array
    {
        // Setup, printing and surcharge belong to the line: they are spread on its pieces.
        $unitPrice = (float) $item['price'] / max(1, (int) $item['quantity']);
        $items = array_map(fn (array $row): array => self::item($item['product'], $row['article'], $unitPrice, (int) $row['quantity']), $item['articles']);

        return self::event('add_to_cart', (float) $item['price'], array_values($items));
    }

    /**
     * A quotation request that went through; the value is the estimate of the
     * neutral goods, absent when no product has a price.
     *
     * @param  array<int|string, array<string, mixed>>  $rows  session rows: sku (of the product), color, size, quantity
     * @return array<string, mixed>
     */
    public static function generateLead(array $rows): array
    {
        $items = [];
        $value = 0.0;
        foreach ($rows as $row) {
            $article = self::quotedArticle($row);
            if ($article === null || $article->product === null) {
                continue;
            }
            $quantity = max(1, (int) ($row['quantity'] ?? 1));
            $price = (float) $article->price_per_quantity(max($quantity, (int) $article->min_quantity()));
            $value += $price * $quantity;
            $items[] = self::item($article->product, $article, $price > 0 ? $price : null, $quantity);
        }

        return self::event('generate_lead', $value > 0 ? $value : null, $items);
    }

    /** @return array<string, mixed> */
    public static function purchase(Order $order): array
    {
        $items = [];
        foreach ($order->items()->with('articles.article.product')->get() as $line) {
            $unitPrice = (float) $line->price / max(1, (int) $line->quantity);
            foreach ($line->articles as $row) {
                $article = $row->article instanceof ProductVariant ? $row->article : null;
                $items[] = self::item($article?->product, $article, $unitPrice, (int) $row->quantity, [
                    'item_id' => (string) $row->article_sku, 'item_name' => (string) $line->product_name, 'item_variant' => (string) $row->article_color_label,
                ]);
            }
        }

        return self::event('purchase', (float) $order->items_price, $items, [
            // The number the customer reads in the mails and in the account.
            'transaction_id' => (string) $order->id,
            'tax' => round((float) $order->total_tax, 2),
            'shipping' => round((float) $order->delivery_cost, 2),
        ]);
    }

    public static function environment(): string
    {
        $explicit = (string) config('gtm.environment');
        if (in_array($explicit, ['production', 'staging'], true)) {
            return $explicit;
        }

        return config('mercatura.staging.enabled') || ! app()->environment('production') ? 'staging' : 'production';
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function event(string $name, ?float $value, array $items, array $extra = []): array
    {
        $ecommerce = $extra + ['currency' => self::CURRENCY];
        if ($value !== null) {
            $ecommerce['value'] = TrackedAmount::of($value);
        }

        return ['event' => $name, 'environment' => self::environment(), 'ecommerce' => $ecommerce + ['items' => $items]];
    }

    /**
     * @param  array<string, string>  $stored  what the order row says, which wins over today's catalogue
     * @return array<string, mixed>
     */
    private static function item(?Product $product, ?ProductVariant $article, ?float $price, int $quantity, array $stored = []): array
    {
        $item = array_filter(array_merge([
            'item_id' => (string) $article?->sku,
            'item_name' => (string) $product?->name,
            // Only a brand record: the raw label also carries supplier placeholders.
            'item_brand' => (string) $product?->brandRecord?->name,
            'item_category' => (string) $product?->mainCategory()?->name,
            'item_variant' => (string) $article?->color?->label,
        ], $stored), fn (string $text): bool => $text !== '');
        if ($price !== null) {
            $item['price'] = TrackedAmount::of($price, 4);
        }

        return $item + ['quantity' => $quantity];
    }

    /** @param  array<string, mixed>  $row */
    private static function quotedArticle(array $row): ?ProductVariant
    {
        $sku = is_string($row['sku'] ?? null) ? $row['sku'] : '';
        $product = $sku === '' ? null : Product::query()->where('sku', $sku)->first();
        if ($product === null) {
            return null;
        }
        $of = fn (string $relation, string $key) => fn (Builder $query): Builder => $query->whereHas($relation, fn (Builder $q): Builder => $q->where('label', is_string($row[$key] ?? null) ? $row[$key] : ''));
        $active = fn (): Builder => ProductVariant::query()->where('product_id', $product->id)->where('active', 1);

        return $active()->tap($of('color', 'color'))->tap($of('size', 'size'))->first()
            ?? $active()->tap($of('color', 'color'))->first()
            ?? $active()->whereKey($product->main_variant_id)->first();
    }
}
