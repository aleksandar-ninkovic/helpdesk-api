<?php

use App\Enums\AssignmentStrategy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inboxes', function (Blueprint $table) {
            // Manual for every existing inbox, which is exactly what they do
            // today. Turning automatic assignment on is an admin's decision.
            $table->string('assignment_strategy')
                ->default(AssignmentStrategy::Manual->value)
                ->after('signature');

            // The rotation cursor: who was handed the last conversation, not
            // how many have been handed out. A counter taken modulo the member
            // count reshuffles the whole rotation the moment somebody joins or
            // leaves; "the next member after this one" survives that.
            //
            // nullOnDelete so removing an account restarts the rotation rather
            // than blocking the delete.
            $table->foreignId('last_assigned_user_id')
                ->nullable()
                ->after('assignment_strategy')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inboxes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('last_assigned_user_id');
            $table->dropColumn('assignment_strategy');
        });
    }
};
