<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One shared vocabulary per tenant, applied to conversations and contacts.
 *
 * Not two vocabularies. "refund" is a conversation thing and "VIP" a customer
 * thing, but "enterprise" is plausibly both — and a hard scope is easy to add
 * later if the picker gets noisy, while being awkward to remove once tags have
 * been filed under it.
 *
 * Tags feed skill-based routing, reporting dimensions and AI triage, all three
 * of which degrade badly on a messy vocabulary. Nothing here relies on agents
 * following a convention: the name is normalised on write, the unique index
 * makes a duplicate impossible rather than unlikely, and merging exists so the
 * drift that normalisation cannot prevent is cheap to clean up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();

            // What gets displayed, already normalised — trimmed, whitespace
            // collapsed, lowercased. Storing the normalised form rather than
            // normalising on read means the unique index below is the actual
            // guarantee instead of an approximation of one.
            $table->string('name', 60);

            // Chosen from a fixed palette by the UI; free text would drift
            // into a second thing to tidy.
            $table->string('colour', 20)->default('slate');

            $table->timestamps();

            // The whole point: "Billing" and "billing " cannot both exist,
            // because both normalise to the same stored name.
            $table->unique(['tenant_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tags');
    }
};
