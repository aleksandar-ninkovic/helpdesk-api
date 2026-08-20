<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a tenant tells its customers to reach it outside this system.
 *
 * There was nowhere for this before: a tenant had a name, a slug and a
 * timezone, and a signature saying "call us on…" had nothing to draw from.
 *
 * Everything here is organisational rather than personal — a company's support
 * number is not a person's — which is what makes it cheap. It adds no row to
 * the erasure inventory and carries no leak risk, and it is the data actually
 * meant to reach customers. Contrast users.phone, which is personal, staff-only
 * and deliberately has no placeholder.
 *
 * Flat columns rather than a json blob: each is validated and rendered on its
 * own, the set is small, and timezone already set this precedent. A blob would
 * make "which keys exist" a question nobody can answer from the schema.
 *
 * Deliberately minimal. More can be added when something needs them; a wide
 * table of mostly-null columns guessed at up front is harder to remove from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            // The public-facing name, where it differs from the workspace name.
            // "Acme" is fine in the UI; "Acme Support Ltd" is what belongs at
            // the bottom of an email.
            $table->string('legal_name')->nullable()->after('name');

            $table->string('support_email')->nullable()->after('timezone');
            $table->string('support_phone', 32)->nullable()->after('support_email');
            $table->string('website_url')->nullable()->after('support_phone');

            // One free-text block, not parsed lines. Addresses differ by
            // country in ways a fixed set of columns gets wrong, and this is
            // rendered as written rather than queried.
            $table->text('address')->nullable()->after('website_url');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn([
                'legal_name', 'support_email', 'support_phone', 'website_url', 'address',
            ]);
        });
    }
};
