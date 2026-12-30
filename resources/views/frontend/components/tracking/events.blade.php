{{-- @mercatura-view frontend.components.tracking.events @version 1 --}}
{{-- The dataLayer events of this page (App\Support\Tracking\PageEvents), rendered once by the layout. --}}
@foreach(\App\Support\Tracking\PageEvents::flush(request()) as $row)
<x-frontend::tracking.event :event="$row['event']" :key-once="$row['key']" />
@endforeach
