<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-company VAT (Company settings -> Enable VAT). Additive:
 *  - companies.vat_enabled, default FALSE for companies registered from now on
 *  - every company that exists when this runs keeps charging VAT (true), exactly
 *    as before this release; an administrator may switch it off later
 * No sale, purchase, receipt or tax record is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('vat_enabled')->default(false)->after('currency');
        });

        DB::table('companies')->update(['vat_enabled' => true]);
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('vat_enabled');
        });
    }
};
