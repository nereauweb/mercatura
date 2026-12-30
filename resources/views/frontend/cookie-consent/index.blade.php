{{-- @mercatura-view frontend.cookie-consent.index @version 3 --}}
{{-- Consent banner (overlay): accept all, refuse, customize (statistics, marketing), with the same visual weight; the X
     refuses until a choice exists. Reopened by the `cookie-preferences-open` window event (footer link). The choice
     is written by resources/js/storefront/cookie-consent.js and read by App\Support\Tracking\CookieConsent. --}}
@if(config('cookie-consent.enabled'))
@php
    $consent = \App\Support\Tracking\CookieConsent::from(request());
    $config = [
        'cookieName' => config('cookie-consent.cookie_name'),
        'purposes' => config('cookie-consent.purposes'),
        'version' => (string) config('cookie-consent.version'),
        'lifetimeDays' => (int) config('cookie-consent.cookie_lifetime'),
        'domain' => config('session.domain') ?: null,
        'secure' => (bool) config('session.secure'),
        'sameSite' => config('session.same_site') ?? 'Lax',
        'gtmId' => config('gtm.container_id'),
        'decided' => $consent->decided,
        'analytics' => $consent->analytics,
        'marketing' => $consent->marketing,
        'labels' => ['saved' => __('frontend.cookies.saved'), 'essentialOnly' => __('frontend.cookies.essential_only')],
    ];
    $button = 'rounded-card border border-primary px-4 py-2 font-semibold text-primary hover:bg-surface-muted';
@endphp
<div x-data="cookieConsent(@js($config))" @cookie-preferences-open.window="reopen()" class="pointer-events-none fixed inset-x-0 bottom-0 z-40 p-3 sm:bottom-4">
    <div x-show="visible" @if($consent->decided) x-cloak @endif x-transition.opacity role="dialog" aria-labelledby="cookie-consent-title" class="pointer-events-auto mx-auto max-h-[90vh] max-w-xl overflow-y-auto rounded-card border border-border-muted bg-surface p-4 text-sm shadow-xl">
        <div class="flex items-start justify-between gap-2">
            <h2 id="cookie-consent-title" class="font-bold text-primary">{{ __('frontend.cookies.title') }}</h2>
            <button type="button" @click="close()" class="rounded p-1 text-text-muted hover:text-text" :aria-label="decided ? @js(__('frontend.cookies.close_keep')) : @js(__('frontend.cookies.close'))"><x-frontend::icon name="close" class="h-5 w-5" /></button>
        </div>
        <p class="mt-1">{{ __('frontend.cookies.text') }} <a href="{{ route('frontend.cookies.policy') }}" class="text-accent underline">{{ __('frontend.cookies.policy_link') }}</a> · <a href="{{ route('frontend.contents.page', ['slug' => config('mercatura.legal_pages.privacy')]) }}" class="text-accent underline">{{ __('frontend.cookies.privacy_link') }}</a></p>
        <div x-cloak x-show="customizing" class="mt-3 space-y-2">
            @foreach(['necessary', 'analytics', 'marketing'] as $purpose)
            <label class="flex items-start gap-2 rounded-card bg-surface-muted p-3">
                <input type="checkbox" @if($purpose === 'necessary') checked disabled @else x-model="{{ $purpose }}" @endif class="mt-0.5 accent-accent">
                <span><strong>{{ __('frontend.cookies.purposes.'.$purpose.'.title') }}</strong><br>{{ __('frontend.cookies.purposes.'.$purpose.'.text') }}</span>
            </label>
            @endforeach
        </div>
        <div class="mt-3 grid gap-2 sm:grid-cols-3">
            <button type="button" @click="choose(true, true)" class="{{ $button }}">{{ __('frontend.cookies.accept') }}</button>
            <button type="button" @click="choose(false, false)" class="{{ $button }}">{{ __('frontend.cookies.reject') }}</button>
            <button type="button" x-show="! customizing" @click="customizing = true" class="{{ $button }}">{{ __('frontend.cookies.customize') }}</button>
            <button type="button" x-cloak x-show="customizing" @click="choose(analytics, marketing)" class="{{ $button }}">{{ __('frontend.cookies.save') }}</button>
        </div>
    </div>
    <p x-cloak x-show="toast" x-transition.opacity x-text="toast" class="pointer-events-auto mx-auto mt-2 w-fit rounded-card bg-positive px-4 py-2 text-sm font-medium text-on-dark shadow-lg" aria-live="polite"></p>
</div>
@endif
