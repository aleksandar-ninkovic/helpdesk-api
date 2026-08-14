<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => explode(',', env('CORS_ALLOWED_ORIGINS', 'https://laravel12.test')),

    // Each tenant is served from its own subdomain, so the SPA's origin
    // varies per tenant and can't be an exact-match list. Anchored and with
    // the dots escaped, so it matches one label under the app domain only —
    // not "evil-laravel12.test" or a nested "a.b.laravel12.test".
    'allowed_origins_patterns' => [
        '#^https://[a-z0-9-]+\.laravel12\.test(:\d+)?$#i',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
