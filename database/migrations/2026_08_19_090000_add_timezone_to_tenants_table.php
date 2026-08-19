<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The timezone a tenant's working day is expressed in.
 *
 * An IANA identifier ("Europe/Belgrade"), never a UTC offset. An offset is
 * only correct until the next daylight-saving transition, after which every
 * answer to "was this inside business hours?" is an hour out — silently, and
 * for half the year. The identifier keeps the rule rather than one of its
 * results.
 *
 * Defaulted to UTC rather than left nullable: every calculation needs an
 * answer, and a null would push a fallback into each caller.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('timezone', 64)->default('UTC')->after('slug');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
