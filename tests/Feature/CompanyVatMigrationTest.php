<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** The VAT migration keeps every EXISTING company charging VAT; companies registered later start without. */
class CompanyVatMigrationTest extends TestCase
{
    use CreatesTenants, DatabaseMigrations;

    protected bool $seed = true;

    public function test_existing_companies_keep_vat_and_new_ones_start_without(): void
    {
        $migration = require database_path('migrations/2026_12_03_000100_add_vat_enabled_to_companies.php');

        // the state before this release: companies without the column
        $migration->down();
        $this->assertFalse(Schema::hasColumn('companies', 'vat_enabled'));
        $old1 = $this->createCompany(attributes: ['name' => 'Old One']);
        app(TenantContext::class)->clear();
        $old2 = $this->createCompany(attributes: ['name' => 'Old Two']);
        $sales = DB::table('sales')->count();

        $migration->up();

        $this->assertSame([1, 1], DB::table('companies')->whereIn('id', [$old1->id, $old2->id])->orderBy('id')->pluck('vat_enabled')->map(fn ($v) => (int) $v)->all());
        app(TenantContext::class)->clear();
        $this->assertFalse($this->createCompany(attributes: ['name' => 'New'])->fresh()->vat_enabled);
        $this->assertSame($sales, DB::table('sales')->count());
        $this->assertTrue(Company::withoutGlobalScopes()->find($old1->id)->vat_enabled);
    }
}
