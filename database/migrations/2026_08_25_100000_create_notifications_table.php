<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laravel's notifications table, with a tenant column added.
 *
 * The framework's own version has no `tenant_id`, and without one the
 * isolation of this table would rest entirely on every query happening to go
 * through the authenticated user. That is true today. It is also the exact
 * shape of the assumption that produced the central-domain leak — two
 * individually correct behaviours composing into a hole — so the column goes
 * in now, while it is one line, rather than later when rows exist.
 *
 * What is deliberately *not* here is content. The payload carries ids and the
 * list resolves subjects and names at read time, the way the audit log
 * resolves its actor. That keeps a brand-new store out of the personal-data
 * inventory, and means an erased contact vanishes from notification lists on
 * their own rather than leaving quoted text behind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            // A uuid rather than an auto-increment: it is the framework's
            // convention here, and the id travels in a queued payload.
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->morphs('notifiable');
            $table->json('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            // The two questions the header asks on every page: how many are
            // unread, and what are the most recent ones.
            $table->index(['notifiable_type', 'notifiable_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
