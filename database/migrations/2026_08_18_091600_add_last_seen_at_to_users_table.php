<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When this user was last active.
 *
 * The one common billing input that cannot be reconstructed later. Seats,
 * conversations and messages are all recoverable from timestamps already
 * stored; "how many users were active this month" is not, because sessions are
 * transient and nothing else records it. If per-seat billing ever means active
 * seats rather than provisioned ones, this column is the only source for it —
 * and only from the day it starts being written.
 *
 * Added now for that reason alone, well ahead of any billing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_seen_at')->nullable()->after('deactivated_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_seen_at');
        });
    }
};
