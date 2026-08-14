<?php

use App\Enums\Channel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('channel')->default(Channel::Email->value);
            // The address conversations arrive at: an email address today,
            // some other channel identifier once Channel grows.
            $table->string('address');
            $table->timestamps();

            $table->unique(['tenant_id', 'address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inboxes');
    }
};
