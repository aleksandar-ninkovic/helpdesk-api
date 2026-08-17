<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Driver
    |--------------------------------------------------------------------------
    |
    | 'opensearch' talks to a real cluster. 'none' accepts writes and returns
    | nothing, which is what the test suite runs on so the whole suite doesn't
    | depend on a search cluster being up.
    |
    | Not spelled 'null', deliberately. Laravel's Env converts the *string*
    | "null" to an actual null before config sees it, so SEARCH_DRIVER=null
    | reads as "unset", falls through to the default, and quietly gives you a
    | real cluster — which is exactly how the test suite once ended up writing
    | to the development index.
    |
    */

    'driver' => env('SEARCH_DRIVER', 'opensearch'),

    'host' => env('SEARCH_HOST', 'http://opensearch:9200'),

    /*
    |--------------------------------------------------------------------------
    | Index
    |--------------------------------------------------------------------------
    |
    | One index holding every tenant's messages, filtered per query. Not an
    | index per tenant: a cluster with one index per customer accumulates
    | shards far faster than it accumulates data, and the shard is the unit
    | that costs memory.
    |
    */

    'index' => env('SEARCH_INDEX', 'helpdesk-messages'),

    /*
    |--------------------------------------------------------------------------
    | Result ceiling
    |--------------------------------------------------------------------------
    |
    | How many conversations a single query may return. Results are re-queried
    | from MariaDB for authorization afterwards, so this also bounds that
    | second query.
    |
    */

    'max_results' => 50,

];
