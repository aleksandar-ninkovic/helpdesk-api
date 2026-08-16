<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            // Whether an outbound reply actually reached the contact.
            //
            // Without this, a send that fails permanently is visible only in
            // failed_jobs — which nobody using the product will ever look at —
            // and the agent who wrote the reply goes on believing it arrived.
            // Null on inbound messages, which were never sent by us.
            $table->timestamp('delivered_at')->nullable()->after('channel_metadata');
            $table->text('delivery_error')->nullable()->after('delivered_at');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['delivered_at', 'delivery_error']);
        });
    }
};
