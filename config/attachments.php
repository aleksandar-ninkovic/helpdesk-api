<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Disk
    |--------------------------------------------------------------------------
    |
    | Object storage, always. Local disk was ruled out up front: moving files
    | later means relocating every object *and* rewriting every reference, and
    | a single host holding the only copy of customer attachments is a bad
    | place to discover that.
    |
    | MinIO stands in for S3/R2/B2 in development, through the same driver, so
    | the code path is identical to production.
    |
    */

    'disk' => env('ATTACHMENTS_DISK', 's3'),

    /*
    |--------------------------------------------------------------------------
    | Maximum size
    |--------------------------------------------------------------------------
    |
    | Per file. 25MB matches what most mail providers accept, so anything an
    | email could deliver, an agent can send back.
    |
    */

    'max_bytes' => (int) env('ATTACHMENTS_MAX_BYTES', 25 * 1024 * 1024),

];
