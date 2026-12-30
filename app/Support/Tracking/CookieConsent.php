<?php

declare(strict_types=1);

namespace App\Support\Tracking;

use Illuminate\Http\Request;

/**
 * The visitor's cookie choice, from the cookies the banner writes
 * (resources/js/storefront/cookie-consent.js). Nothing counts until a choice
 * on the current version exists (config cookie-consent.version).
 */
final class CookieConsent
{
    private function __construct(
        public readonly bool $decided,
        public readonly bool $analytics,
        public readonly bool $marketing,
    ) {}

    public static function from(Request $request): self
    {
        $decided = $request->cookie((string) config('cookie-consent.cookie_name')) === (string) config('cookie-consent.version');
        $accepted = fn (string $purpose): bool => $decided && $request->cookie((string) config('cookie-consent.purposes.'.$purpose)) === '1';

        return new self($decided, $accepted('analytics'), $accepted('marketing'));
    }

    public function any(): bool
    {
        return $this->analytics || $this->marketing;
    }

    /** Whether this response loads Google Tag Manager. */
    public function loadsTagManager(): bool
    {
        return filled(config('gtm.container_id')) && ($this->any() || self::advanced());
    }

    public static function advanced(): bool
    {
        return config('gtm.consent_mode') === 'advanced';
    }

    /** @return array{analytics_storage: string, ad_storage: string, ad_user_data: string, ad_personalization: string} */
    public function signals(): array
    {
        $marketing = $this->marketing ? 'granted' : 'denied';

        return [
            'analytics_storage' => $this->analytics ? 'granted' : 'denied',
            'ad_storage' => $marketing,
            'ad_user_data' => $marketing,
            'ad_personalization' => $marketing,
        ];
    }
}
