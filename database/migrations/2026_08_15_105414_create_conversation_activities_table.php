<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An append-only trail of what happened on a conversation. Written by
        // a queued listener, so it's also the cheapest proof that one event
        // reaches more than one subscriber.
        Schema::create('conversation_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            // Nullable rather than a hard FK: the trail should outlive the
            // contact or agent it refers to.
            $table->nullableMorphs('actor');
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_activities');
    }
};
