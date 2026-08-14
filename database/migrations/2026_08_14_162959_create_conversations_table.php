<?php

use App\Enums\ConversationPriority;
use App\Enums\ConversationStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inbox_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            // Unassigned is a normal, common state, and an agent leaving the
            // tenant shouldn't delete the conversations they held.
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject')->nullable();
            $table->string('status')->default(ConversationStatus::Open->value);
            $table->string('priority')->default(ConversationPriority::Normal->value);
            // Denormalised so the inbox list can sort without touching
            // `messages`, which is the table that actually grows.
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'inbox_id', 'status']);
            $table->index(['tenant_id', 'assignee_id']);
            $table->index(['tenant_id', 'last_message_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
