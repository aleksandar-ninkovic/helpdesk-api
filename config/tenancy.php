<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Central Domains
    |--------------------------------------------------------------------------
    |
    | Hosts that are *not* tenants. Requests to these are handled without a
    | tenant context (operator/landlord area, tenant signup, health checks).
    | Any other host is treated as "<slug>.<central domain>" and resolved to
    | a tenant by its slug.
    |
    */

    'central_domains' => explode(',', env('TENANCY_CENTRAL_DOMAINS', 'laravel12.test')),

];
