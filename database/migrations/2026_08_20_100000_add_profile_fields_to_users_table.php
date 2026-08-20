<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Splits out the parts of a name that templates need, and adds a staff phone
 * number.
 *
 * `name` stays the source of truth for display. Composing it from the parts
 * instead would break every person with one name, and every culture that puts
 * the family name first — and `name` is already load-bearing, resolving the
 * actor on an audit entry and the author on a message. These are additions to
 * it, not a replacement for it.
 *
 * Both parts are nullable because a person may genuinely have one name, and a
 * NOT NULL here would only produce a column full of placeholder junk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('first_name')->nullable()->after('name');
            $table->string('last_name')->nullable()->after('first_name');

            // Internal only. Staff reaching each other — never rendered to a
            // contact, and deliberately absent from CannedResponseRenderer's
            // token list, where the customer-facing templates draw from.
            $table->string('phone', 32)->nullable()->after('email');
        });

        // Backfilled by splitting on the first space, which is a guess that is
        // right often enough to be a better starting point than empty, and
        // wrong quietly enough that people can correct their own.
        foreach (DB::table('users')->select('id', 'name')->cursor() as $user) {
            $name = trim((string) $user->name);

            if ($name === '') {
                continue;
            }

            DB::table('users')->where('id', $user->id)->update([
                'first_name' => Str::before($name, ' '),
                // Null rather than '' for a single-word name, so "has no
                // surname recorded" and "surname is empty" stay the same thing.
                'last_name' => Str::contains($name, ' ') ? Str::after($name, ' ') : null,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['first_name', 'last_name', 'phone']);
        });
    }
};
