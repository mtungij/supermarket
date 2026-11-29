<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock adjustments post directly (no approval step). Additive only:
 *  - stock_adjustments.idempotency_key: one form submission = one adjustment,
 *    even after a double click or a retried request (UNIQUE per company)
 *  - stock_adjustment_lines.balance_before / balance_after: the location
 *    (and batch) balance around the posting, for the audit trail
 * Existing rows (including old pending / approved / rejected ones) are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable()->after('reference');
            $table->unique(['company_id', 'idempotency_key'], 'stock_adjustments_idempotency_unique');
        });

        Schema::table('stock_adjustment_lines', function (Blueprint $table) {
            $table->decimal('balance_before', 18, 4)->nullable()->after('unit_cost_base');
            $table->decimal('balance_after', 18, 4)->nullable()->after('balance_before');
        });
    }

    public function down(): void
    {
        Schema::table('stock_adjustment_lines', function (Blueprint $table) {
            $table->dropColumn(['balance_before', 'balance_after']);
        });

        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->dropUnique('stock_adjustments_idempotency_unique');
            $table->dropColumn('idempotency_key');
        });
    }
};
