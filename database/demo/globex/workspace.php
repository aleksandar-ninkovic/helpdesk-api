<?php

/*
 * Globex Outfitters sells hiking and camping gear online. A shop's desk:
 * where-is-my-order and product questions in support, exchanges and refunds
 * in returns.
 */

return [
    'name' => 'Globex Outfitters',
    'timezone' => 'America/Chicago',

    'profile' => [
        'legal_name' => 'Globex Outfitters LLC',
        'support_email' => 'support@globex.test',
        'support_phone' => '+1 312 555 0148',
        'website_url' => 'https://globex.test',
        'address' => "2150 W Fulton St\nChicago, IL 60612\nUSA",
    ],

    // login => [first name, last name, role]
    'staff' => [
        'owner' => ['Rachel', 'Ortiz', 'owner'],
        'admin' => ['Tom', 'Fischer', 'admin'],
        'agent' => ['Priya', 'Raman', 'agent'],
        'agent2' => ['Luis', 'Moreno', 'agent'],
    ],

    // A shop answers on Saturdays too; Carbon numbers Sunday as 0.
    'hours' => [
        1 => ['08:00', '18:00'],
        2 => ['08:00', '18:00'],
        3 => ['08:00', '18:00'],
        4 => ['08:00', '18:00'],
        5 => ['08:00', '18:00'],
        6 => ['10:00', '14:00'],
    ],

    'inboxes' => [
        'support' => [
            'name' => 'Orders & Support',
            'assignment' => 'least_busy',
            'members' => ['agent', 'agent2'],
            'signature' => "{{agent.first_name}} at {{tenant.name}}\n{{tenant.website}}",
        ],
        'returns' => [
            'name' => 'Returns',
            'assignment' => 'round_robin',
            'members' => ['agent', 'agent2'],
            'signature' => "{{agent.first_name}}\nReturns team, {{tenant.name}}",
        ],
    ],

    // Without an owner a response is shared with the whole team.
    'canned_responses' => [
        [
            'name' => 'Return label sent',
            'shortcode' => 'label',
            'body' => <<<'TXT'
Hi {{contact.first_name}},

I've emailed you a prepaid return label. Print it, stick it over the old one, and drop the parcel at any UPS location. Once it's scanned we'll take it from there, and you'll hear from us when it arrives at the warehouse.
TXT,
        ],
        [
            'name' => 'Refund issued',
            'shortcode' => 'refund',
            'body' => <<<'TXT'
Hi {{contact.first_name}},

Your refund has been issued to the original payment method. Banks usually take 3–5 business days to show it.
TXT,
        ],
        [
            'name' => 'Tracking explained',
            'shortcode' => 'tracking',
            'body' => <<<'TXT'
Hi {{contact.first_name}},

A tracking page that hasn't moved for a day or two is normal around the hub transfer, since parcels are only scanned again when they're unloaded. If it's still stuck in three business days, write back and we'll open a trace with the carrier.
TXT,
        ],
    ],
];
