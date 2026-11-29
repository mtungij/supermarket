<?php

namespace Tests\Feature;

use App\Enums\SystemRole;
use App\Livewire\Purchasing\PurchaseOrderForm;
use App\Livewire\Settings\CompanySettings;
use App\Models\Company;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Company\CompanySettingsService;
use App\Services\Inventory\StockValuation;
use App\Services\Pos\Offline\OfflineCatalogue;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesOfflineSales;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\ReadsPdf;
use Tests\TestCase;

/** Each company controls its own VAT (Company settings -> Enable VAT). */
class CompanyVatSettingsTest extends TestCase
{
    use CreatesInventory, CreatesOfflineSales, CreatesPos, CreatesTenants, ReadsPdf, RefreshDatabase;

    protected bool $seed = true;

    /** @return array{0: Company, 1: User, 2: Product} a company with 10 TVs (cost 54,000, price 60,000) */
    private function shop(string $name, bool $vat): array
    {
        app(TenantContext::class)->clear();
        $company = $this->createCompany(attributes: ['name' => $name]);
        $company->forceFill(['vat_enabled' => $vat])->save();
        $owner = $this->createOwner($company);
        $this->actingAsTenant($owner, $company);
        $tv = $this->makeProduct($company, $owner, ['name' => 'Smart TV', 'selling_price' => '60000']);
        $this->stock($company, $owner, $tv, '10', '54000');

        return [$company->fresh(), $owner, $tv];
    }

    private function sellTv(Company $company, User $owner, Product $tv, string $qty = '1'): Sale
    {
        $this->actingAsTenant($owner, $company);

        return $this->sell($company, $owner, $this->device($this->headOffice($company), 'Till '.mt_rand()),
            [['product_id' => $tv->id, 'product_unit_id' => $this->baseUnitOf($tv)->id, 'quantity' => $qty]],
            [['payment_method_id' => $this->method($company)->id, 'amount' => bcmul($qty, '60000', 2)]]);
    }

    public function test_new_companies_start_without_vat(): void
    {
        $company = $this->createCompany();
        $this->assertFalse($company->fresh()->vat_enabled);
    }

    public function test_two_companies_with_different_vat_settings_never_affect_each_other(): void
    {
        [$a, $ownerA, $tvA] = $this->shop('VAT Mart', true);
        [$b, $ownerB, $tvB] = $this->shop('Plain Mart', false);

        // sales: same shelf price, customer pays 60,000 in both; only A records VAT
        $saleA = $this->sellTv($a, $ownerA, $tvA);
        $saleB = $this->sellTv($b, $ownerB, $tvB);
        $this->assertSame(['60000.00', '9152.54', '50847.46'], [$saleA->total, $saleA->tax_total, $saleA->net_total]);
        $this->assertSame(['60000.00', '0.00', '60000.00'], [$saleB->total, $saleB->tax_total, $saleB->net_total]);

        // offline catalogues carry each company's own rate
        $rate = fn (Company $c, Product $p) => collect(app(OfflineCatalogue::class)->build($c, $this->headOffice($c), $this->device($this->headOffice($c), 'T'.mt_rand()))['products'])->firstWhere('id', $p->id)['tax_rate'];
        $this->actingAsTenant($ownerA, $a);
        $this->assertSame('18.00', $rate($a, $tvA));
        $this->actingAsTenant($ownerB, $b);
        $this->assertSame('0.00', $rate($b, $tvB));

        // stock valuation: A strips VAT from expected sales, B uses the price as entered
        $value = fn (Company $c, Product $p) => app(StockValuation::class)->rows($c, $this->headOffice($c), [$p->id])[$p->id];
        $this->actingAsTenant($ownerA, $a);
        $this->assertSame(['50847.4576', '457627.12'], [$value($a, $tvA)['unit_sell_ex_vat'], $value($a, $tvA)['sales_value']]);   // 9 left
        $this->actingAsTenant($ownerB, $b);
        $this->assertSame(['60000.0000', '540000.00', '54000.00'], [$value($b, $tvB)['unit_sell_ex_vat'], $value($b, $tvB)['sales_value'], $value($b, $tvB)['profit']]);

        // purchase defaults: A gets the class rate, B none
        $this->actingAsTenant($ownerA, $a);
        $poA = $this->approvedOrder($a, $this->headOffice($a), $this->makeSupplier($a), [[$tvA, $this->baseUnitOf($tvA), '1', '54000']], $ownerA);
        $this->assertSame('0.00', $poA->tax_total, 'Lines are entered explicitly by the helper (0%)');
        $this->actingAsTenant($ownerA, $a);
        Livewire::test(PurchaseOrderForm::class)->set('scan', $tvA->sku)->call('scanBarcode')->assertSet('lines.0.tax_rate', '18')->assertSee('Tax %');
        $this->actingAsTenant($ownerB, $b);
        Livewire::test(PurchaseOrderForm::class)->set('scan', $tvB->sku)->call('scanBarcode')->assertSet('lines.0.tax_rate', '0')->assertDontSee('Tax %');

        // PDFs: each company's report follows its own setting
        $pdf = fn (User $u, Company $c) => $this->pdfText($this->actingAs($u)->withSession([TenantResolver::SESSION_COMPANY => $c->id])->get(route('reports.pdf', ['report' => 'stock']))->assertOk()->getContent());
        $this->assertStringContainsString('Unit Sell Price (excl. VAT)', $pdf($ownerA, $a));
        $textB = $pdf($ownerB, $b);
        $this->assertStringContainsString('Smart TV 9 Piece 54,000.00 486,000.00 60,000.00 540,000.00 54,000.00 Profit', $textB);
        $this->assertStringNotContainsString('VAT', $textB);
    }

    public function test_an_administrator_switches_vat_and_history_stays_exact(): void
    {
        [$a, $owner, $tv] = $this->shop('VAT Mart', true);
        $old = $this->sellTv($a, $owner, $tv);
        $before = DB::table('sales')->where('id', $old->id)->first();

        $this->actingAsTenant($owner, $a);
        Livewire::test(CompanySettings::class)
            ->assertSee('Enable VAT')->assertSee('Currently: VAT enabled')->assertSet('vatEnabled', true)
            ->set('vatEnabled', false)->call('saveVat')
            ->assertSee('VAT disabled. New sales and purchases use prices exactly as entered.')
            ->assertSee('Currently: VAT disabled')->assertSee($owner->name);   // recent changes list
        $this->assertFalse($a->fresh()->vat_enabled);
        $this->assertSame([false], array_column($a->fresh()->settings['vat_history'], 'enabled'));

        $new = $this->sellTv($a->fresh(), $owner, $tv);                       // each request loads the company fresh
        $this->assertSame(['60000.00', '0.00'], [$new->total, $new->tax_total]);
        $this->assertEquals($before, DB::table('sales')->where('id', $old->id)->first(), 'The VAT-era sale is untouched.');
        $this->actingAs($owner)->withSession([TenantResolver::SESSION_COMPANY => $a->id])
            ->get(route('sales.receipt', $old))->assertOk()->assertSee('9,152.54');
    }

    public function test_only_administrators_of_the_same_company_can_change_vat(): void
    {
        [$a, $ownerA] = $this->shop('VAT Mart', true);
        [$b, $ownerB] = $this->shop('Plain Mart', false);

        foreach ([SystemRole::BranchManager, SystemRole::Accountant, SystemRole::StoreKeeper, SystemRole::Cashier] as $role) {
            $user = $this->addMember($a, $role, [$this->headOffice($a)]);
            $this->actingAs($user)->withSession([TenantResolver::SESSION_COMPANY => $a->id])->get(route('settings.company'))->assertForbidden();
            $this->actingAsTenant($user, $a);
            try {
                app(CompanySettingsService::class)->setVat($a, false, $user);
                $this->fail($role->value.' changed VAT.');
            } catch (AuthorizationException) {
            }
        }

        // B's owner, working in B, cannot change A
        $this->actingAsTenant($ownerB, $b);
        try {
            app(CompanySettingsService::class)->setVat($a, false, $ownerB);
            $this->fail('Cross-company VAT change.');
        } catch (AuthorizationException|HttpException) {
        }
        $this->assertTrue($a->fresh()->vat_enabled);
        $this->assertFalse($b->fresh()->vat_enabled);
        $this->actingAs($ownerA)->withSession([TenantResolver::SESSION_COMPANY => $a->id])->get(route('settings.company'))->assertOk()->assertSee('Enable VAT');
    }

    public function test_tills_refresh_and_pending_offline_sales_charged_with_the_old_setting_go_to_review(): void
    {
        [$a, $owner, $tv] = $this->shop('VAT Mart', true);
        $hq = $this->headOffice($a);
        $till = $this->device($hq);
        $secret = $this->provisionOffline($till, $owner);
        $version = app(OfflineCatalogue::class)->version($a, $hq, $till);
        $pending = $this->offlineSale($till, $owner, [['Smart TV', 'Piece', '1']], '60000');     // charged with 18% inside
        $this->assertSame('9152.54', $pending['totals']['tax']);

        $this->actingAsTenant($owner, $a);
        app(CompanySettingsService::class)->setVat($a, false, $owner);

        $this->assertNotSame($version, app(OfflineCatalogue::class)->version($a->fresh(), $hq, $till), 'Tills see a new catalogue version.');
        $r = $this->syncSales($owner, $till, $secret, [$pending])->assertOk()->json('results.0');
        $this->assertSame(['needs_review', 'tax_changed'], [$r['status'], $r['reasons'][0]['code']]);
        $this->actingAsTenant($owner, $a);
        $this->assertSame(0, Sale::forCompany($a)->whereNotNull('offline_local_ref')->count(), 'Not posted with altered amounts.');

        // a sale made after the till refreshed syncs normally
        $fresh = $this->offlineSale($till, $owner, [['Smart TV', 'Piece', '1']], '60000');
        $this->assertSame('0.00', $fresh['totals']['tax']);
        $this->assertSame('synced', $this->syncSales($owner, $till, $secret, [$fresh])->assertOk()->json('results.0.status'));
    }
}
