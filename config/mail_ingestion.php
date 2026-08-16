<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Inbound Secret
    |--------------------------------------------------------------------------
    |
    | Shared secret a mail provider presents when posting to the inbound
    | endpoint, as an X-Inbound-Secret header. The endpoint is necessarily
    | public — a provider can't authenticate as a user — so this is what stops
    | anyone injecting mail into a tenant's conversations.
    |
    | Unset means the endpoint refuses everything, which is the right default
    | for an environment that hasn't thought about it.
    |
    */

    'secret' => env('MAIL_INBOUND_SECRET'),

];
