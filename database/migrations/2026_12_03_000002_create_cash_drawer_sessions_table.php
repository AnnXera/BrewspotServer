<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One register's cash drawer from the moment it is opened with starting cash until
 * it is counted and closed. At most one open session per register.
 *
 * With handover counts on (cafe_branches.cash_count_on_handover), a session also
 * belongs to one cashier: a new cashier counts the drawer to take it over, which
 * closes this session and opens the next one with the counted cash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_drawer_sessions', function (Blueprint $table) {
            $table->id('cash_drawer_session_id');
            $table->uuid('uuid')->unique();
            $table->foreignId('branch_id')->constrained('cafe_branches', 'branch_id')->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('pos_devices', 'device_id')->nullOnDelete();

            // Opening: who started the drawer and with how much cash.
            $table->foreignId('opened_by_staff_id')->nullable()->constrained('cafe_staff', 'staff_id')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->decimal('opening_float', 12, 2);

            // Closing: the count, what the system expected, and the difference (counted - expected).
            $table->string('status', 10)->default('open'); // open | closed
            $table->foreignId('closed_by_staff_id')->nullable()->constrained('cafe_staff', 'staff_id')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 20)->nullable(); // handover | end_of_day
            $table->decimal('expected_cash', 12, 2)->nullable();
            $table->decimal('counted_cash', 12, 2)->nullable();
            $table->decimal('variance', 12, 2)->nullable();
            $table->json('denominations')->nullable(); // {"1000": 2, "500": 1, ...} when counted by bill/coin
            $table->string('close_note')->nullable();
            // Manager or owner who accepted a difference over the limit.
            $table->foreignId('approved_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();

            $table->timestamps();

            $table->index(['device_id', 'status']);
            $table->index(['branch_id', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_drawer_sessions');
    }
};
