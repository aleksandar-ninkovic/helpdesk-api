<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // The escape hatch automatic assignment needs to be usable at all.
            // Someone on leave who stays in an inbox's membership would keep
            // collecting conversations nobody is reading, and the alternative
            // — removing them from the inbox — loses the membership and has to
            // be remembered and undone by an admin.
            //
            // Default true: the column exists to be turned off, and an opt-in
            // would quietly empty the candidate list for every existing inbox.
            $table->boolean('accepts_assignments')->default(true)->after('email_notifications');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('accepts_assignments');
        });
    }
};
