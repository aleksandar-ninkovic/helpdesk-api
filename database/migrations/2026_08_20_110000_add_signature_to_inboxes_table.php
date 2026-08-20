<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sign-off appended to every public reply sent from an inbox.
 *
 * Per inbox, not per agent, and set by an admin. A signature is the tenant's
 * wording in front of a customer — the same argument that makes shared canned
 * responses admin-only — and the agent-specific part comes from the tokens
 * rather than from a template each agent owns. One template that says
 * "{{agent.first_name}}, {{tenant.name}}" personalises itself for everyone who
 * sends through the inbox, and there is one thing to change when the company's
 * phone number does.
 *
 * Nullable: an inbox with no signature is the ordinary starting state, and is
 * how a tenant opts out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inboxes', function (Blueprint $table) {
            $table->text('signature')->nullable()->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('inboxes', function (Blueprint $table) {
            $table->dropColumn('signature');
        });
    }
};
