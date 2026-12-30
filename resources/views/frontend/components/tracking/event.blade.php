{{-- @mercatura-view frontend.components.tracking.event @version 1 --}}
{{-- One dataLayer event; key-once: handed to the container once per browser. --}}
@props(['event', 'keyOnce' => null])
<script>window.mercaturaTracking&&mercaturaTracking.track(@json($event),@json($keyOnce));</script>
