<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Register sales store pesos with centavos (e.g. 150.50) in these columns, which were
 * integers and dropped the centavos. Subscription payments store whole centavos and
 * keep working, since decimals hold whole numbers too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->decimal('amount', 12, 2)->change();
            $table->decimal('amount_tendered', 12, 2)->nullable()->comment('Cash received from customer')->change();
            $table->decimal('amount_change', 12, 2)->nullable()->comment('Change returned to customer')->change();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->integer('amount')->change();
            $table->integer('amount_tendered')->nullable()->comment('Cash received from customer')->change();
            $table->integer('amount_change')->nullable()->comment('Change returned to customer')->change();
        });
    }
};
