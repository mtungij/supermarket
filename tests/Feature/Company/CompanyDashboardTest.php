<?php

namespace Tests\Feature\Company;

use App\Enums\LocationType;
use App\Enums\SystemRole;
use App\Livewire\Company\Dashboard;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Dashboard\CompanyDashboard;
use App\Services\Inventory\OpeningStockService;
use App\Services\Pos\CheckoutService;
use App\Services\Pos\SaleReturnService;
use App\Support\Decimal;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\WithVat;
use Tests\TestCase;

class CompanyDashboardTest extends TestCase
{
    use CreatesInventory, CreatesPos, CreatesTenants, RefreshDatabase, WithVat;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    private Product $soap;

    private array $devices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->owner = $this->createOwner($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        $this->soap = $this->makeProduct($this->company, $this->owner, ['name' => 'FAMILY SOAP', 'selling_price' => '2500']);
    }

    private function sellSoap(string $qty = '3', ?Branch $branch = null): Sale
    {
        $this->actingAsTenant($this->owner, $this->company);
        $amount = (string) ((int) $qty * 2500);
        $branch ??= $this->headOffice($this->company);
        $this->devices[$branch->id] ??= $this->device($branch, 'Till '.$branch->id);

        return app(CheckoutService::class)->checkout($this->company, $branch, $this->devices[$branch->id], $this->owner, (string) Str::uuid(),
            [['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => $qty]],
            [['payment_method_id' => $this->method($this->company)->id, 'amount' => $amount]]);
    }

    private function r(string $v): string
    {
        return Decimal::round($v, 2);
    }

    private function build(array $branchIds, string $period = 'today', array $can = []): array
    {
        $service = app(CompanyDashboard::class);
        [$from, $to] = $service->range($period, $this->company->timezone);

        return $service->build($this->company, $branchIds, $from, $to, $can + ['sales' => true, 'financial' => true, 'inventory' => true, 'purchases' => true]);
    }

    public function test_sales_refunds_and_gross_profit_use_recorded_cost(): void
    {
        $this->stock($this->company, $this->owner, $this->soap, '10', '1000');
        $sale = $this->sellSoap('3');                                                         // 7,500 incl. 18% tax; COGS 3,000
        app(SaleReturnService::class)->process($sale, $this->owner, (string) Str::uuid(), 'Damaged', $this->method($this->company)->id,
            [['sale_item_id' => $sale->items()->sole()->id, 'quantity' => '1', 'disposition' => 'restock']]);

        // later price rise must NOT change the profit of what was already sold
        $this->stock($this->company, $this->owner, $this->soap, '10', '2000');

        $s = $this->build([$this->headOffice($this->company)->id])['sales'];
        $this->assertSame(1, $s['transactions']);
        $this->assertSame('7500.00', $s['gross_sales']);
        $this->assertSame('2500.00', $s['refunds']);
        $this->assertSame('5000.00', $s['net_sales']);
        $this->assertSame('2000.00', $this->r($s['cogs']));                                  // 3,000 sold - 1,000 returned
        $this->assertSame($this->r(bcsub($s['net_revenue_ex_tax'], '2000', 4)), $this->r($s['gross_profit']));
        $this->assertTrue($s['cost_known']);
        $this->assertSame('52.8', $s['margin']);
        $this->assertSame('FAMILY SOAP', $s['top_products']->first()->label);

        Livewire::test(Dashboard::class)
            ->assertSee('7,500.00')->assertSee('52.8%')->assertSee($sale->sale_number)->assertSee('Partly returned')
            ->assertSee('Not available');                                                         // expenses: never invented
    }

    public function test_gross_profit_is_unavailable_when_no_cost_was_recorded(): void
    {
        $this->stock($this->company, $this->owner, $this->soap, '10', '1000');
        $sale = $this->sellSoap('2');
        DB::table('sales')->where('id', $sale->id)->update(['cost_total' => 0]);               // legacy sale without cost data
        DB::table('sale_items')->where('sale_id', $sale->id)->update(['cost_amount' => 0]);

        $s = $this->build([$this->headOffice($this->company)->id])['sales'];
        $this->assertFalse($s['cost_known']);
        Livewire::test(Dashboard::class)->assertSeeInOrder(['Gross profit', 'Not available', 'These sales have no recorded cost.', 'Gross margin', 'Not available']);
    }

    public function test_stock_valuation_is_at_weighted_cost_never_retail_and_counts_low_and_out_of_stock(): void
    {
        $hq = $this->headOffice($this->company);
        $this->stock($this->company, $this->owner, $this->soap, '10', '1000');
        $this->stock($this->company, $this->owner, $this->soap, '10', '2000');                // average 1,500
        $low = $this->makeProduct($this->company, $this->owner, ['name' => 'LOW', 'reorder_level' => '5']);
        $this->stock($this->company, $this->owner, $low, '2', '100');
        $this->makeProduct($this->company, $this->owner, ['name' => 'EMPTY']);               // active, never stocked

        $inv = $this->build([$hq->id])['inventory'];
        $this->assertSame('30200.00', $inv['valuation']);                                      // 20 x 1,500 + 2 x 100 (retail would be 50,000+)
        $this->assertSame('22', $inv['quantity']);
        $this->assertSame(1, $inv['low_stock']);
        $this->assertSame(1, $inv['out_of_stock']);
        $this->assertSame(3, $inv['active_products']);
        $this->assertSame('30200.00', number_format((float) $inv['by_location']->sum('value'), 2, '.', ''));
    }

    public function test_opening_stock_and_additional_stock_in_are_reported_separately(): void
    {
        $hq = $this->headOffice($this->company);
        $floor = $this->location($hq, LocationType::SalesFloor);
        $new = $this->makeProduct($this->company, $this->owner, ['name' => 'NEW']);
        $this->stock($this->company, $this->owner, $this->soap, '6', '500');
        $this->actingAsTenant($this->owner, $this->company);
        $service = app(OpeningStockService::class);
        $doc = $service->saveDraft($this->company, null, ['branch_id' => $hq->id, 'location_id' => $floor->id, 'opening_date' => today()->toDateString()], [
            ['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '4', 'unit_cost' => '700'],
            ['product_id' => $new->id, 'product_unit_id' => $this->baseUnitOf($new)->id, 'quantity' => '9', 'unit_cost' => '300'],
        ], $this->owner);
        $service->post($doc, $this->owner);

        $types = $this->build([$hq->id])['inventory']['movements_by_type'];
        $this->assertSame(['moves' => 1, 'qty' => '9'], array_intersect_key($types['opening_stock'], ['moves' => 1, 'qty' => 1]));
        $this->assertSame(['moves' => 1, 'qty' => '4'], array_intersect_key($types['stock_in'], ['moves' => 1, 'qty' => 1]));
        $this->assertSame('6', $types['goods_receipt']['qty']);
    }

    public function test_purchases_ordered_awaiting_receiving_and_received_are_distinct(): void
    {
        $hq = $this->headOffice($this->company);
        $supplier = $this->makeSupplier($this->company);
        $open = $this->approvedOrder($this->company, $hq, $supplier, [[$this->soap, $this->baseUnitOf($this->soap), '10', '1000']], $this->owner);
        $done = $this->approvedOrder($this->company, $hq, $supplier, [[$this->soap, $this->baseUnitOf($this->soap), '5', '1000']], $this->owner);
        $this->receiveGoods($done, [['purchase_order_line_id' => $done->lines()->sole()->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '5']], $this->owner);

        $po = $this->build([$hq->id])['purchases'];
        $this->assertSame(2, $po['ordered']['count']);
        $this->assertSame(1, $po['to_receive']['count']);                                       // only the open order
        $this->assertSame($open->total, $po['to_receive']['total']);
        $this->assertSame(1, $po['received']['count']);
        $this->assertSame([$open->id], $po['pending_orders']->pluck('id')->all());
    }

    public function test_periods_follow_the_company_timezone_at_day_boundaries(): void
    {
        $this->stock($this->company, $this->owner, $this->soap, '20', '1000');
        // 23:30 in Dar es Salaam (20:30 UTC) "yesterday", then 00:10 "today" (relative dates: inside the test subscription)
        $midnight = CarbonImmutable::now('Africa/Dar_es_Salaam')->addDay()->startOfDay();
        [$yesterday, $today] = [$midnight->subDay()->toDateString(), $midnight->toDateString()];
        Carbon::setTestNow($midnight->subMinutes(30));
        $this->sellSoap('1');
        Carbon::setTestNow($midnight->addMinutes(10));
        $this->sellSoap('2');
        Carbon::setTestNow($midnight->addHours(9));

        $hq = [$this->headOffice($this->company)->id];
        $this->assertSame('5000.00', $this->build($hq, 'today')['sales']['gross_sales']);
        $this->assertSame('2500.00', $this->build($hq, 'yesterday')['sales']['gross_sales']);
        $week = $this->build($hq, 'last_7_days')['sales'];
        $this->assertSame('7500.00', $week['gross_sales']);
        $this->assertCount(7, $week['series']);
        $this->assertSame([$yesterday => '2500.00', $today => '5000.00'], collect($week['series'])->slice(-2)->pluck('total', 'date')->all());

        Livewire::test(Dashboard::class)->set('period', 'custom')->set('from', $yesterday)->set('to', $yesterday)->assertSee('2,500.00')
            ->set('from', $today)->set('to', $midnight->subDays(20)->toDateString())->assertHasErrors('range')
            ->set('from', $midnight->subYears(2)->toDateString())->set('to', $today)->assertHasErrors('range');              // over a year
        Carbon::setTestNow();
    }

    public function test_other_companies_and_other_branches_never_leak(): void
    {
        $this->stock($this->company, $this->owner, $this->soap, '10', '1000');
        $this->sellSoap('1');                                                                    // HQ: 2,500

        $mbezi = $this->createBranch($this->company, ['name' => 'Mbezi']);
        $order = $this->approvedOrder($this->company, $mbezi, $this->makeSupplier($this->company, 'S2'), [[$this->soap, $this->baseUnitOf($this->soap), '10', '1000']], $this->owner);
        $this->receiveGoods($order, [['purchase_order_line_id' => $order->lines()->sole()->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '10']], $this->owner, $this->location($mbezi, LocationType::SalesFloor));
        $this->sellSoap('6', $mbezi);                                                            // Mbezi: 15,000

        // another tenant with a bigger sale
        app(TenantContext::class)->clear();
        $other = $this->createCompany();
        $otherOwner = $this->createOwner($other);
        $this->actingAsTenant($otherOwner, $other);
        $tea = $this->makeProduct($other, $otherOwner, ['name' => 'OTHER TEA', 'selling_price' => '99000']);
        $this->stock($other, $otherOwner, $tea, '5', '100');
        app(CheckoutService::class)->checkout($other, $this->headOffice($other), $this->device($this->headOffice($other)), $otherOwner, (string) Str::uuid(),
            [['product_id' => $tea->id, 'product_unit_id' => $this->baseUnitOf($tea)->id, 'quantity' => '1']], [['payment_method_id' => $this->method($other)->id, 'amount' => '99000']]);

        // owner: header branch (HQ, chosen in the branch switcher) only, then all branches
        session()->put(TenantResolver::SESSION_BRANCH, $this->headOffice($this->company)->id);
        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(Dashboard::class)->assertSee('2,500.00')->assertDontSee('15,000.00')->assertDontSee('OTHER TEA')->assertDontSee('99,000')
            ->set('scope', 'all')->assertSee('17,500.00')->assertSee('All my branches (2)')->assertDontSee('99,000');

        // branch manager of HQ only: "all" is tampered -> back to their branch; no financial figures
        $manager = $this->addMember($this->company, SystemRole::BranchManager, [$this->headOffice($this->company)]);
        $this->actingAsTenant($manager, $this->company);
        $this->assertSame($this->headOffice($this->company)->id, app(TenantContext::class)->branchId());
        Livewire::test(Dashboard::class, ['scope' => 'all'])->assertSet('scope', 'branch')
            ->assertSee('2,500.00')->assertDontSee('15,000.00')->assertDontSee('Gross profit')->assertDontSee('Gross margin')
            ->assertSeeHtml('data-sales-chart')->assertSeeHtml('data-inventory')->assertSeeHtml('data-purchases');

        // unknown period from the URL falls back
        Livewire::test(Dashboard::class, ['period' => 'forever'])->assertSet('period', 'today');
    }

    public function test_dashboard_route_permissions_and_page_rendering(): void
    {
        $this->get(route('company.dashboard'))->assertOk()
            ->assertSee('data-company-overview', false)->assertSee('data-dashboard-skeleton', false)   // lazy: skeleton first
            ->assertDontSee('future release');

        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $this->actingAsTenant($cashier, $this->company);
        $this->get(route('company.dashboard'))->assertForbidden();

        // empty company: helpful empty states, responsive grid classes, Swahili
        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(Dashboard::class)->assertSee('No sales in this period.')->assertSee(route('pos'))
            ->assertSee('grid-cols-2', false)->assertSee('lg:grid-cols-4', false);
        app()->setLocale('sw');
        Livewire::test(Dashboard::class)->assertSee(__('Total sales'))->assertSee(__('Not available'));
        $this->assertNotSame('Total sales', __('Total sales'));
        $this->assertNotSame('Not available', __('Not available'));
    }

    public function test_query_count_is_bounded_regardless_of_data_volume(): void
    {
        $this->stock($this->company, $this->owner, $this->soap, '200', '1000');
        $count = function () {
            $this->actingAsTenant($this->owner, $this->company);
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(Dashboard::class)->set('period', 'last_7_days');
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $this->sellSoap('1');
        $few = $count();
        for ($i = 0; $i < 12; $i++) {
            $this->makeProduct($this->company, $this->owner, ['name' => 'P'.$i]);
            $this->sellSoap('1');
        }
        $many = $count();
        $this->assertSame($few, $many, 'No N+1: the same number of queries for 1 or 13 sales.');
        $this->assertLessThan(80, $many);
    }
}
