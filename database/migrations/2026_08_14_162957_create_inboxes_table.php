<?php

use App\Enums\Channel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The timestamps in this group are spaced one second apart on purpose.
 *
 * Laravel runs migrations in filename order, and several generated in the same
 * second sort alphabetically — which once put create_conversations before
 * create_inboxes even though conversations has a foreign key to inboxes. The
 * table was created, the constraint failed, and the migration was never
 * recorded, leaving the schema half-built. If you generate a batch at once,
 * check the order matches the dependencies.
 */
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
