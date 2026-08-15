<?php

/*
 * Sourced from the tenancy config rather than repeating the domain here.
 *
 * Required directly rather than read through config(): config files are
 * evaluated in filename order, so cors.php is loaded before tenancy.php and
 * config('tenancy.central_domains') is still null at this point.
 */
$centralDomains = (require __DIR__.'/tenancy.php')['central_domains'];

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

    'allowed_origins' => array_map(
        fn (string $domain) => 'https://'.$domain,
        $centralDomains,
    ),

    /*
     * Each tenant is served from its own subdomain, so the SPA's origin varies
     * per tenant and can't be an exact-match list.
     *
     * Derived rather than written out: when the domain was repeated here,
     * changing TENANCY_CENTRAL_DOMAINS left this pattern behind and tenant
     * subdomains silently stopped passing CORS — a failure only a browser
     * sees, since curl ignores these headers entirely.
     *
     * Anchored, with the dots escaped, so it matches exactly one label under
     * the app domain: not "evil-helpdesk.test", not a nested "a.b.helpdesk.test".
     */
    'allowed_origins_patterns' => array_map(
        fn (string $domain) => '#^https://[a-z0-9-]+\.'.preg_quote($domain, '#').'(:\d+)?$#i',
        $centralDomains,
    ),

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
