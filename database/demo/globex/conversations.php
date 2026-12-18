<?php

use Database\Seeders\Demo\Thread;

/*
 * Globex's conversations. See Thread for how a script reads: times are
 * relative to when the demo is set up, read in the tenant's timezone, and
 * "assignee" is whoever automatic assignment picked.
 *
 * Grouped by inbox; the seeder plays every step of every thread in time order
 * regardless of where it appears here.
 */

return [

    /* ------------------------------------------------------------------
     | Orders & Support: least busy between Priya and Luis
     * ------------------------------------------------------------------ */

    // Closed after a product question. The customer later answers the same
    // email, which opens a new conversation rather than reopening this one.
    Thread::in('support')
        ->as('stove')
        ->startedAt('9 days ago 11:00')
        ->mail('stove-1.eml')
        ->after('30 minutes')
        ->reply('assignee', <<<'TXT'
Hi Ben,

Yes, the Ember takes any standard EN 417 screw-on canister, so MSR, Jetboil, Primus and our own Globex fuel all fit.
TXT)
        ->tag('assignee', 'product-question')
        ->after('1 day')
        ->status('closed'),

    // Answered with a saved reply, plus a trace opened in the background.
    Thread::in('support')
        ->startedAt('7 days ago 09:10')
        ->mail('order-stuck-1.eml')
        ->after('20 minutes')
        ->replyWith('assignee', 'tracking')
        ->note('assignee', 'He needs the headlamp by Saturday, so I opened a UPS trace anyway (ref 7781-22) rather than waiting the three days.')
        ->tag('assignee', 'shipping')
        ->after('1 day 6 hours')
        ->mail('order-stuck-2.eml')
        ->after('5 minutes')
        ->status('resolved'),

    // Sent after hours with a photo, answered first thing next morning.
    Thread::in('support')
        ->startedAt('6 days ago 19:40')
        ->mail('tent-pole-1.eml')
        ->after('12 hours 40 minutes')
        ->reply('assignee', <<<'TXT'
Hi Sam,

Sorry your first trip went like that. A pole snapping while pitching is a defect, and it's covered by the two-year warranty on the Basecamp tents. I've sent a replacement pole section today by priority mail, so you'll have it well before your next trip. No need to send the broken one back.
TXT)
        ->tag('assignee', 'warranty')
        ->status('pending')
        ->after('4 days')
        ->mail('tent-pole-2.eml')
        ->after('5 minutes')
        ->status('resolved'),

    Thread::in('support')
        ->startedAt('5 days ago 12:15')
        ->mail('sleeping-bag-1.eml')
        ->after('35 minutes')
        ->reply('assignee', <<<'TXT'
Hi Emily,

For mid-October at 11,000 ft I'd plan for nights well below freezing, often in the low 20s. The 15 is a comfort rating of about 25°F, so for a cold sleeper I'd go with the Alpine 0.

If you want extra margin, our fleece liner adds another 8–10 degrees and weighs under a pound.
TXT)
        ->tag('assignee', 'product-question')
        ->after('2 hours')
        ->mail('sleeping-bag-2.eml')
        ->after('5 minutes')
        ->status('resolved'),

    Thread::in('support')
        ->startedAt('4 days ago 10:00')
        ->mail('wrong-color-1.eml')
        ->after('25 minutes')
        ->reply('assignee', <<<'TXT'
Hi Michael,

That's our mistake, sorry. A Summit Shell in Blaze Orange, size L, is going out to you today by express, so you'll have it in two days. I've emailed you a prepaid label for the green one; send it back whenever is convenient.
TXT)
        ->note('assignee', 'Pick error: Blaze Orange and Forest Green share a bin. Flagged to the warehouse.')
        ->tag('assignee', 'wrong-item')
        ->status('resolved'),

    // The customer writes twice in fifteen minutes. The second email
    // arrives as a conversation of its own and is merged into the first.
    Thread::in('support')
        ->as('address')
        ->startedAt('3 days ago 08:05')
        ->mail('address-1.eml')
        ->after('30 minutes')
        ->reply('assignee', <<<'TXT'
Hi Olivia,

Caught it before it was packed. GX-48377 will now ship to 1452 N Milwaukee Ave, Apt 4B, Chicago, IL 60622, and the tracking email will show the new address.
TXT)
        ->tag('assignee', 'address-change')
        ->status('resolved'),

    Thread::in('support')
        ->startedAt('3 days ago 08:20')
        ->mail('address-2.eml')
        ->after('10 minutes')
        ->mergeInto('assignee', 'address'),

    // Needs an admin to fix, which the agent asks for in a note.
    Thread::in('support')
        ->startedAt('2 days ago 13:30')
        ->mail('gift-card-1.eml')
        ->priority('high')
        ->after('20 minutes')
        ->note('assignee', 'The card was voided automatically by the fraud check: bought in Canada, redeemed in the US. Tom, can you reinstate it? It\'s legitimate, a birthday present from his sister.')
        ->after('30 minutes')
        ->note('admin', 'Reinstated GXGC-7F3K-92QD with its full $150 balance, and added it to the fraud check allowlist.')
        ->after('5 minutes')
        ->reply('assignee', <<<'TXT'
Hi Daniel,

Sorry about that. The card was caught by an automatic fraud check because it was bought in a different country from where it's being used. It's been reinstated with the full $150, so the code will work at checkout now.

Happy birthday!
TXT)
        ->tag('assignee', 'gift-card')
        ->after('1 hour')
        ->mail('gift-card-2.eml')
        ->after('5 minutes')
        ->status('resolved'),

    // An HTML email with a plain-text alternative, from a customer tagged as
    // a non-profit so the next person to help them knows.
    Thread::in('support')
        ->startedAt('2 days ago 09:00')
        ->mail('scout-troop-1.eml')
        ->after('1 hour')
        ->reply('assignee', <<<'TXT'
Hello Linda,

We'd be glad to help Troop 214. For youth organizations we take 15% off group orders of ten or more, which brings 12 Alpine Junior 30 bags to $1,019.80 including shipping. We can invoice the troop with 30-day terms, and checks are fine.

Just reply when you're ready to go ahead and I'll put the order together.
TXT)
        ->tag('assignee', 'bulk-order')
        ->tagContact('assignee', 'non-profit')
        ->after('5 hours')
        ->mail('scout-troop-2.eml')
        ->after('5 minutes')
        ->status('pending'),

    // The answer to the closed stove conversation, which became its own.
    // Arrived after hours and hasn't been answered yet.
    Thread::in('support')
        ->repliesTo('stove')
        ->startedAt('yesterday 17:10')
        ->mail('stove-followup-1.eml'),

    // Just arrived. Maria from the boot exchange in Returns, writing about a
    // different order.
    Thread::in('support')
        ->startedAt('90 minutes ago')
        ->mail('missing-stakes-1.eml'),

    Thread::in('support')
        ->startedAt('20 minutes ago')
        ->mail('canada-1.eml'),

    /* ------------------------------------------------------------------
     | Returns: round robin between Priya and Luis
     * ------------------------------------------------------------------ */

    Thread::in('returns')
        ->startedAt('8 days ago 15:30')
        ->mail('backpack-refund-1.eml')
        ->after('20 minutes')
        ->note('assignee', 'The return arrived on the 2nd but was never checked in, so the refund never triggered. Checked in now and refunding.')
        ->replyWith('assignee', 'refund')
        ->tag('assignee', 'refund')
        ->after('1 day')
        ->mail('backpack-refund-2.eml')
        ->after('5 minutes')
        ->status('resolved'),

    Thread::in('returns')
        ->startedAt('6 days ago 11:00')
        ->mail('gloves-1.eml')
        ->after('25 minutes')
        ->reply('assignee', <<<'TXT'
Hi Ryan,

No problem. A pair of Ridge gloves in M is on its way to you today, and I've emailed a prepaid label for the L pair.
TXT)
        ->tag('assignee', 'exchange')
        ->after('3 days')
        ->mail('gloves-2.eml')
        ->after('5 minutes')
        ->status('closed'),

    // Sent after hours with a photo.
    Thread::in('returns')
        ->startedAt('5 days ago 18:45')
        ->mail('lantern-1.eml')
        ->after('13 hours 20 minutes')
        ->reply('assignee', <<<'TXT'
Hi Aisha,

I'm sorry, that must have been a sad box to open. A replacement Glow lantern is on its way today, packed with extra padding this time. There's no need to send the broken one back. Please wrap the glass well before it goes in the trash.
TXT)
        ->tag('assignee', 'damaged')
        ->after('2 days')
        ->mail('lantern-2.eml')
        ->after('5 minutes')
        ->status('resolved'),

    Thread::in('returns')
        ->startedAt('3 days ago 10:10')
        ->mail('return-window-1.eml')
        ->after('15 minutes')
        ->note('assignee', 'Policy is 60 days for unworn items and he\'s at 45, so this is fine.')
        ->replyWith('assignee', 'label')
        ->tag('assignee', 'return')
        ->status('pending'),

    // Already in the demo before the rest: an exchange where the customer's
    // reply quotes ours, then snoozed until the parcel should have arrived.
    Thread::in('returns')
        ->startedAt('2 days ago 14:05')
        ->mail('boots-exchange-1.eml')
        ->after('51 minutes')
        ->reply('assignee', <<<'TXT'
Hi Maria,

Of course. I've put a pair of 10.5s aside for you and emailed you a prepaid return label. Once UPS scans the 10s we'll send the new pair out the same day, so you won't be waiting on the warehouse.
TXT)
        ->tag('assignee', 'exchange')
        ->after('19 hours 30 minutes')
        ->mail('boots-exchange-2.eml')
        ->after('16 minutes')
        ->note('assignee', 'UPS has it as dropped off in Chicago. The 10.5s are on hold under GX-48213. Ship them when the return gets its first scan.')
        ->snooze('assignee', 'tomorrow 10:00'),

    Thread::in('returns')
        ->startedAt('4 hours ago')
        ->mail('label-expired-1.eml'),

];
