<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a tag is attached to.
 *
 * Polymorphic, so one vocabulary serves conversations and contacts without a
 * second table and a second set of queries that would inevitably diverge.
 * Through the enforced morph map, so the stored type is a short alias rather
 * than a class name that a refactor would invalidate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taggables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->morphs('taggable');

            // Who applied it, for an audit trail later. Nullable because
            // automation will apply tags too, and a rule is not a user.
            $table->foreignId('applied_by_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            // Applying a tag twice is the same tag, not two. Merging relies on
            // this: it moves rows onto the surviving tag and expects the
            // duplicates that creates to collide rather than accumulate.
            // morphs() already indexes (taggable_type, taggable_id), so the
            // obvious second index here is a duplicate and MariaDB rejects it.
            $table->unique(['tag_id', 'taggable_type', 'taggable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taggables');
    }
};
