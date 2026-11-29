<?php

namespace Tests\Feature\Inventory;

use App\Enums\LocationType;
use App\Livewire\Inventory\StockIndex;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Reports\Exports\StockOnHandReport;
use App\Services\Catalogue\CategoryService;
use App\Services\Catalogue\PriceService;
use App\Services\Inventory\OpeningStockService;
use App\Services\Inventory\StockValuation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\WithVat;
use Tests\TestCase;

/**
 * Stock on hand valuation: buying value (WAC), expected sales value (current
 * effective price, VAT stripped when prices include VAT) and PROJECTED gross
 * profit. Expected numbers are worked out by hand in each test.
 */
class StockValuationTest extends TestCase
{
    use CreatesInventory, CreatesPos, CreatesTenants, RefreshDatabase, WithVat;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    private Branch $hq;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->owner = $this->createOwner($this->company);
        $this->hq = $this->headOffice($this->company);
        $this->actingAsTenant($this->owner, $this->company);
    }

    private function row(Product $product, ?Branch $branch = null): array
    {
        return app(StockValuation::class)->rows($this->company->fresh(), $branch ?? $this->hq, [$product->id])[$product->id];
    }

    private function totals(array $filters = [], ?Branch $branch = null): array
    {
        return app(StockValuation::class)->totals($this->company->fresh(), $branch ?? $this->hq, StockOnHandReport::filtersFrom($filters));
    }

    private function exclusiveVat(): void
    {
        $this->company->forceFill(['settings' => array_merge((array) $this->company->settings, ['prices_include_tax' => false])])->save();
        $this->actingAsTenant($this->owner, $this->company);              // the tenant context reloads the company
    }

    public function test_buying_value_uses_weighted_average_cost_and_vat_inclusive_prices_are_stripped(): void
    {
        $soap = $this->makeProduct($this->company, $this->owner, ['name' => 'Soap', 'selling_price' => '1500']);
        $this->stock($this->company, $this->owner, $soap, '10', '1000');
        $this->stock($this->company, $this->owner, $soap, '10', '1300');   // WAC = (10x1000 + 10x1300) / 20 = 1150

        $v = $this->row($soap);
        $this->assertSame('20.0000', $v['on_hand']);
        $this->assertSame('1150.0000', $v['average_cost']);
        $this->assertSame('23000.00', $v['buying_value']);               // 20 x 1150
        // gross 20 x 1500 = 30000; VAT 18% inside: round2(30000 x 18 / 118) = 4576.27
        $this->assertSame('4576.27', $v['output_tax']);
        $this->assertSame('25423.73', $v['sales_value']);
        $this->assertSame('2423.73', $v['profit']);
        $this->assertSame('9.5', $v['margin']);                          // 2423.73 / 25423.73 = 9.53%
        $this->assertFalse($v['cost_missing']);
        $this->assertFalse($v['price_missing']);
    }

    public function test_vat_exclusive_prices_and_exempt_products(): void
    {
        $this->exclusiveVat();
        $soap = $this->makeProduct($this->company, $this->owner, ['selling_price' => '1500']);
        $rice = $this->makeProduct($this->company, $this->owner, ['selling_price' => '3000', 'tax_class' => 'exempt']);
        $this->stock($this->company, $this->owner, $soap, '20', '1150');
        $this->stock($this->company, $this->owner, $rice, '4', '2500');

        $v = $this->row($soap);
        $this->assertSame('30000.00', $v['sales_value']);                // excl. VAT already: 20 x 1500
        $this->assertSame('7000.00', $v['profit']);
        $this->assertSame('23.3', $v['margin']);

        $r = $this->row($rice);
        $this->assertSame('12000.00', $r['sales_value']);
        $this->assertSame('0.00', $r['output_tax']);
        $this->assertSame('2000.00', $r['profit']);
    }

    public function test_branch_price_overrides_company_price_only_in_that_branch(): void
    {
        $this->exclusiveVat();
        $town = $this->createBranch($this->company, ['name' => 'Town']);
        $soap = $this->makeProduct($this->company, $this->owner, ['selling_price' => '1500']);
        app(PriceService::class)->setPrice($soap, $this->baseUnitOf($soap), '1600', null, $this->owner);   // company price
        app(PriceService::class)->setPrice($soap, $this->baseUnitOf($soap), '1800', $this->hq, $this->owner);
        $this->stock($this->company, $this->owner, $soap, '10', '1000');

        $v = $this->row($soap);
        $this->assertSame('1800.0000', $v['price_per_base']);
        $this->assertSame('branch_unit', $v['price_source']);
        $this->assertSame('18000.00', $v['sales_value']);

        $other = $this->row($soap, $town);                                 // no stock there, company price
        $this->assertSame('1600.0000', $other['price_per_base']);
        $this->assertSame('0.00', $other['sales_value']);
        $this->assertSame('0.00', $other['buying_value']);
    }

    public function test_packaging_units_fractions_and_no_double_counting(): void
    {
        $this->exclusiveVat();
        // sold only by the carton of 24: price per base piece = 24000 / 24 = 1000
        $juice = $this->makeProduct($this->company, $this->owner, ['name' => 'Juice', 'selling_price' => '0']);
        $carton = $this->packaging($juice, 'ctn', '24');
        app(PriceService::class)->setPrice($juice, $carton, '24000', null, $this->owner);
        $this->baseUnitOf($juice)->forceFill(['can_sell' => false])->save();
        $this->stock($this->company, $this->owner, $juice, '48', '800');     // 2 cartons, in pieces

        $v = $this->row($juice);
        $this->assertSame('1000.0000', $v['price_per_base']);
        $this->assertSame('24000.00', $v['shelf_price']);
        $this->assertSame('24', $v['price_factor']);
        $this->assertSame('48000.00', $v['sales_value']);                 // 48 pieces x 1000, never 48 cartons
        $this->assertSame('38400.00', $v['buying_value']);

        // weighed goods: 2.5 kg at 4000/kg cost, 5200/kg price
        $sugar = $this->makeProduct($this->company, $this->owner, ['name' => 'Sugar', 'base_unit_id' => $this->unit($this->company, 'kg')->id, 'product_type' => 'weighed', 'selling_price' => '5200']);
        $this->stock($this->company, $this->owner, $sugar, '2.5', '4000');
        $s = $this->row($sugar);
        $this->assertSame('10000.00', $s['buying_value']);
        $this->assertSame('13000.00', $s['sales_value']);
        $this->assertSame('3000.00', $s['profit']);

        // stock in two locations is added once (on hand = sellable)
        $this->stock($this->company, $this->owner, $sugar, '1.5', '4000', LocationType::MainStore);
        $this->assertSame('4.0000', $this->row($sugar)['sellable']);
        $this->assertSame('4.0000', $this->row($sugar)['on_hand']);
    }

    public function test_zero_stock_is_zero_and_missing_cost_or_price_is_unknown_not_zero(): void
    {
        $empty = $this->makeProduct($this->company, $this->owner, ['selling_price' => '900']);
        $v = $this->row($empty);
        $this->assertSame(['0.00', '0.00', '0.00'], [$v['buying_value'], $v['sales_value'], $v['profit']]);
        $this->assertNull($v['margin']);
        $this->assertFalse($v['cost_missing']);

        $noPrice = $this->makeProduct($this->company, $this->owner, ['name' => 'No price', 'selling_price' => '0']);
        $this->stock($this->company, $this->owner, $noPrice, '5', '200');
        $np = $this->row($noPrice);
        $this->assertTrue($np['price_missing']);
        $this->assertSame('1000.00', $np['buying_value']);
        $this->assertNull($np['sales_value']);
        $this->assertNull($np['profit']);
        $this->assertNull($np['margin']);

        // confirmed zero-cost opening stock: average cost 0 -> cost unknown, never "100% margin"
        $gift = $this->makeProduct($this->company, $this->owner, ['name' => 'Gift', 'selling_price' => '1180']);
        $service = app(OpeningStockService::class);
        $doc = $service->saveDraft($this->company, null, ['branch_id' => $this->hq->id, 'location_id' => $this->location($this->hq, LocationType::SalesFloor)->id,
            'opening_date' => today()->toDateString(), 'zero_cost_reason' => 'Supplier samples'], [
                ['product_id' => $gift->id, 'product_unit_id' => $this->baseUnitOf($gift)->id, 'quantity' => '3', 'unit_cost' => '0', 'zero_cost_confirmed' => true],
            ], $this->owner);
        $service->post($doc, $this->owner);
        $g = $this->row($gift);
        $this->assertTrue($g['cost_missing']);
        $this->assertNull($g['buying_value']);
        $this->assertSame('3000.00', $g['sales_value']);                   // 3 x 1180 / 1.18
        $this->assertNull($g['profit']);

        $t = $this->totals();
        $this->assertSame(1, $t['missing_cost']);
        $this->assertSame(1, $t['missing_price']);
        $this->assertSame('1000.00', $t['buying_value']);                 // only the product with a cost
        $this->assertSame('3000.00', $t['sales_value']);                  // only the product with a price
        $this->assertSame('0.00', $t['profit']);                          // no product has both
        $this->assertSame(0, $t['profit_products']);
        $this->assertNull($t['margin']);
    }

    public function test_negative_margin_is_kept_negative(): void
    {
        $this->exclusiveVat();
        $loss = $this->makeProduct($this->company, $this->owner, ['selling_price' => '1500']);
        $this->stock($this->company, $this->owner, $loss, '10', '2000');

        $v = $this->row($loss);
        $this->assertSame('-5000.00', $v['profit']);
        $this->assertSame('-33.3', $v['margin']);
        $this->assertSame(1, $this->totals()['negative_margin']);
    }

    public function test_expired_and_quarantined_stock_is_excluded_from_the_projection_but_stays_on_hand(): void
    {
        $this->exclusiveVat();
        $milk = $this->makeProduct($this->company, $this->owner, ['name' => 'Milk', 'track_batches' => true, 'track_expiry' => true, 'selling_price' => '2000']);
        $this->stock($this->company, $this->owner, $milk, '6', '1000', LocationType::SalesFloor, ['batch_number' => 'OLD', 'expires_on' => today()->addDay()->toDateString()]);
        $this->stock($this->company, $this->owner, $milk, '10', '1000', LocationType::SalesFloor, ['batch_number' => 'NEW', 'expires_on' => today()->addDays(60)->toDateString()]);
        $this->stock($this->company, $this->owner, $milk, '4', '1000', LocationType::MainStore, ['batch_number' => 'NEW', 'expires_on' => today()->addDays(60)->toDateString()]);
        // the main store is taken out of use: its 4 are not sellable (a fixture change to a location, never to stock)
        StockLocation::forCompany($this->company)->whereKey($this->location($this->hq, LocationType::MainStore)->id)->update(['is_active' => false]);
        $movements = StockMovement::forCompany($this->company)->count();

        $this->travel(3)->days();                                         // lot OLD has expired
        $v = $this->row($milk);
        $this->assertSame('20.0000', $v['on_hand']);                      // definition unchanged
        $this->assertSame('6.0000', $v['expired']);
        $this->assertSame('4.0000', $v['unavailable']);
        $this->assertSame('10.0000', $v['sellable']);
        $this->assertSame('10000.00', $v['buying_value']);
        $this->assertSame('20000.00', $v['sales_value']);
        $this->assertSame('20000.00', $v['on_hand_value']);              // existing "value" = on hand x WAC

        $t = $this->totals();
        $this->assertSame('6000.00', $t['expired_value']);
        $this->assertSame('4000.00', $t['unavailable_value']);
        $this->assertSame('20000.00', $t['on_hand_value']);
        $this->assertSame($movements, StockMovement::forCompany($this->company)->count(), 'Valuation never writes stock.');
    }

    public function test_grand_totals_cover_every_matching_product_and_respect_category_and_branch(): void
    {
        $this->exclusiveVat();
        $drinks = app(CategoryService::class)->create($this->company, 'Drinks');
        $expected = ['buy' => '0', 'sales' => '0'];
        for ($i = 1; $i <= 27; $i++) {                                    // more than one page (25)
            $p = $this->makeProduct($this->company, $this->owner, ['name' => sprintf('Item %02d', $i), 'selling_price' => (string) (1000 + $i)]);
            $this->stock($this->company, $this->owner, $p, (string) $i, '900');
            $expected['buy'] = bcadd($expected['buy'], bcmul((string) $i, '900', 2), 2);
            $expected['sales'] = bcadd($expected['sales'], bcmul((string) $i, (string) (1000 + $i), 2), 2);
        }
        $cola = $this->makeProduct($this->company, $this->owner, ['name' => 'Cola', 'category_id' => $drinks->id, 'selling_price' => '1000']);
        $this->stock($this->company, $this->owner, $cola, '3', '700');

        $all = $this->totals();
        $this->assertSame(28, $all['products']);
        $this->assertSame(bcadd($expected['buy'], '2100', 2), $all['buying_value']);
        $this->assertSame(bcadd($expected['sales'], '3000', 2), $all['sales_value']);
        $this->assertSame(bcsub($all['sales_value'], $all['buying_value'], 2), $all['profit']);

        // totals equal the sum of the rows
        $rows = app(StockValuation::class)->rows($this->company, $this->hq, Product::forCompany($this->company)->pluck('id')->all());
        $this->assertSame($all['buying_value'], array_reduce($rows, fn ($c, $r) => bcadd($c, $r['buying_value'], 2), '0.00'));

        $onlyDrinks = $this->totals(['category' => $drinks->uuid]);
        $this->assertSame(1, $onlyDrinks['products']);
        $this->assertSame('2100.00', $onlyDrinks['buying_value']);
        $this->assertSame('900.00', $onlyDrinks['profit']);

        $this->assertSame(0, $this->totals(['category' => (string) Str::uuid()])['products'], 'Unknown category matches nothing.');
        $this->assertSame(1, $this->totals(['search' => 'Item 07'])['products']);

        $town = $this->createBranch($this->company, ['name' => 'Town']);
        $this->assertSame('0.00', $this->totals([], $town)['buying_value'], 'Another branch\'s stock is never counted.');
    }

    public function test_stock_page_shows_valuation_columns_grand_totals_and_projection_labels(): void
    {
        $this->exclusiveVat();
        $soap = $this->makeProduct($this->company, $this->owner, ['name' => 'Family Soap', 'selling_price' => '1500']);
        $this->stock($this->company, $this->owner, $soap, '10', '2000');
        $bread = $this->makeProduct($this->company, $this->owner, ['name' => 'Bread', 'selling_price' => '0']);
        $this->stock($this->company, $this->owner, $bread, '2', '500');

        Livewire::test(StockIndex::class)
            ->assertSee('Calculating totals for every matching product')     // first paint: table now, totals right after
            ->assertSee('wire:init="loadValuation"', false)
            ->assertSee('Family Soap')
            ->call('loadValuation')
            ->assertDontSee('wire:init="loadValuation"', false)
            ->assertSeeInOrder(['Total Buy Value', '21,000.00', 'Total Expected Sales', '15,000.00', 'Total Expected Profit', '-5,000.00', 'Products at Loss', '1'])
            ->assertSee('before operating expenses')
            ->assertSeeInOrder(['Product', 'Quantity', 'Unit Buy Price', 'Total Buy Price', 'Unit Sell Price', 'Total Sell Price', 'Expected Profit', 'Status'])
            ->assertSee('data-status="loss"', false)->assertSee('Loss')
            ->assertSee('data-status="price_missing"', false)->assertSee('Price missing')->assertSee('N/A')
            ->assertSee('All 2 matching products (all pages)')
            ->assertSee('have no selling price')
            ->assertSee('data-stack', false)                              // stacked cards on phones
            ->assertSee('data-pdf-download="stock"', false)
            ->assertSee('data-stack-hide', false)
            ->set('search', 'soap')
            ->assertSee('Figures below cover all 1 products matching the filters')
            ->assertSee('href="'.e(route('reports.pdf', ['report' => 'stock', 'search' => 'soap'])).'"', false);

        // computed totals are reused: a fresh visit shows them on the first paint
        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(StockIndex::class)->assertDontSee('Calculating totals')->assertSee('21,000.00');
        // ... until stock changes in this branch
        $this->actingAsTenant($this->owner, $this->company);
        $this->stock($this->company, $this->owner, $soap, '1', '2000');
        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(StockIndex::class)->assertSee('Calculating totals');
    }

    public function test_totals_stay_bounded_in_queries_and_memory_for_a_large_catalogue(): void
    {
        $n = 6000;
        $this->bulkProducts($n);
        $valuation = app(StockValuation::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $before = memory_get_usage(true);
        $t = $valuation->totals($this->company, $this->hq, StockOnHandReport::filtersFrom([]));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($n, $t['products']);
        $this->assertSame(bcmul((string) $n, '9000', 2), $t['buying_value']);   // 10 x 900 each
        $this->assertLessThan(120, $queries, 'Chunked: a fixed number of queries per 500 products.');
        $this->assertLessThan(48 * 1048576, memory_get_usage(true) - $before);
    }

    /** $n products with 10 units each at cost 900 in the HQ sales floor (direct fixture rows, test database only). */
    private function bulkProducts(int $n): void
    {
        $cid = $this->company->id;
        $cat = $this->defaultCategory($this->company)->id;
        $pc = $this->unit($this->company, 'pc')->id;
        $floor = $this->location($this->hq, LocationType::SalesFloor)->id;
        $now = now();
        foreach (array_chunk(range(1, $n), 1000) as $chunk) {
            DB::table('products')->insert(array_map(fn ($i) => ['uuid' => (string) Str::uuid(), 'company_id' => $cid, 'category_id' => $cat, 'base_unit_id' => $pc,
                'name' => "Bulk {$i}", 'sku' => "BULK-{$i}", 'product_type' => 'standard', 'tax_class' => 'standard', 'selling_price' => '1180', 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now], $chunk));
        }
        $ids = DB::table('products')->where('company_id', $cid)->where('sku', 'like', 'BULK-%')->pluck('id');
        foreach ($ids->chunk(1000) as $chunk) {
            DB::table('product_units')->insert($chunk->map(fn ($id) => ['company_id' => $cid, 'product_id' => $id, 'unit_id' => $pc, 'factor' => 1, 'is_base' => true, 'can_purchase' => true, 'can_sell' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now])->values()->all());
            DB::table('inventory_costs')->insert($chunk->map(fn ($id) => ['company_id' => $cid, 'branch_id' => $this->hq->id, 'product_id' => $id, 'quantity' => 10, 'average_cost' => 900, 'last_cost' => 900, 'created_at' => $now, 'updated_at' => $now])->values()->all());
            DB::table('stock_balances')->insert($chunk->map(fn ($id) => ['company_id' => $cid, 'branch_id' => $this->hq->id, 'location_id' => $floor, 'product_id' => $id, 'quantity' => 10, 'created_at' => $now, 'updated_at' => $now])->values()->all());
        }
        $this->assertSame($n * 10, (int) StockBalance::forCompany($this->company)->sum('quantity'));
    }
}
