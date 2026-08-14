<?php

use App\Enums\MessageVisibility;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            // Either a Contact (inbound) or a User (an agent's reply or note),
            // stored via the morph map registered in AppServiceProvider so the
            // column holds a short alias rather than a class name.
            $table->morphs('author');
            $table->string('visibility')->default(MessageVisibility::Public->value);
            $table->longText('body_text');
            $table->longText('body_html')->nullable();
            // Per-channel detail that shouldn't become columns: for email the
            // Message-ID, In-Reply-To, References and recipient headers that
            // threading will match on.
            $table->json('channel_metadata')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
