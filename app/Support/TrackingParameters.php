<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Query parameters that say which ad or campaign a visit comes from. They
 * never change the page, so a redirect always forwards them: lost there, the
 * click is no longer attributed to its campaign.
 */
final class TrackingParameters
{
    /** Google Ads and Google Analytics, Merchant Center, Microsoft Ads, Meta, Mailchimp. */
    private const NAMES = ['gclid', 'gclsrc', 'gbraid', 'wbraid', 'dclid', 'gad_source', 'gad_campaignid', '_gl', 'srsltid', 'msclkid', 'fbclid', 'mc_cid', 'mc_eid'];

    private const PREFIX = 'utm_';

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, string>
     */
    public static function in(array $query): array
    {
        return array_filter(
            $query,
            fn (mixed $value, int|string $name): bool => is_string($value) && $value !== ''
                && (in_array(strtolower((string) $name), self::NAMES, true) || str_starts_with(strtolower((string) $name), self::PREFIX)),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
