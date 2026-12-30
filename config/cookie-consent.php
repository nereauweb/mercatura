<?php

return [

    /*
     * Use this setting to enable the cookie consent dialog.
     */
    'enabled' => env('COOKIE_CONSENT_ENABLED', true),

    /*
     * The cookie that records that a choice was made; its value is the version below.
     */
    'cookie_name' => 'laravel_cookie_consent',

    /*
     * The choice, one cookie per purpose: "1" accepted, "0" refused.
     */
    'purposes' => [
        'analytics' => 'cookies_analytics',
        'marketing' => 'cookies_marketing',
    ],

    /*
     * Version of the purposes the visitor chose on. A choice made on another
     * version does not count: the banner asks again. 1 = the single "analytics"
     * consent, 2 = statistics and marketing apart. Raise it when a purpose or a
     * tool is added, not for a rewording.
     */
    'version' => '2',

    /*
     * Set the cookie duration in days.
     */
    'cookie_lifetime' => 365,
];
