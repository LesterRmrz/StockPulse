<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M3: record *when* an order was refunded and a purchase order was cancelled,
 * like the existing fulfilled_at / cancelled_at / received_at columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('refunded_at')->nullable()->after('cancelled_at');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('received_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('refunded_at'));
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->dropColumn('cancelled_at'));
    }
};
