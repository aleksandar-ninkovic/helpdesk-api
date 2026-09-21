<?php

namespace App\Console\Commands;

use App\Actions\WakeConversation;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Returns conversations to the queue when their snooze comes due.
 *
 * The first scheduled task in this application, and the reason there is a
 * scheduler container at all. Written to be safe to run at any time and any
 * number of times: it acts only on rows that are already due, and waking a
 * conversation clears the columns that made it due, so a second run in the
 * same minute finds nothing.
 */
class WakeSnoozedConversations extends Command
{
    protected $signature = 'conversations:wake';

    protected $description = 'Return snoozed conversations to the queue once their time has passed';

    /**
     * Wakes every conversation whose snooze has expired, tenant by tenant.
     *
     * Two queries by design, and the difference between them matters. The
     * first runs with no tenant resolved, where TenantScope deliberately does
     * not filter: that inversion is usually the dangerous state, and this is
     * the one place that wants it, because "who is due anywhere" cannot be
     * asked from inside a tenant. It pulls ids and nothing else.
     *
     * The second runs inside each tenant, so it is scoped normally and the
     * rows it hands to the action cannot belong to anybody else. Notifications
     * and events raised by waking therefore fire with the right context set,
     * which is the part that would silently go wrong if this looped over the
     * unscoped result instead.
     */
    public function handle(TenantContext $context, WakeConversation $wake): int
    {
        $tenantIds = Conversation::query()->snoozeDue()->distinct()->pluck('tenant_id');

        if ($tenantIds->isEmpty()) {
            return self::SUCCESS;
        }

        $woken = 0;

        foreach ($tenantIds as $tenantId) {
            $tenant = Tenant::find($tenantId);

            // A tenant deleted between the two queries. Nothing to do and
            // nothing wrong: the conversations went with it.
            if ($tenant === null) {
                continue;
            }

            $woken += $context->runFor($tenant, function () use ($wake) {
                $count = 0;

                // Re-read inside the tenant rather than reusing the rows from
                // the unscoped query, so every row this touches has been
                // through TenantScope.
                Conversation::query()->snoozeDue()->each(function (Conversation $conversation) use ($wake, &$count) {
                    try {
                        $wake($conversation, notify: true);
                        $count++;
                    } catch (Throwable $e) {
                        // One conversation must not stop the rest. A row that
                        // fails stays due, so the next tick tries it again,
                        // which is the right behaviour for a reminder.
                        Log::error('Could not wake a snoozed conversation', [
                            'conversation_id' => $conversation->getKey(),
                            'reason' => $e->getMessage(),
                        ]);
                    }
                });

                return $count;
            });
        }

        if ($woken > 0) {
            $this->info("Woke {$woken} conversation(s).");
        }

        return self::SUCCESS;
    }
}
