<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash that went in or out of a drawer other than a sale: cash added (more change),
 * cash taken out (paid a supplier, moved to the safe), and cash handed back for a
 * refund or void. Amounts are always positive; the type says which way it went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id('cash_movement_id');
            $table->uuid('uuid')->unique();
            $table->foreignId('cash_drawer_session_id')->constrained('cash_drawer_sessions', 'cash_drawer_session_id')->cascadeOnDelete();
            $table->string('type', 20); // cash_in | cash_out | refund
            $table->decimal('amount', 12, 2);
            $table->string('reason')->nullable();
            // Cashier signed in on the register when it happened.
            $table->foreignId('staff_id')->nullable()->constrained('cafe_staff', 'staff_id')->nullOnDelete();
            // Manager or owner who approved it (cash out, refunds, voids).
            $table->foreignId('approved_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            // The sale a refund or void came from.
            $table->foreignId('transaction_id')->nullable()->constrained('transactions', 'transaction_id')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['cash_drawer_session_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
    }
};
