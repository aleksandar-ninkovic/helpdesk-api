<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this person also wants new-message notifications by email.
 *
 * Off by default, which is the actual decision rather than a cautious default:
 * an agent lives in the application all day, so mailing them about something
 * already on their screen is noise. Email is the fallback for when they are
 * not here, and opting in is how someone says that is their situation.
 *
 * A column rather than a json preferences blob — the same reasoning as the
 * tenant contact fields. One flag does not need a bag, and a bag makes "which
 * keys exist" unanswerable from the schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('email_notifications')->default(false)->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('email_notifications');
        });
    }
};
