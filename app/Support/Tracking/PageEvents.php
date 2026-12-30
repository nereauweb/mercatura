<?php

declare(strict_types=1);

namespace App\Support\Tracking;

use App\Models\Order;
use Illuminate\Http\Request;

/**
 * The events a page must push to the dataLayer, rendered by the layout
 * (frontend.components.tracking.events): those of this response, those left by
 * the request that redirected here, and a purchase still waiting for the
 * visitor's cookie choice.
 */
final class PageEvents
{
    private const NOW = 'tracking.events';

    private const NEXT = 'tracking.next';

    private const PURCHASE = 'tracking.purchase';

    /** An older order is not a new conversion, whoever reopens its page. */
    private const PURCHASE_HOURS = 24;

    /**
     * Pushed by this response. An event that cannot be built is reported and
     * skipped: tracking never breaks a page, a cart or a quotation.
     *
     * @param  callable(): array<string, mixed>  $event
     */
    public static function now(Request $request, callable $event): void
    {
        $built = rescue($event);
        if ($built !== null) {
            $request->attributes->set(self::NOW, [...$request->attributes->get(self::NOW, []), $built]);
        }
    }

    /**
     * Pushed by the next page this visitor opens (after a redirect).
     *
     * @param  callable(): array<string, mixed>  $event
     */
    public static function next(Request $request, callable $event): void
    {
        $built = rescue($event);
        if ($built !== null) {
            $request->session()->push(self::NEXT, $built);
        }
    }

    /**
     * The purchase of an order, once: on the page that loads the container the
     * order is marked, and no page emits it again. Before the choice it is
     * queued on every page the visitor opens, because the acceptance may come
     * later; the browser drops the copy it has already handed to the container
     * (key, frontend.components.tracking.gtm).
     *
     * @return array{event: array<string, mixed>, key: string}|null
     */
    public static function purchase(Request $request, Order $order): ?array
    {
        if ($request->attributes->has(self::PURCHASE)) {
            return null;
        }
        $request->attributes->set(self::PURCHASE, $order->id);
        $consent = CookieConsent::from($request);
        $waiting = ! $consent->decided && filled(config('gtm.container_id')) && ! $consent->loadsTagManager();
        if ($request->hasSession()) {
            $waiting ? $request->session()->put(self::PURCHASE, $order->id) : $request->session()->forget(self::PURCHASE);
        }
        if ($order->purchase_tracked_at !== null || $order->created_at->lt(now()->subHours(self::PURCHASE_HOURS))) {
            if ($request->hasSession()) {
                $request->session()->forget(self::PURCHASE);
            }

            return null;
        }
        $event = rescue(fn (): array => EcommerceEvent::purchase($order));
        if ($event === null) {
            return null;
        }
        if ($consent->loadsTagManager()) {
            $marked = Order::query()->whereKey($order->id)->whereNull('purchase_tracked_at')->toBase()->update(['purchase_tracked_at' => now()]);
            if ($marked === 0) {
                return null;
            }
        }

        return ['event' => $event, 'key' => 'purchase:'.$order->id];
    }

    /** @return list<array{event: array<string, mixed>, key: string|null}> */
    public static function flush(Request $request): array
    {
        $events = $request->attributes->get(self::NOW, []);
        $request->attributes->remove(self::NOW);
        if ($request->hasSession()) {
            $events = [...(array) $request->session()->pull(self::NEXT, []), ...$events];
        }
        $rows = array_map(fn (array $event): array => ['event' => $event, 'key' => null], array_values($events));
        $waiting = $request->hasSession() ? $request->session()->get(self::PURCHASE) : null;
        $order = $waiting !== null ? Order::query()->find((int) $waiting) : null;
        if ($order !== null && ($purchase = self::purchase($request, $order)) !== null) {
            $rows[] = $purchase;
        }

        return $rows;
    }
}
