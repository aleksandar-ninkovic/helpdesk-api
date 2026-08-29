<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a tenant is open, as local wall-clock times.
 *
 * A row per interval rather than a column per day, so a split shift (open
 * 09:00 to 13:00 and 14:00 to 18:00) is two rows instead of a schema change. Days
 * with no rows are closed, which makes "closed on Sunday" the absence of data
 * rather than a special value meaning nothing.
 *
 * Times are local to the tenant's timezone and stored as wall-clock. Storing
 * them in UTC would freeze one side of a daylight-saving transition into the
 * data: a team that opens at nine opens at nine all year, and it is the UTC
 * instant that moves, not them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();

            // 0 = Sunday, matching Carbon's dayOfWeek so no translation is
            // needed at the point it is compared.
            $table->unsignedTinyInteger('day_of_week');

            $table->time('opens_at');
            $table->time('closes_at');

            $table->timestamps();

            $table->index(['tenant_id', 'day_of_week']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_hours');
    }
};
