<?php

/*
 * Acme makes Planwise, project-planning software sold to design and marketing
 * agencies. A software company's desk: login and integration problems in
 * support, plan changes and invoices in billing, evaluations in sales.
 */

return [
    'name' => 'Acme',
    'timezone' => 'Europe/Belgrade',

    'profile' => [
        'legal_name' => 'Acme Software d.o.o.',
        'support_email' => 'support@acme.test',
        'support_phone' => '+381 11 404 2290',
        'website_url' => 'https://planwise.acme.test',
        'address' => "Bulevar Mihajla Pupina 10\n11070 Novi Beograd\nSerbia",
    ],

    // login => [first name, last name, role]
    'staff' => [
        'owner' => ['Jelena', 'Marković', 'owner'],
        'admin' => ['Daniel', 'Brooks', 'admin'],
        'agent' => ['Sara', 'Lindqvist', 'agent'],
        'agent2' => ['Nikola', 'Jovanović', 'agent'],
    ],

    // Monday to Friday; Carbon numbers Sunday as 0.
    'hours' => [
        1 => ['09:00', '17:00'],
        2 => ['09:00', '17:00'],
        3 => ['09:00', '17:00'],
        4 => ['09:00', '17:00'],
        5 => ['09:00', '16:00'],
    ],

    // Each assignment strategy appears once, so all three can be seen at work.
    'inboxes' => [
        'support' => [
            'name' => 'Support',
            'assignment' => 'round_robin',
            'members' => ['agent', 'agent2'],
            'signature' => "{{agent.first_name}}\nPlanwise Support · {{tenant.support_phone}}",
        ],
        'billing' => [
            'name' => 'Billing',
            'assignment' => 'manual',
            'members' => ['agent'],
            'signature' => "{{agent.name}}\nBilling, {{tenant.name}}",
        ],
        'sales' => [
            'name' => 'Sales',
            'assignment' => 'least_busy',
            'members' => ['agent', 'agent2'],
        ],
    ],

    // Without an owner a response is shared with the whole team.
    'canned_responses' => [
        [
            'name' => 'Clear cache and sign in again',
            'shortcode' => 'cache',
            'body' => <<<'TXT'
Hi {{contact.first_name}},

Could you try signing out, clearing your browser's cache for planwise.acme.test, and signing back in? Most display problems after an update come down to an old copy of the app the browser is holding on to.

If it still looks wrong afterwards, a screenshot would help a lot.
TXT,
        ],
        [
            'name' => 'Invoice resent',
            'shortcode' => 'invoice',
            'body' => <<<'TXT'
Hi {{contact.first_name}},

I've reissued the invoice and sent it to {{contact.email}}. It should arrive within a few minutes; if your finance team needs it sent somewhere else as well, just tell me the address.
TXT,
        ],
        [
            'name' => 'Closing after no reply',
            'shortcode' => 'noreply',
            'body' => <<<'TXT'
Hi {{contact.first_name}},

We haven't heard back, so I'll mark this as resolved for now. Reply to this email any time and it will come straight back to us.
TXT,
        ],
        [
            'name' => 'Escalated to engineering',
            'shortcode' => 'escalate',
            'owner' => 'agent2',
            'body' => <<<'TXT'
Thanks {{contact.first_name}}, that's exactly what I needed. I've passed this to our engineering team with the details you sent, and I'll update you as soon as I hear back from them.
TXT,
        ],
    ],
];
