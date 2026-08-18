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

    /*
    |--------------------------------------------------------------------------
    | Reply Domain
    |--------------------------------------------------------------------------
    |
    | Where replies come back to, which is a different question from what a
    | tenant's mail appears to be sent *from*. Sending as a tenant's own domain
    | needs their DNS — SPF, DKIM, and alignment with their DMARC policy —
    | while receiving a reply only needs an address that reaches us.
    |
    | Unset: replies come back to the inbox's own address, tagged
    | (support+c5@acme.test). This is the default and what a forwarding setup
    | wants.
    |
    | Set: one domain serves every tenant, and the address carries the inbox id
    | because inbox addresses are unique only per tenant
    | (in3+c5@reply.example.net).
    |
    | Both forms are always understood on the way in, so changing this does not
    | strand reply addresses already sent out.
    |
    */

    'reply_domain' => env('MAIL_REPLY_DOMAIN'),

];
