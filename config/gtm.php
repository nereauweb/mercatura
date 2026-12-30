<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Google Tag Manager
    |--------------------------------------------------------------------------
    |
    | Everything Google (Analytics 4, Ads) is configured inside the container,
    | on the dataLayer events of App\Support\Tracking\EcommerceEvent; the
    | storefront never calls a Google product directly. No container id: the
    | events are queued in the page and nothing is loaded.
    |
    */

    'container_id' => env('GTM_CONTAINER_ID'),

    /*
    | Consent Mode v2.
    | - basic (default): the container loads only after the visitor accepted at
    |   least one of the two purposes; before the choice no request leaves for Google.
    | - advanced: the container always loads, with every signal denied until the
    |   choice. Only as an explicit decision of the installation's owner.
    */
    'consent_mode' => env('GTM_CONSENT_MODE', 'basic'),

    /*
    | The `environment` field of every event: production | staging. Empty: staging
    | on an instance with MERCATURA_STAGING on or APP_ENV other than production.
    */
    'environment' => env('TRACKING_ENVIRONMENT'),

];
