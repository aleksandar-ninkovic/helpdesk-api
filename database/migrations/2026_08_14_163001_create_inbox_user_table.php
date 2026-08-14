<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which agents may work which inboxes. Admins bypass this entirely
        // (see InboxPolicy), so rows here only ever grant, never restrict.
        Schema::create('inbox_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbox_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['inbox_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_user');
    }
};
