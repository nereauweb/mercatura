{{-- @mercatura-view frontend.components.tracking.purchase @version 2 --}}
{{-- The purchase event of an order, once per order (App\Support\Tracking\PageEvents::purchase). --}}
@props(['order' => null])
@if($order && ($purchase = \App\Support\Tracking\PageEvents::purchase(request(), $order)))
<x-frontend::tracking.event :event="$purchase['event']" :key-once="$purchase['key']" />
@endif
