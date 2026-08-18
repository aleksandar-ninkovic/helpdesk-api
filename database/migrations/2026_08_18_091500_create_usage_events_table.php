<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only record of things worth charging for.
 *
 * Deliberately generic, because the billing model isn't decided — per-seat,
 * per-conversation and usage each want different numbers, and committing to
 * one now would mean metering the wrong thing. A metric name and a quantity
 * serve all three.
 *
 * It only records what leaves no other trace. Seats are reconstructible from
 * users.created_at and deactivated_at, conversations and messages from their
 * own created_at — metering those again would duplicate timestamps we already
 * keep. What cannot be recovered afterwards is AI token usage, API request
 * counts, storage measured over time, and how many users were *active* in a
 * period. Those are what this is for.
 *
 * No personal data, ever. Ids, metric names, quantities and times only, so
 * that erasing a person never has to rewrite an append-only table — the
 * constraint that lets this and the audit log coexist with erasure at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();

            // Dimensions belong in the name — 'ai.tokens.input' rather than a
            // metric plus a json blob. A free-form column here would become
            // the place personal data leaks into a table that must never hold
            // any, and nothing would catch it.
            $table->string('metric', 64);

            // Integer so sums stay exact. The metric defines the unit: tokens,
            // bytes, requests. Anything with a fractional cost is converted by
            // whatever prices it, not stored fractionally here.
            $table->unsignedBigInteger('quantity');

            // When it happened, which is not when it was written — a retried
            // job records late, and billing periods care about the former.
            $table->timestamp('occurred_at');

            // Lets a caller make recording safe to repeat. A queued job that
            // retries after a timeout would otherwise bill the same work
            // twice, and there is no way to detect that afterwards.
            $table->string('idempotency_key', 128)->nullable()->unique();

            // No updated_at: rows are written once and never revised. An
            // append-only table that something can edit is just a table.
            $table->timestamp('created_at')->useCurrent();

            // The shape every billing question asks: one tenant, one metric,
            // over a period.
            $table->index(['tenant_id', 'metric', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_events');
    }
};
