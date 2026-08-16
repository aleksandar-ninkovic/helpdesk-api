<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            // The email Message-ID, promoted out of channel_metadata into a
            // real column: threading looks messages up by this on every
            // inbound mail, and a JSON extraction can't use an index.
            // channel_metadata still carries the full header set.
            $table->string('source_message_id')->nullable()->after('conversation_id');

            $table->unique(['tenant_id', 'source_message_id']);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'source_message_id']);
            $table->dropColumn('source_message_id');
        });
    }
};
