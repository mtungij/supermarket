<?php

namespace Tests\Feature;

use App\Enums\SystemRole;
use App\Livewire\Catalogue\ProductForm;
use App\Livewire\Inventory\StockIndex;
use App\Livewire\Pos\Terminal;
use App\Livewire\Purchasing\PurchaseOrderForm;
use App\Models\Company;
use App\Models\GoodsReceiptLine;
use App\Models\PosDevice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Reports\Exports\StockOnHandReport;
use App\Services\Inventory\StockValuation;
use App\Services\Pos\Offline\OfflineCatalogue;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesOfflineSales;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\ReadsPdf;
use Tests\TestCase;

/**
 * VAT is OFF for new business operations (the default): prices are used exactly
 * as entered from registration to checkout, receipts and reports. Documents
 * recorded while VAT was on keep their VAT. See docs/vat-removal.md.
 */
class VatRemovalTest extends TestCase
{
    use CreatesInventory, CreatesOfflineSales, CreatesPos, CreatesTenants, ReadsPdf, RefreshDatabase;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany(attributes: ['name' => 'Duka la Mama Rehema']);
        $this->assertFalse($this->company->fresh()->vat_enabled, 'New companies start with VAT off.');
        $this->owner = $this->createOwner($this->company);
        $this->actingAsTenant($this->owner, $this->company);
    }

    private function tv(string $price = '60000', string $cost = '54000', string $qty = '3'): Product
    {
        $tv = $this->makeProduct($this->company, $this->owner, ['name' => 'Smart TV', 'selling_price' => $price]);
        $this->stock($this->company, $this->owner, $tv, $qty, $cost);
        $this->actingAsTenant($this->owner, $this->company);

        return $tv;
    }

    private function sellTv(Product $tv, string $qty = '1', ?string $amount = null): Sale
    {
        $this->actingAsTenant($this->owner, $this->company);

        return $this->sell($this->company, $this->owner, $this->device($this->headOffice($this->company)),
            [['product_id' => $tv->id, 'product_unit_id' => $this->baseUnitOf($tv)->id, 'quantity' => $qty]],
            [['payment_method_id' => $this->method($this->company)->id, 'amount' => $amount ?? bcmul($qty, '60000', 2)]]);
    }

    private function pdf(string $report, array $query = []): string
    {
        return $this->pdfText($this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])
            ->get(route('reports.pdf', ['report' => $report] + $query))->assertOk()->getContent());
    }

    public function test_the_stock_and_profit_report_multiplies_plain_prices(): void
    {
        $tv = $this->tv();                                                     // buy 54,000, sell 60,000, 3 pieces
        $v = app(StockValuation::class)->rows($this->company, $this->headOffice($this->company), [$tv->id])[$tv->id];
        $this->assertSame(['54000.0000', '162000.00', '60000.0000', '180000.00', '18000.00', 'profit'],
            [$v['average_cost'], $v['buying_value'], $v['unit_sell_ex_vat'], $v['sales_value'], $v['profit'], $v['status']]);

        $text = $this->pdf('stock');
        $this->assertStringContainsString('Smart TV 3 Piece 54,000.00 162,000.00 60,000.00 180,000.00 18,000.00 Profit', $text);
        $this->assertStringContainsString('Unit Sell Price Total Sell Price', $text);
        $this->assertStringNotContainsString('VAT', $text);

        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(StockIndex::class)->call('loadValuation')
            ->assertSeeInOrder(['162,000.00', '60,000.00', '180,000.00', '18,000.00', 'Profit'])
            ->assertDontSee('VAT')->assertDontSee('excl.');
    }

    public function test_a_loss_is_negative_and_marked(): void
    {
        $tv = $this->tv('60000', '65000');
        $this->assertStringContainsString('Smart TV 3 Piece 65,000.00 195,000.00 60,000.00 180,000.00 -15,000.00 Loss', $this->pdf('stock'));
        $t = app(StockValuation::class)->totals($this->company, $this->headOffice($this->company), StockOnHandReport::filtersFrom([]));
        $this->assertSame(['-15000.00', 1], [$t['profit'], $t['negative_margin']]);
    }

    public function test_selling_prices_are_unchanged_and_new_sales_charge_exactly_the_shelf_price(): void
    {
        $tv = $this->tv('60000', '54000', '5');
        $this->assertSame('60000.00', (string) $tv->fresh()->selling_price);

        $sale = $this->sellTv($tv, '3');
        $this->assertSame(['180000.00', '0.00', '180000.00', '180000.00'], [$sale->total, $sale->tax_total, $sale->net_total, $sale->subtotal]);
        $item = SaleItem::forCompany($this->company)->where('sale_id', $sale->id)->sole();
        $this->assertSame(['60000.00', '0.00', '0.00', '180000.00', '180000.00'], [$item->unit_price, $item->tax_rate, $item->tax_amount, $item->net_amount, $item->line_total]);
        $this->assertSame('60000.00', (string) $tv->fresh()->selling_price, 'Never re-priced.');

        // a company that used to enter prices WITHOUT VAT: the customer pays the shelf price, nothing is added
        $this->company->forceFill(['settings' => array_merge((array) $this->company->settings, ['prices_include_tax' => false])])->save();
        $again = $this->sellTv($tv);
        $this->assertSame(['60000.00', '0.00', '60000.00'], [$again->total, $again->tax_total, $again->net_total]);
    }

    public function test_receipt_pos_and_sale_screens_show_no_vat_for_new_sales(): void
    {
        $tv = $this->tv();
        $sale = $this->sellTv($tv);

        $receipt = $this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])
            ->get(route('sales.receipt', $sale))->assertOk();
        $receipt->assertSee('60,000.00')->assertDontSee('VAT');

        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(Terminal::class)->call('selectDevice', PosDevice::forCompany($this->company)->value('uuid'))->call('scan', $tv->sku)
            ->assertSee('60,000.00')->assertDontSee('VAT');
    }

    public function test_historical_vat_sales_keep_their_vat_everywhere(): void
    {
        $tv = $this->tv();
        $this->company->forceFill(['vat_enabled' => true])->save();            // a sale made while VAT was on
        $old = $this->sellTv($tv);
        $this->assertSame(['60000.00', '9152.54', '50847.46'], [$old->total, $old->tax_total, $old->net_total]);
        $stored = DB::table('sales')->where('id', $old->id)->first();
        $storedItems = DB::table('sale_items')->where('sale_id', $old->id)->get()->toArray();

        $this->company->forceFill(['vat_enabled' => false])->save();           // VAT switched off
        $new = $this->sellTv($tv);

        // the old sale is untouched, byte for byte, and still shows its VAT
        $this->assertEquals($stored, DB::table('sales')->where('id', $old->id)->first());
        $this->assertEquals($storedItems, DB::table('sale_items')->where('sale_id', $old->id)->get()->toArray());
        $http = $this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id]);
        $http->get(route('sales.receipt', $old))->assertOk()->assertSee('VAT (included)')->assertSee('9,152.54');
        $http->get(route('sales.receipt', $new))->assertOk()->assertDontSee('VAT');

        // reports over both: VAT shown only because the old sale carried it, totals exact
        $text = $this->pdf('sales-summary');
        $this->assertStringContainsString('VAT 9,152.54', $text);
        $this->assertStringContainsString('120,000.00', $text);                // 60,000 + 60,000 collected
    }

    public function test_purchases_and_goods_receipts_have_no_tax_on_new_orders_and_keep_tax_on_old_ones(): void
    {
        $soap = $this->makeProduct($this->company, $this->owner, ['name' => 'Soap']);
        $hq = $this->headOffice($this->company);

        $order = $this->approvedOrder($this->company, $hq, $this->makeSupplier($this->company), [[$soap, $this->baseUnitOf($soap), '10', '1200']], $this->owner);
        $this->assertSame(['12000.00', '0.00', '12000.00'], [$order->subtotal, $order->tax_total, $order->total]);
        $this->receiveGoods($order, [['purchase_order_line_id' => $order->lines()->sole()->id, 'product_unit_id' => $this->baseUnitOf($soap)->id, 'quantity' => '10']], $this->owner);
        $line = GoodsReceiptLine::forCompany($this->company)->sole();
        $this->assertSame(['0.00', '12000.00'], [$line->tax_amount, $line->line_total]);

        // the order form offers no tax input for new orders
        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(PurchaseOrderForm::class)->set('scan', $soap->sku)->call('scanBarcode')
            ->assertSet('lines.0.tax_rate', '0')->assertDontSee('Tax %');
    }

    public function test_product_screens_use_plain_price_words(): void
    {
        $tv = $this->tv();
        Livewire::test(ProductForm::class)->assertDontSee('Tax type')->assertSee('Selling price')->assertSee('Buying price (optional)');
        $this->actingAsTenant($this->owner, $this->company);
        $this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])
            ->get(route('catalogue.products.show', $tv))->assertOk()
            ->assertSee('Buying Price')->assertSee('Selling Price')->assertSee('Average Buying Cost')->assertSee('Expected Profit')
            ->assertSee('6,000.00')                                            // 60,000 - 54,000
            ->assertDontSee('excluding tax');
    }

    public function test_offline_tills_get_zero_rates_and_sales_sync_without_vat(): void
    {
        $tv = $this->tv('60000', '54000', '5');
        $hq = $this->headOffice($this->company);
        $till = $this->device($hq);
        $catalogue = app(OfflineCatalogue::class);
        $version = $catalogue->version($this->company, $hq, $till);

        $product = collect($catalogue->build($this->company, $hq, $till)['products'])->firstWhere('id', $tv->id);
        $this->assertSame('0.00', $product['tax_rate']);

        $secret = $this->provisionOffline($till, $this->owner);
        $sale = $this->offlineSale($till, $this->owner, [['Smart TV', 'Piece', '2']], '120000');
        $this->assertSame(['120000.00', '0.00'], [$sale['totals']['total'], $sale['totals']['tax']]);
        $r = $this->syncSales($this->owner, $till, $secret, [$sale])->assertOk()->json('results.0');
        $this->assertSame('synced', $r['status']);
        $this->actingAsTenant($this->owner, $this->company);
        $posted = Sale::forCompany($this->company)->latest('id')->first();
        $this->assertSame(['120000.00', '0.00'], [$posted->total, $posted->tax_total]);

        // switching VAT on or off changes the catalogue version, so tills re-download their rates
        $this->company->forceFill(['vat_enabled' => true])->save();
        $this->assertNotSame($version, $catalogue->version($this->company->fresh(), $hq, $till));
    }

    public function test_tenants_branches_and_permissions_are_unchanged(): void
    {
        $this->tv();
        app(TenantContext::class)->clear();
        $rival = $this->createCompany(attributes: ['name' => 'Rival Mart']);
        $rivalOwner = $this->createOwner($rival);
        $text = $this->pdfText($this->actingAs($rivalOwner)->withSession([TenantResolver::SESSION_COMPANY => $rival->id])
            ->get(route('reports.pdf', ['report' => 'stock']))->assertOk()->getContent());
        $this->assertStringNotContainsString('Smart TV', $text);

        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $this->actingAs($cashier)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])
            ->get(route('reports.pdf', ['report' => 'stock']))->assertForbidden();
    }
}
