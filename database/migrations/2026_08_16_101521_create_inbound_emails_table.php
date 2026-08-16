<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Everything that arrives, kept as it arrived.
        //
        // The endpoint answers before parsing, so this is what makes that safe:
        // a parse bug can't lose mail, a failed job can be retried from the
        // original, and when threading does something surprising there's
        // something to look at.
        Schema::create('inbound_emails', function (Blueprint $table) {
            $table->id();
            // Unknown until the recipient is matched to an inbox, which happens
            // in the job rather than the request.
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->longText('raw');
            // From the Message-ID header. Unique so a provider redelivering the
            // same message is a no-op rather than a duplicate conversation —
            // redelivery is normal, not exceptional.
            $table->string('message_id')->nullable()->unique();
            $table->string('status')->default('pending');
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_emails');
    }
};
