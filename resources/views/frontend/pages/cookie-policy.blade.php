{{-- @mercatura-view frontend.pages.cookie-policy @version 1 --}}
{{-- Cookie Policy: every text is in lang frontend.cookies.policy, for the installation's owner to approve; the technical cookies come from the configuration. --}}
@extends('frontend.public.layout')
@php
    $brand = config('brand');
    $address = $brand['contact']['address'];
    $replace = [
        'company' => $brand['legal_name'] ?: $brand['name'],
        'address' => implode(', ', array_filter([$address['street'], trim($address['zip'].' '.$address['city']), $address['province']])),
        'email' => $brand['contact']['email'],
    ];
    $p = 'frontend.cookies.policy.';
    $sections = trans($p.'sections', $replace);
    if (config('mercatura.providers.captcha') === 'recaptcha') { array_splice($sections, 5, 0, [trans($p.'recaptcha')]); }
    $technical = __('frontend.cookies.purposes.necessary.title');
    $session = __($p.'session', ['minutes' => config('session.lifetime')]);
    $rows = [
        [config('session.cookie'), $technical, __($p.'own'), $session],
        ['XSRF-TOKEN', $technical, __($p.'own'), $session],
        [implode(', ', [config('cookie-consent.cookie_name'), ...array_values(config('cookie-consent.purposes'))]), $technical, __($p.'own'), __($p.'days', ['days' => config('cookie-consent.cookie_lifetime')])],
        ...trans($p.'google'),
    ];
@endphp
@section('title', __($p.'title').' | '.$brand['name'])
@section('head_meta')<meta name="robots" content="noindex,follow">@endsection
@section('content')
	<div class="mx-auto max-w-3xl px-4 py-8">
		<h1 class="text-2xl font-bold text-primary">{{ __($p.'title') }}</h1>
		<p class="mt-1 text-sm text-text-muted">{{ __($p.'updated') }}</p>
		@foreach($sections as $section)
		<h2 class="mt-6 text-lg font-bold text-primary">{{ $section['title'] }}</h2>
		<p class="mt-1">{{ $section['text'] }}</p>
		@endforeach
		<h2 class="mt-6 text-lg font-bold text-primary">{{ __($p.'table_title') }}</h2>
		<div class="mt-2 overflow-x-auto">
			<table class="w-full text-left text-sm">
				<thead><tr class="border-b border-border">@foreach(trans($p.'columns') as $column)<th scope="col" class="py-2 pr-4">{{ $column }}</th>@endforeach</tr></thead>
				<tbody>@foreach($rows as $row)<tr class="border-b border-border-muted">@foreach($row as $cell)<td class="py-2 pr-4 align-top">{{ $cell }}</td>@endforeach</tr>@endforeach</tbody>
			</table>
		</div>
	</div>
@endsection
