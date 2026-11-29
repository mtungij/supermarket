<?php

namespace Tests\Feature\Reports;

use App\Enums\LocationType;
use App\Enums\SystemRole;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Reports\Exports\StockOnHandReport;
use App\Services\Catalogue\CategoryService;
use App\Services\Inventory\OpeningStockService;
use App\Services\Inventory\StockValuation;
use App\Support\Decimal;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\ReadsPdf;
use Tests\Concerns\WithVat;
use Tests\TestCase;

/** PDF downloads: content, formatting, permissions, tenant isolation and size safeguards. */
class PdfReportsTest extends TestCase
{
    use CreatesInventory, CreatesPos, CreatesTenants, ReadsPdf, RefreshDatabase, WithVat;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    private Branch $hq;

    private Product $soap;

    protected function setUp(): void
    {
        parent::setUp();
        config(['reports.pdf.per_minute' => 1000]);                        // the rate limit has its own test
        $this->company = $this->createCompany(attributes: ['name' => 'Mama Neema Supermarket']);
        $this->owner = $this->createOwner($this->company);
        $this->hq = $this->headOffice($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        $this->soap = $this->makeProduct($this->company, $this->owner, ['name' => 'Family Soap', 'selling_price' => '1500']);
        $this->stock($this->company, $this->owner, $this->soap, '10', '1000');
    }

    /** GET a report as $user (a real HTTP request: session-resolved tenant, middleware, permission). */
    private function pdf(User $user, string $report, array $query = [], ?Company $company = null)
    {
        $company ??= $this->company;

        return $this->actingAs($user)->withSession([TenantResolver::SESSION_COMPANY => $company->id])
            ->get(route('reports.pdf', ['report' => $report] + $query));
    }

    private function sellSoap(User $cashier, string $qty = '2'): void
    {
        $this->actingAsTenant($cashier, $this->company);
        $this->sell($this->company, $cashier, $this->device($this->hq, 'Till '.Str::random(4)),
            [['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => $qty]],
            [['payment_method_id' => $this->method($this->company)->id, 'amount' => (string) ((int) $qty * 1500)]]);
    }

    public function test_stock_pdf_has_header_filters_columns_all_rows_totals_and_page_numbers(): void
    {
        $drinks = app(CategoryService::class)->create($this->company, 'Drinks');
        for ($i = 1; $i <= 30; $i++) {                                     // more rows than one screen page
            $p = $this->makeProduct($this->company, $this->owner, ['name' => sprintf('Juice %02d', $i), 'category_id' => $drinks->id, 'selling_price' => '1180']);
            $this->stock($this->company, $this->owner, $p, '2', '500');
        }

        $response = $this->pdf($this->owner, 'stock', ['category' => $drinks->uuid])->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment; filename="stock-and-profit-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $text = $this->pdfText($response->getContent());
        foreach (['Mama Neema Supermarket', 'Branch: '.$this->hq->name, 'STOCK & PROFIT REPORT', 'Filters: Category: Drinks', 'Currency: TZS', 'Date: ',
            'Total Buy Value', 'Total Expected Sales', 'Total Expected Profit', 'Products at Loss',
            'Product Quantity Unit Buy Price Total Buy Price Unit Sell Price (excl. VAT) Total Sell Price Expected Profit Status',
            'Juice 01', 'Juice 30', 'Total (30 products)', 'Expected profit is calculated using current selling prices before operating expenses.', 'Page 1 of'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        // 30 x (2 x 500) = 30,000.00 buying; 30 x 2 x 1180 / 1.18 = 60,000.00 expected sales (excl. VAT)
        $this->assertStringContainsString('30,000.00', $text);
        $this->assertStringContainsString('60,000.00', $text);
        $this->assertStringNotContainsString('Family Soap', $text, 'Category filter applies to the PDF.');
        $this->assertMatchesRegularExpression('/Printed \d\d\/\d\d\/\d{4} \d\d:\d\d by /', $text);
        // simple business PDF: no technical explanations, no unavailable-stock section when there is none
        foreach (['weighted average', 'branch price', 'Margin %', 'Not sellable', 'SKU', 'Category Drinks', 'Stock not available for sale'] as $technical) {
            $this->assertStringNotContainsString($technical, $text);
        }
        $this->assertSame([841.89, 595.276], $this->pdfPageSize($response->getContent()), 'A4 landscape: eight readable columns.');
    }

    public function test_every_report_downloads_as_a_valid_pdf(): void
    {
        $this->sellSoap($this->owner);
        $this->actingAsTenant($this->owner, $this->company);
        $doc = app(OpeningStockService::class)->saveDraft($this->company, null, ['branch_id' => $this->hq->id, 'location_id' => $this->location($this->hq, LocationType::SalesFloor)->id,
            'opening_date' => today()->toDateString()], [['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '1', 'unit_cost' => '900']], $this->owner);

        $titles = ['stock' => 'STOCK & PROFIT REPORT', 'stock-low' => 'LOW STOCK REPORT', 'stock-expiry' => 'EXPIRY REPORT', 'sales-summary' => 'SALES REPORT',
            'sales-products' => 'PRODUCTS SOLD REPORT', 'sales-transactions' => 'SALES TRANSACTIONS REPORT', 'purchases' => 'PURCHASES REPORT', 'goods-receipts' => 'GOODS RECEIVED REPORT',
            'opening-stock' => 'OPENING STOCK REPORT', 'movements' => 'STOCK MOVEMENTS REPORT', 'transfers' => 'STOCK TRANSFERS REPORT', 'adjustments' => 'STOCK ADJUSTMENTS REPORT'];
        $this->assertEqualsCanonicalizing(array_keys($titles), array_keys(config('reports.pdf.reports')), 'Every registered report is covered.');

        foreach ($titles as $key => $title) {
            $response = $this->pdf($this->owner, $key)->assertOk();
            $text = $this->pdfText($response->getContent());
            $this->assertStringContainsString($title, $text, $key);
            $this->assertStringContainsString('Mama Neema Supermarket', $text, $key);
        }

        $this->assertStringContainsString('Total (1 sales)', $this->pdfText($this->pdf($this->owner, 'sales-transactions')->getContent()));
        $this->assertStringContainsString('Family Soap', $this->pdfText($this->pdf($this->owner, 'sales-products')->getContent()));
        $this->assertStringContainsString($doc->reference, $this->pdfText($this->pdf($this->owner, 'opening-stock')->getContent()));
        $raw = $this->pdf($this->owner, 'movements')->getContent();
        $this->assertStringNotContainsString('Powered by TCPDF', $this->pdfRaw($raw));   // no visible library credit (metadata only)
        $movements = $this->pdfText($raw);
        $this->assertStringContainsString('Goods received', $movements);
        $this->assertStringContainsString('Total (2 movements)', $movements, 'Total labels are never truncated.');
    }

    public function test_permission_is_rechecked_on_every_pdf_request(): void
    {
        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->hq]);
        $this->pdf($cashier, 'stock')->assertForbidden();
        $this->pdf($cashier, 'purchases')->assertForbidden();
        $this->pdf($cashier, 'sales-summary')->assertForbidden();
        $this->pdf($this->owner, 'does-not-exist')->assertNotFound();

        auth()->logout();
        $this->get(route('reports.pdf', ['report' => 'stock']))->assertRedirect(route('login'));

        // revoked while signed in: the next download is refused
        $keeper = $this->addMember($this->company, SystemRole::StoreKeeper, [$this->hq]);
        $this->pdf($keeper, 'stock')->assertOk();
        DB::table('company_user')->where('user_id', $keeper->id)->update(['is_active' => false]);
        $refused = $this->pdf($keeper, 'stock');
        $this->assertContains($refused->getStatusCode(), [302, 403]);      // tenant middleware sends them to "no company"
        $this->assertStringNotContainsString('application/pdf', (string) $refused->headers->get('Content-Type'));
    }

    public function test_cost_and_profit_appear_only_for_financial_roles(): void
    {
        $this->sellSoap($this->owner);
        $manager = $this->addMember($this->company, SystemRole::BranchManager, [$this->hq]);
        $accountant = $this->addMember($this->company, SystemRole::Accountant);

        $managerText = $this->pdfText($this->pdf($manager, 'sales-summary')->assertOk()->getContent());
        $this->assertStringContainsString('Family Soap', $managerText);
        foreach (['Cost', 'Gross profit', 'Profit margin'] as $financial) {
            $this->assertStringNotContainsString($financial, $managerText);
        }

        $accountantText = $this->pdfText($this->pdf($accountant, 'sales-summary')->assertOk()->getContent());
        $this->assertStringContainsString('Cost of goods sold', $accountantText);
        $this->assertStringContainsString('Gross profit', $accountantText);
        $this->assertStringContainsString('Profit margin', $accountantText);
    }

    public function test_a_cashier_only_ever_exports_their_own_sales(): void
    {
        $alice = $this->addMember($this->company, SystemRole::Cashier, [$this->hq]);
        $bob = $this->addMember($this->company, SystemRole::Cashier, [$this->hq]);
        $this->sellSoap($alice, '1');
        $this->sellSoap($bob, '3');

        // cashier filter for someone else is ignored (scope can only narrow)
        $text = $this->pdfText($this->pdf($alice, 'sales-transactions', ['cashier' => $bob->id, 'period' => 'today'])->assertOk()->getContent());
        $this->assertStringContainsString('Total (1 sales)', $text);
        $this->assertStringContainsString('1,500.00', $text);
        $this->assertStringNotContainsString('4,500.00', $text);
        $this->assertStringContainsString('My sales', $text);

        $all = $this->pdfText($this->pdf($this->owner, 'sales-transactions')->getContent());
        $this->assertStringContainsString('Total (2 sales)', $all);
        $this->assertStringContainsString('6,000.00', $all);
    }

    public function test_no_cross_company_leakage_through_query_parameters(): void
    {
        $this->sellSoap($this->owner);
        app(TenantContext::class)->clear();
        $other = $this->createCompany(attributes: ['name' => 'Rival Mart']);
        $rival = $this->createOwner($other);
        $drinks = app(CategoryService::class)->create($this->company, 'Drinks');

        // company A's category / branch uuids sent by company B's owner match nothing in B, and never show A's data
        $stock = $this->pdfText($this->pdf($rival, 'stock', ['category' => $drinks->uuid], $other)->assertOk()->getContent());
        $this->assertStringContainsString('Rival Mart', $stock);
        $this->assertStringNotContainsString('Mama Neema', $stock);
        $this->assertStringNotContainsString('Family Soap', $stock);
        $this->assertStringContainsString('No products match these filters.', $stock);

        $sales = $this->pdfText($this->pdf($rival, 'sales-summary', ['branch' => $this->hq->uuid], $other)->assertOk()->getContent());
        $this->assertStringContainsString('No accessible branch', $sales);
        $this->assertStringNotContainsString('Family Soap', $sales);

        foreach (array_keys(config('reports.pdf.reports')) as $key) {
            $text = $this->pdfText($this->pdf($rival, $key, [], $other)->assertOk()->getContent());
            $this->assertStringNotContainsString('Family Soap', $text, $key);
            $this->assertStringNotContainsString('Mama Neema', $text, $key);
        }
    }

    public function test_invalid_filters_are_rejected_and_oversized_exports_refused_before_rendering(): void
    {
        $this->pdf($this->owner, 'stock', ['stock' => 'everything'])->assertSessionHasErrors('stock');
        $this->pdf($this->owner, 'movements', ['from' => 'yesterday; DROP'])->assertSessionHasErrors('from');

        config(['reports.pdf.max_rows' => 0]);
        $this->from(route('inventory.stock'))->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])
            ->get(route('reports.pdf', ['report' => 'stock']))
            ->assertRedirect(route('inventory.stock'))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'more than the 0 allowed'));

        // a link from another site is not bounced back to that site
        $this->withHeader('Referer', 'https://evil.example/phish')->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])
            ->get(route('reports.pdf', ['report' => 'stock']))
            ->assertRedirect(route('dashboard'));
    }

    public function test_pdf_downloads_are_rate_limited_per_user(): void
    {
        config(['reports.pdf.per_minute' => 2]);
        $this->pdf($this->owner, 'stock-low')->assertOk();
        $this->pdf($this->owner, 'stock-low')->assertOk();
        $this->pdf($this->owner, 'stock-low')->assertStatus(429);
    }

    public function test_swahili_labels(): void
    {
        $this->owner->forceFill(['locale' => 'sw'])->save();
        $response = $this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id, 'locale' => 'sw'])
            ->get(route('reports.pdf', ['report' => 'stock']))->assertOk();
        $text = $this->pdfText($response->getContent());
        $this->assertStringContainsString('RIPOTI YA STOCK NA FAIDA', $text);
        $this->assertStringContainsString('Ukurasa 1 kati ya', $text);
        foreach (['Jumla ya Thamani ya Manunuzi', 'Bidhaa', 'Idadi', 'Bei ya Kununua', 'Jumla ya Manunuzi', 'Bei ya Kuuza (bila VAT)', 'Jumla ya Mauzo Tarajiwa', 'Faida Tarajiwa', 'Hali', 'Faida'] as $sw) {
            $this->assertStringContainsString($sw, $text);
        }
        $this->assertStringContainsString('Faida inayotarajiwa imekokotolewa kwa bei za sasa, kabla ya gharama za uendeshaji.', $text);
    }

    /** Own PHP process: a clean baseline, like one web worker (the shared test process accumulates memory). */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_large_stock_pdf_stays_within_a_128mb_worker(): void
    {
        $n = 6000;
        $this->bulkProducts($n);

        gc_collect_cycles();
        $base = memory_get_usage();
        memory_reset_peak_usage();
        $response = $this->pdf($this->owner, 'stock')->assertOk();
        $peak = memory_get_peak_usage() - $base;

        $pdf = $response->getContent();
        $this->assertGreaterThan(100, $this->pdfPages($pdf));
        $text = $this->pdfText($pdf);
        $this->assertStringContainsString('Bulk product 5999', $text);
        $this->assertStringContainsString('Total (6,001 products)', $text);
        $this->assertLessThan(80 * 1048576, $peak, sprintf('Peak %.1f MB', $peak / 1048576));
        $this->assertLessThan(128 * 1048576, memory_get_peak_usage(), 'Whole process, framework included, under 128 MB.');
    }

    /** $n products with 10 pieces each at cost 900, price 1180 incl. VAT (direct fixture rows, test database only). */
    private function bulkProducts(int $n, string $name = 'Bulk product'): void
    {
        $cid = $this->company->id;
        $cat = $this->defaultCategory($this->company)->id;
        $pc = $this->unit($this->company, 'pc')->id;
        $floor = $this->location($this->hq, LocationType::SalesFloor)->id;
        $now = now();
        foreach (array_chunk(range(1, $n), 1000) as $chunk) {
            DB::table('products')->insert(array_map(fn ($i) => ['uuid' => (string) Str::uuid(), 'company_id' => $cid, 'category_id' => $cat, 'base_unit_id' => $pc,
                'name' => "{$name} {$i}", 'sku' => "BULK-{$i}", 'product_type' => 'standard', 'tax_class' => 'standard', 'selling_price' => '1180',
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now], $chunk));
        }
        foreach (DB::table('products')->where('company_id', $cid)->where('sku', 'like', 'BULK-%')->pluck('id')->chunk(1000) as $ids) {
            DB::table('product_units')->insert($ids->map(fn ($id) => ['company_id' => $cid, 'product_id' => $id, 'unit_id' => $pc, 'factor' => 1, 'is_base' => true, 'can_purchase' => true, 'can_sell' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now])->values()->all());
            DB::table('inventory_costs')->insert($ids->map(fn ($id) => ['company_id' => $cid, 'branch_id' => $this->hq->id, 'product_id' => $id, 'quantity' => 10, 'average_cost' => 900, 'last_cost' => 900, 'created_at' => $now, 'updated_at' => $now])->values()->all());
            DB::table('stock_balances')->insert($ids->map(fn ($id) => ['company_id' => $cid, 'branch_id' => $this->hq->id, 'location_id' => $floor, 'product_id' => $id, 'quantity' => 10, 'created_at' => $now, 'updated_at' => $now])->values()->all());
        }
    }

    public function test_stock_pdf_totals_match_the_valuation_and_unavailable_stock_is_listed_separately(): void
    {
        $milk = $this->makeProduct($this->company, $this->owner, ['name' => 'Fresh Milk', 'track_batches' => true, 'track_expiry' => true, 'selling_price' => '2360']);
        $this->stock($this->company, $this->owner, $milk, '4', '1000', LocationType::SalesFloor, ['batch_number' => 'OLD', 'expires_on' => today()->addDay()->toDateString()]);
        $this->stock($this->company, $this->owner, $milk, '6', '1000', LocationType::SalesFloor, ['batch_number' => 'NEW', 'expires_on' => today()->addDays(90)->toDateString()]);
        $long = 'Azam Mango Juice 500ml PET Bottle Extra Long Product Name For Wrapping Tests In The Printed Report';
        $juice = $this->makeProduct($this->company, $this->owner, ['name' => $long, 'selling_price' => '1180']);
        $this->stock($this->company, $this->owner, $juice, '3', '700');
        $this->travel(3)->days();                                          // lot OLD has expired

        $this->actingAsTenant($this->owner, $this->company);
        $t = app(StockValuation::class)->totals($this->company, $this->hq, StockOnHandReport::filtersFrom([]));
        $text = $this->pdfText($this->pdf($this->owner, 'stock')->assertOk()->getContent());

        // the printed totals are exactly the valuation service's totals (presentation only changed)
        foreach (['buying_value', 'sales_value', 'profit'] as $key) {
            $this->assertStringContainsString(Decimal::format($t[$key]), $text, $key);
        }
        $this->assertSame('18100.00', $t['buying_value']);                // soap 10 x 1000 + milk 6 x 1000 + juice 3 x 700
        // milk: 6 sellable in the main table, the 4 expired in their own section, never in expected sales
        $this->assertStringContainsString('Fresh Milk 6 Piece 1,000.00 6,000.00 2,000.00 12,000.00 6,000.00 Profit', $text);   // 2,360 incl. VAT = 2,000 excl.
        $this->assertStringContainsString('Stock not available for sale', $text);
        $this->assertStringContainsString('Fresh Milk 4 Piece 0 Piece 4,000.00', $text);
        $this->assertStringContainsString('Not included in expected sales or expected profit.', $text);
        $this->assertStringContainsString($long, $text, 'Long names wrap; nothing is cut.');
        $this->assertStringNotContainsString('…', $text);
    }

    public function test_sku_and_category_are_a_report_option(): void
    {
        $plain = $this->pdf($this->owner, 'stock')->getContent();
        $this->assertStringNotContainsString($this->soap->sku, $this->pdfText($plain));

        $detailed = $this->pdf($this->owner, 'stock', ['details' => 1])->assertOk()->getContent();
        $text = $this->pdfText($detailed);
        $this->assertStringContainsString('Product SKU Category Quantity', $text);
        $this->assertStringContainsString($this->soap->sku, $text);
        $this->assertSame([841.89, 595.276], $this->pdfPageSize($detailed), 'The wider table is landscape.');
    }

    public function test_reports_print_the_registered_company_name_not_the_application_name(): void
    {
        config(['app.name' => 'Supermarket SaaS']);
        $this->company->forceFill(['name' => 'Duka la Mama Rehema'])->save();

        foreach (array_keys(config('reports.pdf.reports')) as $key) {
            $text = $this->pdfText($this->pdf($this->owner, $key)->assertOk()->getContent());
            $this->assertStringContainsString('Duka la Mama Rehema', $text, $key);
            $this->assertStringNotContainsString('Supermarket SaaS', $text, $key);
            $this->assertStringNotContainsString('ShopPilot', $text, $key);
        }
    }

    public function test_a_1000_product_stock_pdf_lists_every_product_over_many_pages(): void
    {
        $this->bulkProducts(1000, 'Bidhaa ya majaribio yenye jina refu sana kwa ajili ya kupima mpangilio');
        $pdf = $this->pdf($this->owner, 'stock')->assertOk()->getContent();
        $runs = collect($this->pdfRuns($pdf));
        $pages = $this->pdfPages($pdf);

        $this->assertGreaterThan(20, $pages);
        $this->assertSame($pages, $runs->where('text', 'Product')->count(), 'Column headers repeat on every page.');
        $this->assertSame($pages, $runs->filter(fn ($r) => str_starts_with($r['text'], 'Page '))->count());
        $text = $this->pdfText($pdf);
        $this->assertStringContainsString('Bidhaa ya majaribio yenye jina refu sana kwa ajili ya kupima mpangilio 1000', $text);
        $this->assertStringContainsString('Total (1,001 products)', $text);
        $this->assertStringContainsString('9,010,000.00', $text);           // 1000 x 10 x 900 + soap 10 x 1000
    }
}
