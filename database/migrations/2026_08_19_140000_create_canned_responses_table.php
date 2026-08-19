<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-written replies an agent drops into the composer.
 *
 * Deliberately text and nothing else. Attaching actions to these — set the
 * status, assign, add a tag — is what other products call a macro, and it is
 * an automation rule engine in disguise. That belongs with the rest of the
 * rule engine rather than smuggled in here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('canned_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();

            // Null means the whole tenant can use it. Personal ones belong to
            // one agent, and are where shared ones come from: somebody writes
            // it, it proves useful, an admin promotes it.
            //
            // Deleted with their author, since a personal shorthand has no
            // meaning once the person is gone. Shared ones survive because
            // they belong to the tenant.
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();

            $table->string('name', 120);

            // Short handle for finding it quickly. Nothing depends on it being
            // unique in the database — see the request, which enforces that
            // per visibility scope, because MySQL treats NULLs in a unique
            // index as distinct and would let every shared response share one.
            $table->string('shortcode', 40)->nullable();

            $table->text('body');
            $table->timestamps();

            $table->index(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canned_responses');
    }
};
