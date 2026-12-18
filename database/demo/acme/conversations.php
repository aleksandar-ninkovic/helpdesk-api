<?php

use Database\Seeders\Demo\Thread;

/*
 * Acme's conversations. See Thread for how a script reads: times are relative
 * to when the demo is set up, read in the tenant's timezone, and "assignee"
 * is whoever automatic assignment picked.
 *
 * Grouped by inbox; the seeder plays every step of every thread in time order
 * regardless of where it appears here.
 */

return [

    /* ------------------------------------------------------------------
     | Support: round robin between Sara and Nikola
     * ------------------------------------------------------------------ */

    // A bug: reproduced, handed from Sara to Nikola, who answers with his
    // own saved reply and later ships the fix.
    Thread::in('support')
        ->startedAt('9 days ago 10:20')
        ->mail('csv-export-1.eml')
        ->after('45 minutes')
        ->reply('assignee', <<<'TXT'
Hi Hannah,

Thanks for the clear description. There is no limit on exports that you should be hitting at 1,400 tasks, so this looks like a bug on our side. Could you tell me which browser you use and which view you export from?
TXT)
        ->after('1 hour 10 minutes')
        ->mail('csv-export-2.eml')
        ->after('15 minutes')
        ->note('assignee', <<<'TXT'
Reproduced with a test project of 1,200 tasks: the file stops at exactly 1,000. Looks like the export only fetches the first page of results. Nikola, you worked on export last quarter, could you take this one?
TXT)
        ->assign('agent2')
        ->after('5 minutes')
        ->replyWith('agent2', 'escalate')
        ->tag('agent2', 'export', 'bug')
        ->after('1 day 4 hours')
        ->note('agent2', 'Fix is in 4.18.2, deployed this afternoon: export now walks every page instead of stopping after the first.')
        ->reply('agent2', <<<'TXT'
Hi Hannah,

Good news: the fix went out in this afternoon's release. Exports now include every task however large the project is. Could you try the full export again and let me know it looks right?
TXT)
        ->after('2 hours')
        ->mail('csv-export-3.eml')
        ->after('10 minutes')
        ->status('resolved'),

    // Answered with a saved reply, and that was enough.
    Thread::in('support')
        ->startedAt('8 days ago 14:30')
        ->mail('gantt-overlap-1.eml')
        ->after('25 minutes')
        ->replyWith('assignee', 'cache')
        ->tag('assignee', 'timeline')
        ->after('40 minutes')
        ->mail('gantt-overlap-2.eml')
        ->after('5 minutes')
        ->status('resolved'),

    // A GDPR erasure request: the agent can't do it, the admin can.
    Thread::in('support')
        ->startedAt('7 days ago 12:00')
        ->mail('gdpr-1.eml')
        ->priority('high')
        ->after('30 minutes')
        ->note('assignee', <<<'TXT'
Her account was removed from the Hallberg workspace in March, but the user record and her comments are still there. Daniel, could you run the erasure? Agents don't have access to it.
TXT)
        ->tag('assignee', 'gdpr')
        ->after('1 day 1 hour')
        ->note('admin', 'Done. User record anonymised, comments now show as "Former member". Erasure reference ER-2026-031.')
        ->after('5 minutes')
        ->reply('admin', <<<'TXT'
Hello Sofia,

We have deleted the personal data we held about you from your time at Hallberg & Partners: your name, email address and profile. Comments you wrote in their projects remain part of the company's records, but they are no longer linked to you and now appear as written by "Former member".

Our reference for this request is ER-2026-031, should you ever need it.
TXT)
        ->status('resolved'),

    // Already in the demo before the rest: a login outage traced to a domain
    // change, with a screenshot and an admin's help through internal notes.
    Thread::in('support')
        ->startedAt('6 days ago 09:14')
        ->mail('google-login-1.eml')
        ->after('38 minutes')
        ->reply('assignee', <<<'TXT'
Hi Tom,

Sorry about this, especially with a review coming up. Could you send me a screenshot of the page you land on, and the address of the Google account you're picking?
TXT)
        ->priority('high')
        ->after('22 minutes')
        ->mail('google-login-2.eml')
        ->after('9 minutes')
        ->note('assignee', <<<'TXT'
That's it. Their workspace only allows Google sign-in from brightlane.co, and they moved everyone to brightlane.studio last week. Daniel, could you add the new domain? Agents can't change workspace sign-in settings.
TXT)
        ->after('14 minutes')
        ->note('admin', 'Added brightlane.studio and kept brightlane.co for now, in case anyone is still on the old address.')
        ->after('4 minutes')
        ->reply('assignee', <<<'TXT'
Good guess, Tom, the domain change was it. Your workspace was only accepting Google accounts from brightlane.co. We've added brightlane.studio, so everyone should be able to sign in with Google again right away.

If anyone still on an old brightlane.co address has trouble, let me know.
TXT)
        ->tag('assignee', 'sso', 'login')
        ->after('1 hour 50 minutes')
        ->mail('google-login-3.eml')
        ->after('6 minutes')
        ->status('resolved'),

    // Closed once it was sorted. The customer later answers the same email
    // with a new question, which opens a new conversation rather than
    // reopening a closed one.
    Thread::in('support')
        ->as('invite')
        ->startedAt('5 days ago 11:05')
        ->mail('invite-1.eml')
        ->after('30 minutes')
        ->note('assignee', 'Mail log shows the invitation to marco.bianchi@studiolume.it bounced: "550 rejected as bulk mail".')
        ->after('5 minutes')
        ->reply('assignee', <<<'TXT'
Hi Chiara,

Thanks for flagging it. The invitation was sent but bounced: Studio Lume's mail server rejected it as bulk mail. I've resent it from a different sending address, so it should be with Marco within a few minutes.

If it doesn't turn up, your IT provider may need to allow mail from planwise.acme.test.
TXT)
        ->tag('assignee', 'invitations')
        ->after('50 minutes')
        ->mail('invite-2.eml')
        ->after('5 minutes')
        ->status('closed'),

    // An API change that broke a customer's integration.
    Thread::in('support')
        ->startedAt('4 days ago 16:40')
        ->mail('api-429-1.eml')
        ->priority('urgent')
        ->after('20 minutes')
        ->note('assignee', <<<'TXT'
Checked with engineering: Tuesday's deploy moved API limits from per hour to per minute, and it never made the changelog. Pixelforge's sync fires all its calls at once. Engineering can put a workspace back on the old limits for two weeks.
TXT)
        ->after('10 minutes')
        ->reply('assignee', <<<'TXT'
Hi Ravi,

You're right, and I'm sorry it wasn't announced. A rate limit change went out on Tuesday that counts requests per token per minute instead of per hour, and integrations that burst all their calls at once are hitting it.

We've put your workspace back on the previous limits for the next two weeks so tonight's sync runs normally. Before then, two things will keep you well clear of the new limits: use a separate API token for each integration, and wait for the number of seconds in the Retry-After header when you do get a 429.
TXT)
        ->tag('assignee', 'api')
        ->after('16 hours')
        ->mail('api-429-2.eml')
        ->after('10 minutes')
        ->status('resolved'),

    // The same customer writes twice about one problem. The second email
    // arrives as a conversation of its own and is merged into the first.
    Thread::in('support')
        ->as('digest')
        ->startedAt('3 days ago 09:30')
        ->mail('digest-1.eml')
        ->after('3 hours 40 minutes')
        ->reply('assignee', <<<'TXT'
Hi Peter,

Sorry for the confusion, there are two separate settings, which is not obvious at all. "Email summaries" controls the weekly report; the daily digest is under Profile → Notifications → Daily digest. I've switched it off for you, so tomorrow morning's won't arrive.

I've also passed on that the two settings should live in the same place.
TXT)
        ->tag('assignee', 'notifications')
        ->after('2 hours')
        ->status('resolved'),

    Thread::in('support')
        ->startedAt('3 days ago 12:40')
        ->mail('digest-2.eml')
        ->after('15 minutes')
        ->note('assignee', 'Same person and question as this morning\'s digest email. Merging so it\'s answered once.')
        ->mergeInto('assignee', 'digest'),

    // The answer to a closed conversation, which became its own.
    Thread::in('support')
        ->repliesTo('invite')
        ->startedAt('2 days ago 10:15')
        ->mail('invite-followup-1.eml')
        ->after('35 minutes')
        ->reply('assignee', <<<'TXT'
Hi Chiara,

You didn't do anything wrong: "Q1 Campaign" is a private project, so it's only visible to the people added to it, however they joined the workspace. Whoever owns the project can add Marco from Project → Members → Add people.

Let me know if that's not it.
TXT)
        ->status('pending'),

    // A feature request, answered honestly.
    Thread::in('support')
        ->startedAt('2 days ago 15:20')
        ->mail('recurring-tasks-1.eml')
        ->after('40 minutes')
        ->reply('assignee', <<<'TXT'
Hi Amelia,

Not yet, I'm afraid: tasks can't repeat on a schedule today. What works well for checklists like yours is a project template. Build the checklist once, then use "Save as template", and every new event project can start from it with all the tasks already in place.

Repeating tasks are a common request and I've added your use case to it. I can't promise a date, but it's on the list.
TXT)
        ->tag('assignee', 'feature-request')
        ->status('resolved'),

    // Waiting on the customer to try something.
    Thread::in('support')
        ->startedAt('yesterday 10:00')
        ->mail('calendar-sync-1.eml')
        ->after('1 hour')
        ->reply('assignee', <<<'TXT'
Hi Lukas,

This usually means Google has expired the connection on your account only, which is why your colleagues aren't affected. Could you go to Settings → Integrations → Google Calendar, choose Disconnect, and then connect again? Missing deadlines will sync within about ten minutes.

If they still don't appear after that, let me know and I'll look at the sync logs for your account.
TXT)
        ->tag('assignee', 'integrations')
        ->status('pending'),

    // Just arrived: still open, nothing sent yet. Tom from Brightlane again,
    // who now has two open conversations, one in each inbox.
    Thread::in('support')
        ->startedAt('2 hours ago')
        ->mail('upload-limit-1.eml'),

    // An incident in progress, minutes old.
    Thread::in('support')
        ->startedAt('35 minutes ago')
        ->mail('error-banner-1.eml')
        ->priority('urgent')
        ->after('4 minutes')
        ->note('assignee', 'Status page shows degraded performance in eu-central since 10 minutes ago. Engineering is on it. Replying as soon as there is an ETA.'),

    /* ------------------------------------------------------------------
     | Billing: manual assignment, so some wait for someone to take them
     * ------------------------------------------------------------------ */

    Thread::in('billing')
        ->startedAt('10 days ago 13:00')
        ->mail('annual-billing-1.eml')
        ->after('1 hour')
        ->assign('agent')
        ->after('5 minutes')
        ->reply('agent', <<<'TXT'
Hello Martin, annual billing is 2 months free compared with monthly, so for 12 Studio seats it comes to EUR 2,880 a year instead of EUR 3,456. We can switch you at your renewal on the 1st, and nothing else about your workspace changes.

Just reply to confirm and I'll set it up.
TXT)
        ->tag('agent', 'plan-change')
        ->after('20 hours')
        ->mail('annual-billing-2.eml')
        ->after('30 minutes')
        ->reply('agent', <<<'TXT'
Thank you, Martin. Arcline Studio will move to annual billing on the 1st, and the invoice for EUR 2,880 will go to this address that morning.
TXT)
        ->tagContact('agent', 'annual-plan')
        ->status('resolved'),

    Thread::in('billing')
        ->startedAt('6 days ago 08:50')
        ->mail('card-declined-1.eml')
        ->after('40 minutes')
        ->assign('agent')
        ->reply('agent', <<<'TXT'
Hi Emma,

The payment processor reports the decline as "do not honour", which almost always means the bank blocked the payment rather than anything wrong with the card. We bill from Serbia, so some banks flag it as a foreign transaction.

If your banking app has a notification about a blocked payment, approving it and then using "Retry payment" under Settings → Billing should do it.
TXT)
        ->tag('agent', 'payment')
        ->after('2 hours')
        ->mail('card-declined-2.eml')
        ->after('5 minutes')
        ->status('resolved'),

    // Already in the demo before the rest: HTML-only mail from an accounting
    // system, picked up by hand and waiting on the customer.
    Thread::in('billing')
        ->startedAt('3 days ago 11:02')
        ->mail('vat-invoice-1.eml')
        ->after('1 hour 40 minutes')
        ->assign('agent')
        ->after('12 minutes')
        ->reply('agent', <<<'TXT'
Hello Ivana,

Thank you, and apologies for the extra work this caused your accountant. I've added Kestrel Design's VAT ID to your billing profile and reissued INV-2026-0418 as INV-2026-0418-R1, marked as a reverse-charge supply. It will arrive from invoices@acme.test within the hour.

The VAT ID will now be printed on every invoice. Could you confirm the reissued one works for you?
TXT)
        ->tag('agent', 'invoice', 'vat')
        ->status('pending'),

    Thread::in('billing')
        ->startedAt('4 days ago 17:20')
        ->mail('cancel-1.eml')
        ->after('16 hours')
        ->assign('admin')
        ->reply('admin', <<<'TXT'
Hello Isabel,

I'm sorry to see you go, and thank you for the years with us. Before I cancel: since there are two of you now, our Solo plan covers up to three people at a third of what you pay today. Would that be worth trying instead?

If not, just say so and I'll cancel at the end of your current period.
TXT)
        ->after('3 hours')
        ->mail('cancel-2.eml')
        ->after('10 minutes')
        ->reply('admin', <<<'TXT'
Understood. Your subscription is cancelled and stays active until 31 December. You can export all your projects from Settings → Export for 30 days after that.

You'd be very welcome back.
TXT)
        ->tag('admin', 'churn')
        ->status('closed'),

    // Tom again: a PDF of new billing details, taken but left open until
    // the change can be made in January.
    Thread::in('billing')
        ->startedAt('2 days ago 09:40')
        ->mail('billing-address-1.eml')
        ->after('1 hour')
        ->assign('agent')
        ->note('agent', 'New entity only exists from 1 January, so the billing profile can\'t change yet. Keeping this open to do it on the 2nd.'),

    // Nobody has taken these yet.
    Thread::in('billing')
        ->startedAt('yesterday 15:45')
        ->mail('seat-credit-1.eml'),

    Thread::in('billing')
        ->startedAt('3 hours ago')
        ->mail('receipt-1.eml'),

    /* ------------------------------------------------------------------
     | Sales: least busy, so new leads go to whoever has fewer open
     * ------------------------------------------------------------------ */

    Thread::in('sales')
        ->startedAt('8 days ago 16:00')
        ->mail('asana-import-1.eml')
        ->after('40 minutes')
        ->reply('assignee', <<<'TXT'
Hi Nina,

Yes, there's a built-in importer: Settings → Import → Asana. It brings over projects, sections, tasks with their assignees and due dates, comments, and attachments up to 100 MB each. Most workspaces of your size import in under an hour, and you can run it during the free trial.
TXT)
        ->tag('assignee', 'migration')
        ->after('17 hours')
        ->mail('asana-import-2.eml')
        ->after('5 minutes')
        ->status('resolved'),

    // An HTML email with a plain-text alternative.
    Thread::in('sales')
        ->startedAt('5 days ago 10:30')
        ->mail('agency-demo-1.eml')
        ->after('50 minutes')
        ->reply('assignee', <<<'TXT'
Hi Daniel,

Happy to. Resource planning across projects is exactly where agencies of your size get the most out of Planwise. Would Tuesday at 11:00 or Thursday at 14:00 (Central European Time) work for the three of you? The demo takes about 45 minutes.
TXT)
        ->after('3 hours')
        ->mail('agency-demo-2.eml')
        ->after('10 minutes')
        ->reply('assignee', 'Great, the invitation for Thursday at 14:00 is on its way to you. Feel free to forward it to your heads of department.')
        ->tag('assignee', 'demo')
        ->tagContact('assignee', 'lead')
        ->status('resolved'),

    Thread::in('sales')
        ->startedAt('3 days ago 14:00')
        ->mail('nonprofit-1.eml')
        ->after('1 hour')
        ->reply('assignee', <<<'TXT'
Hello Fatima,

We do: registered charities get 50% off any plan. Could you send me your charity registration number? I'll apply the discount to your workspace as soon as I have it.
TXT)
        ->tag('assignee', 'pricing', 'non-profit')
        ->status('pending'),

    // Snoozed until after the customer's security review next week.
    Thread::in('sales')
        ->startedAt('yesterday 11:20')
        ->mail('saml-1.eml')
        ->after('45 minutes')
        ->reply('assignee', <<<'TXT'
Hi Carlos,

Yes to both, on the Business plan. Planwise is in the Okta Integration Network, so SAML is a matter of adding the app and pasting in two values, and SCIM provisioning creates, updates and deactivates users as your directory changes. Our SAML setup guide walks through it with screenshots: planwise.acme.test/docs/sso.

I'm happy to join a call with your security team if that would help.
TXT)
        ->tag('assignee', 'enterprise', 'sso')
        ->after('3 hours')
        ->mail('saml-2.eml')
        ->after('10 minutes')
        ->snooze('assignee', 'monday next week 10:00'),

    Thread::in('sales')
        ->startedAt('5 hours ago')
        ->mail('seats-quote-1.eml')
        ->priority('high'),

];
