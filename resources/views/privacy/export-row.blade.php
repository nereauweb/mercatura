{{-- One record of the export; lists of records (order lines, quotation rows) nest under it. --}}
<table>
@foreach($row as $field => $value)
@continue(is_array($value) && ! array_is_list($value) || is_array($value) && is_array($value[0] ?? null))
@php($text = is_array($value) ? implode(', ', $value) : (is_bool($value) ? __($value ? 'admin.privacy.export.yes' : 'admin.privacy.export.no') : (string) $value))
@if($text !== '')
<tr><th>{{ __('admin.privacy.fields.'.$field) }}</th><td>{{ $text }}</td></tr>
@endif
@endforeach
</table>
@foreach($row as $field => $value)
@if(is_array($value) && is_array($value[0] ?? null))
<div class="nested">
<h3>{{ __('admin.privacy.fields.'.$field) }}</h3>
@foreach($value as $child)
@include('privacy.export-row', ['row' => $child])
@endforeach
</div>
@endif
@endforeach
