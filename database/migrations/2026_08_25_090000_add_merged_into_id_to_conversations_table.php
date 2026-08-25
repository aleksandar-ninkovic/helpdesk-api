<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets one conversation be folded into another without being destroyed.
 *
 * A merged-away conversation keeps its row and points at the winner. It has to:
 * its tagged reply address — support+c7@acme.test — is already sitting in a
 * customer's mailbox, and a reply to it after the merge must land somewhere
 * real. Deleting the row would strand every one of those, and there is no way
 * to recall an address already sent.
 *
 * Free to design in now, and unpleasant to retrofit: the alternative later is
 * a second table mapping dead conversation ids to live ones, which is this
 * column with extra steps and a migration that has to reconstruct it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            // nullOnDelete rather than cascade: if the winner is ever deleted,
            // the loser should become an ordinary conversation again rather
            // than be deleted along with it. A tombstone pointing at nothing
            // is a worse outcome than a conversation nobody merged.
            $table->foreignId('merged_into_id')
                ->nullable()
                ->after('contact_id')
                ->constrained('conversations')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('merged_into_id');
        });
    }
};
