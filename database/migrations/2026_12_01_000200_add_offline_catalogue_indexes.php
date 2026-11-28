<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline catalogue performance (additive indexes only; MySQL 8 builds
 * secondary indexes online). Measured with 50 000 products: the paged
 * catalogue scanned the whole company per page and the version check scanned
 * four tables (docs/offline-pos-readiness.md, performance).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index(['company_id', 'is_active', 'id'], 'products_offline_page_idx');
            $table->index(['company_id', 'updated_at'], 'products_company_updated_idx');
        });
        Schema::table('product_units', fn (Blueprint $table) => $table->index(['company_id', 'updated_at'], 'pu_company_updated_idx'));
        Schema::table('product_barcodes', fn (Blueprint $table) => $table->index(['company_id', 'updated_at'], 'pb_company_updated_idx'));
        Schema::table('product_prices', fn (Blueprint $table) => $table->index(['company_id', 'effective_from'], 'pp_company_effective_idx'));
    }

    public function down(): void
    {
        // MySQL may use a new (company_id, ...) index for an existing company_id foreign key:
        // keep a plain company_id index before dropping, so the rollback never breaks a constraint
        foreach (['products' => ['products_offline_page_idx', 'products_company_updated_idx'], 'product_units' => ['pu_company_updated_idx'],
            'product_barcodes' => ['pb_company_updated_idx'], 'product_prices' => ['pp_company_effective_idx']] as $table => $indexes) {
            if (! Schema::hasIndex($table, ['company_id'])) {
                Schema::table($table, fn (Blueprint $t) => $t->index(['company_id'], $table.'_company_id_index'));
            }
            Schema::table($table, function (Blueprint $t) use ($indexes) {
                foreach ($indexes as $index) {
                    $t->dropIndex($index);
                }
            });
        }
    }
};
