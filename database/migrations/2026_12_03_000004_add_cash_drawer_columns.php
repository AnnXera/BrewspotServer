<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The drawer each sale was rung up in, so a drawer's cash sales are an exact lookup.
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('cash_drawer_session_id')->nullable()->after('staff_id')
                ->constrained('cash_drawer_sessions', 'cash_drawer_session_id')->nullOnDelete();
        });

        // Branch setting: count the drawer whenever a different cashier takes over the register.
        Schema::table('cafe_branches', function (Blueprint $table) {
            $table->boolean('cash_count_on_handover')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_drawer_session_id');
        });

        Schema::table('cafe_branches', function (Blueprint $table) {
            $table->dropColumn('cash_count_on_handover');
        });
    }
};
