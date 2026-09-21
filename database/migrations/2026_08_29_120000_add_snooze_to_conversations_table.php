<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('snoozed_until')->nullable()->after('status');

            // Who to tell when it comes back. Kept separately from the
            // assignee, because snoozing does not claim a conversation and the
            // person who put it down is the one expecting to hear about it.
            //
            // nullOnDelete: removing an account must not block, and a wake
            // with nobody to notify still has to happen.
            $table->foreignId('snoozed_by_id')
                ->nullable()
                ->after('snoozed_until')
                ->constrained('users')
                ->nullOnDelete();

            // The scheduler's query is "due, anywhere", deliberately across
            // every tenant at once, so this index is on the timestamp alone
            // rather than led by tenant_id like the others on this table.
            // Leading with tenant_id would make it useless to the one query
            // that runs every single minute.
            $table->index('snoozed_until');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['snoozed_until']);
            $table->dropConstrainedForeignId('snoozed_by_id');
            $table->dropColumn('snoozed_until');
        });
    }
};
