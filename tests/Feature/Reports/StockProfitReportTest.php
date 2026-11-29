<?php

namespace Tests\Feature\Reports;

use App\Livewire\Inventory\StockIndex;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Reports\Exports\StockOnHandReport;
use App\Services\Catalogue\PriceService;
use App\Services\Inventory\StockValuation;
use App\Support\Decimal;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\ReadsPdf;
use Tests\Concerns\WithVat;
use Tests\TestCase;

/** Stock & Profit report: unit and total sell prices on one tax basis, Profit / Loss / Break-even per product. */
class StockProfitReportTest extends TestCase
{
    use CreatesInventory, CreatesPos, CreatesTenants, ReadsPdf, RefreshDatabase, WithVat;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    private Branch $hq;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany(attributes: ['name' => 'Duka la Mama Rehema']);
        $this->owner = $this->createOwner($this->company);
        $this->hq = $this->headOffice($this->company);
        $this->actingAsTenant($this->owner, $this->company);
    }

    private function product(string $name, string $price, string $qty, string $cost, array $extra = []): Product
    {
        $p = $this->makeProduct($this->company, $this->owner, ['name' => $name, 'selling_price' => $price] + $extra);
        if (Decimal::isPositive($qty)) {
            $this->stock($this->company, $this->owner, $p, $qty, $cost);
        }

        return $p;
    }

    private function row(Product $p): array
    {
        return app(StockValuation::class)->rows($this->company->fresh(), $this->hq, [$p->id])[$p->id];
    }

    private function pdf(array $query = []): string
    {
        return $this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])
            ->get(route('reports.pdf', ['report' => 'stock'] + $query))->assertOk()->getContent();
    }

    private function exclusiveVat(): void
    {
        $this->company->forceFill(['settings' => array_merge((array) $this->company->settings, ['prices_include_tax' => false])])->save();
        $this->actingAsTenant($this->owner, $this->company);
    }

    public function test_vat_inclusive_prices_show_the_excl_vat_unit_price_used_for_the_totals(): void
    {
        // the reported case: 3 pieces at a shelf price of 60,000 incl. 18% VAT
        $tv = $this->product('Smart TV', '60000', '3', '45000');
        $v = $this->row($tv);
        $this->assertSame('60000.0000', $v['price_per_base']);                // shelf price, incl. VAT
        $this->assertSame('50847.4576', $v['unit_sell_ex_vat']);             // 60,000 / 1.18
        $this->assertSame('152542.37', $v['sales_value']);                   // 180,000 - VAT 27,457.63 (checkout formula)
        $this->assertSame('135000.00', $v['buying_value']);
        $this->assertSame('17542.37', $v['profit']);
        $this->assertSame('profit', $v['status']);

        $text = $this->pdfText($this->pdf());
        $this->assertStringContainsString('Unit Sell Price (excl. VAT)', $text);
        $this->assertStringContainsString('Smart TV 3 Piece 45,000.00 135,000.00 50,847.46 152,542.37 17,542.37 Profit', $text);
        $this->assertStringContainsString('Selling prices include VAT; the sell prices and totals above are shown without VAT.', $text);
        $this->assertStringNotContainsString('60,000.00', $text, 'The VAT-inclusive shelf price is no longer mixed into the totals columns.');
    }

    public function test_vat_exclusive_prices_multiply_directly(): void
    {
        $this->exclusiveVat();
        $tv = $this->product('Smart TV', '60000', '3', '45000');

        $v = $this->row($tv);
        $this->assertSame(['60000.0000', '180000.00', '45000.00'], [$v['unit_sell_ex_vat'], $v['sales_value'], $v['profit']]);
        $text = $this->pdfText($this->pdf());
        $this->assertStringContainsString('Smart TV 3 Piece 45,000.00 135,000.00 60,000.00 180,000.00 45,000.00 Profit', $text);
        $this->assertStringNotContainsString('(excl. VAT)', $text);
        $this->assertStringNotContainsString('Selling prices include VAT', $text);
    }

    public function test_profit_loss_break_even_and_zero_stock_statuses(): void
    {
        $this->exclusiveVat();
        $gain = $this->product('Gain item', '1500', '10', '1000');
        $loss = $this->product('Loss item', '900', '10', '1000');                // sells below cost
        $even = $this->product('Even item', '1000', '10', '1000');
        $none = $this->product('Empty item', '1500', '0', '0');                  // no stock: neither profit nor loss
        $this->assertSame(['profit', 'loss', 'break_even', 'no_stock'], [$this->row($gain)['status'], $this->row($loss)['status'], $this->row($even)['status'], $this->row($none)['status']]);
        // a VAT-inclusive shelf price ABOVE cost can still be a loss once VAT is removed
        $this->company->forceFill(['settings' => array_merge((array) $this->company->settings, ['prices_include_tax' => true])])->save();
        $this->actingAsTenant($this->owner, $this->company);
        $sugar = $this->product('Sugar packet', '2800', '36', '2400');

        $s = $this->row($sugar);
        $this->assertSame(['2372.8814', '85423.73', '86400.00', '-976.27', 'loss'], [$s['unit_sell_ex_vat'], $s['sales_value'], $s['buying_value'], $s['profit'], $s['status']]);

        $pdf = $this->pdf();
        $text = $this->pdfText($pdf);
        $this->assertStringContainsString('Gain item 10 Piece 1,000.00 10,000.00 1,271.19 12,711.86 2,711.86 Profit', $text);
        $this->assertStringContainsString('Loss item 10 Piece 1,000.00 10,000.00 762.71 7,627.12 -2,372.88 Loss', $text);
        $this->assertStringContainsString('Sugar packet 36 Piece 2,400.00 86,400.00 2,372.88 85,423.73 -976.27 Loss', $text);
        $this->assertStringContainsString('Empty item 0 Piece 0.00 0.00 1,271.19 0.00 0.00 —', $text);
        $this->assertStringContainsString('Products at Loss 3', $text);         // loss item, sugar, and the even item once VAT is removed
        $raw = $this->pdfRaw($pdf);
        $this->assertStringContainsString('0.996078 0.949020 0.949020 rg', $raw, 'Loss rows have a subtle red background.');
        $this->assertStringContainsString('0.725490 0.109804 0.109804 rg', $raw, 'Negative amounts and "Loss" are red.');

        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(StockIndex::class)->call('loadValuation')
            ->assertSee('data-status="profit"', false)->assertSee('data-status="loss"', false)->assertSee('data-status="no_stock"', false)
            ->assertSee('bg-red-50/70', false)
            ->assertSeeInOrder(['Products at Loss', '3']);
    }

    public function test_break_even_label_in_a_vat_exclusive_company(): void
    {
        $this->exclusiveVat();
        $this->product('Even item', '1000', '10', '1000');
        $this->assertStringContainsString('Even item 10 Piece 1,000.00 10,000.00 1,000.00 10,000.00 0.00 Break-even', $this->pdfText($this->pdf()));
        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(StockIndex::class)->call('loadValuation')->assertSee('data-status="break_even"', false)->assertSee('Break-even')
            ->assertSee('Unit Sell Price')->assertDontSee('Unit Sell Price (excl. VAT)');
    }

    public function test_branch_prices_weighted_cost_units_and_missing_values(): void
    {
        $this->exclusiveVat();
        $soap = $this->product('Soap', '1500', '10', '1000');
        $this->stock($this->company, $this->owner, $soap, '10', '1300');              // WAC 1,150
        app(PriceService::class)->setPrice($soap, $this->baseUnitOf($soap), '1800', $this->hq, $this->owner);
        $juice = $this->product('Juice', '0', '24', '800');
        $carton = $this->packaging($juice, 'ctn', '24');
        app(PriceService::class)->setPrice($juice, $carton, '24000', null, $this->owner);
        $this->baseUnitOf($juice)->forceFill(['can_sell' => false])->save();          // sold by the carton only: 1,000 per piece
        $bread = $this->product('Bread', '0', '5', '200');                             // no price

        $text = $this->pdfText($this->pdf());
        $this->assertStringContainsString('Soap 20 Piece 1,150.00 23,000.00 1,800.00 36,000.00 13,000.00 Profit', $text);
        $this->assertStringContainsString('Juice 24 Piece 800.00 19,200.00 1,000.00 24,000.00 4,800.00 Profit', $text);
        $this->assertStringContainsString('Bread 5 Piece 200.00 1,000.00 N/A N/A N/A Price missing', $text);
        $this->assertSame('price_missing', $this->row($bread)['status']);
    }

    public function test_pdf_totals_equal_web_totals_and_details_option_is_kept(): void
    {
        $this->product('Gain item', '1500', '10', '1000');
        $this->product('Loss item', '900', '10', '1000');
        $t = app(StockValuation::class)->totals($this->company, $this->hq, StockOnHandReport::filtersFrom([]));

        $text = $this->pdfText($this->pdf());
        $this->actingAsTenant($this->owner, $this->company);
        $web = Livewire::test(StockIndex::class)->call('loadValuation');
        foreach (['buying_value', 'sales_value', 'profit'] as $key) {
            $value = Decimal::format($t[$key]);
            $this->assertStringContainsString($value, $text, $key);
            $web->assertSee($value);
        }
        $this->assertStringContainsString('Total (2 products) '.Decimal::format($t['buying_value']).' '.Decimal::format($t['sales_value']).' '.Decimal::format($t['profit']), $text);

        $details = $this->pdfText($this->pdf(['details' => 1]));
        $this->assertStringContainsString('Product SKU Category Quantity Unit Buy Price', $details);
    }
}
