<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only record of privileged actions: who did what to whom, and when.
 *
 * Its own table rather than an extension of conversation_activities, which it
 * resembles closely. The two share a shape but not a purpose: the activity
 * feed hangs off one conversation and is read per-thread, while this is
 * tenant-wide, has no conversation for most of what it records, and answers a
 * different question with different retention. One table would have meant two
 * sets of rules on one model and a retention policy that had to tell them
 * apart anyway.
 *
 * No personal data, ever. Ids, action names and timestamps only: never a
 * name, an address or a body. That is what lets an erasure request delete the
 * rows this points at and leave the log itself true but non-identifying. It
 * costs nothing now and is close to impossible to impose later, once entries
 * exist that would have to be rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();

            // Nullable, because platform-level actions have no tenant resolved:
            // provisioning a tenant, and later erasing one. TenantContext
            // returns null there, so a NOT NULL column would fail exactly when
            // the record matters most. TenantScope leaves these rows invisible
            // to a tenant and visible to an operator, which is correct.
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();

            $table->string('action', 64);

            // Who acted. Nullable rather than a hard FK so the trail outlives
            // the account: deactivating someone must not erase what they did,
            // and null reads as "the system", not "unknown person".
            $table->nullableMorphs('actor');

            // What was acted on. Nullable because a few actions have no single
            // subject worth naming.
            $table->nullableMorphs('subject');

            // Ids, enum values and counts. Never names, addresses or bodies:
            // this column is the one place personal data could leak into a
            // table that must never hold any, so what goes in is decided at
            // each call site rather than by passing along whatever is handy.
            $table->json('meta')->nullable();

            // No updated_at: rows are written once and never revised. An
            // append-only table something can edit is just a table.
            $table->timestamp('created_at')->useCurrent();

            // The log is read newest-first, either whole or filtered by action.
            // "What happened to this user?" is the question asked when
            // someone's access is in dispute, and it is already served by the
            // index nullableMorphs() puts on the subject columns.
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
