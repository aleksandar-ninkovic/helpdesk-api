<?php

use App\Console\Commands\WakeSnoozedConversations;
use App\Models\InboundEmail;
use App\Models\Message;
use App\Tenancy\TenantContext;
use Database\Seeders\Demo\MailClient;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Every minute, because a snooze is set to a wall-clock time and "back at 9am"
 * arriving at 9:15 is a broken promise. The command is cheap when there is
 * nothing due: one indexed query returning no rows.
 *
 * withoutOverlapping because the scheduler container is restarted like any
 * other, and two of them briefly running is not worth a duplicate notification.
 * onOneServer is deliberately *not* set: it needs a shared cache lock, and
 * adding it now would be configuration for a second scheduler that does not
 * exist. It is the line to add when one does.
 */
Schedule::command(WakeSnoozedConversations::class)
    ->everyMinute()
    ->withoutOverlapping();

/*
 * Delivers the next of the demo emails held back in database/demo/incoming,
 * so someone trying the app can watch one arrive: routed to its inbox,
 * assigned, announced on the bell, and, for the ones that answer an existing
 * conversation, threaded onto it and reopening it.
 *
 * Through mail:ingest and the real queue, unlike the seeder, which runs the
 * queue synchronously: this is the one place in the demo where the worker
 * handles the mail exactly as it would in production.
 *
 * Which emails have been delivered is read from inbound_emails rather than
 * kept anywhere, so a fresh seed puts them all back. Wrapped by deliver-mail.sh
 * so nobody has to run anything inside a container.
 */
Artisan::command('demo:deliver', function (TenantContext $context) {
    if (app()->isProduction()) {
        $this->error('Demo mail is for local environments only.');

        return 1;
    }

    $files = glob(database_path('demo/incoming/*.eml'));
    sort($files);

    $pending = array_values(array_filter(
        $files,
        fn ($file) => InboundEmail::query()
            ->where('message_id', MailClient::messageId(file_get_contents($file)))
            ->doesntExist(),
    ));

    if ($pending === []) {
        $this->info('All '.count($files).' demo emails have been delivered. Run ./setup.sh --fresh to start over.');

        return 0;
    }

    $raw = file_get_contents($pending[0]);

    // An email that answers an existing conversation names one of its
    // messages, which is stable across seeds where conversation ids are not.
    $answers = MailClient::header($raw, 'X-Demo-Replies-To');
    $parent = $answers === null ? null : Message::acrossAllTenants()
        ->where('source_message_id', trim($answers, '<> '))
        ->first()?->conversation;

    if ($answers !== null && $parent === null) {
        $this->error('The conversation '.basename($pending[0]).' answers is not in the database. Has the demo been seeded?');

        return 1;
    }

    $raw = $parent === null
        ? MailClient::send($raw)
        : $context->runFor($parent->tenant, fn () => MailClient::send($raw, $parent->resolveMerged()));

    $path = tempnam(sys_get_temp_dir(), 'demo-mail-');
    file_put_contents($path, $raw);

    try {
        $this->callSilently('mail:ingest', ['file' => $path]);
    } finally {
        unlink($path);
    }

    $this->newLine();
    $this->line(sprintf(
        '  <info>Delivered</info> "%s" from %s to %s.',
        MailClient::header($raw, 'Subject'),
        MailClient::header($raw, 'From'),
        MailClient::header($raw, 'To'),
    ));
    $this->line('  '.(count($pending) - 1).' more waiting.');

    return 0;
})->purpose('Deliver the next held-back demo email, as if a customer had just sent it');
