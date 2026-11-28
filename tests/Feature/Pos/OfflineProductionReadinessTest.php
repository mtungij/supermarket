<?php

namespace Tests\Feature\Pos;

use App\Enums\LocationType;
use App\Enums\SystemRole;
use App\Livewire\Company\PosDeviceManager;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\InventoryCost;
use App\Models\PosDevice;
use App\Models\PosOfflineSubmission;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Inventory\OpeningStockService;
use App\Services\Pos\Offline\OfflineCatalogue;
use App\Services\Pos\Offline\OfflineReviewService;
use App\Services\Pos\SaleReturnService;
use App\Services\Pos\SalesReport;
use App\Support\Decimal;
use App\Support\Tenancy\TenantResolver;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesOfflineSales;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Phase 5: production-readiness regressions (transport hardening, switch, reconciliation, COGS policy). */
class OfflineProductionReadinessTest extends TestCase
{
    use CreatesInventory, CreatesOfflineSales, CreatesPos, CreatesTenants, RefreshDatabase;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    private PosDevice $till;

    private string $secret;

    private Product $soap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->owner = $this->createOwner($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        $this->soap = $this->makeProduct($this->company, $this->owner, ['name' => 'FAMILY SOAP', 'selling_price' => '2500']);
        $this->packaging($this->soap, 'ctn', '24');
        $this->stock($this->company, $this->owner, $this->soap, '50', '1000');
        $this->till = $this->device($this->headOffice($this->company));
        $this->secret = $this->provisionOffline($this->till, $this->owner);
    }

    public function test_cross_site_requests_and_replays_are_refused(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $body = ['sales' => [['sale' => $sale]]];

        // a page on another site cannot use the session cookie + a stolen signature
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales', $body, headers: ['HTTP_SEC_FETCH_SITE' => 'cross-site'])
            ->assertForbidden()->assertJsonPath('code', 'cross_origin');
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales', $body, headers: ['HTTP_ORIGIN' => 'https://evil.example'])
            ->assertForbidden()->assertJsonPath('code', 'cross_origin');
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(0, Sale::forCompany($this->company)->count());

        // same-origin with its own nonce: accepted once; the identical captured request is refused
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales', $body, headers: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => rtrim((string) config('app.url'), '/')], nonce: 'captured-nonce-000001')
            ->assertOk()->assertJsonPath('results.0.status', 'synced');
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales', $body, nonce: 'captured-nonce-000001')
            ->assertStatus(409)->assertJsonPath('code', 'replayed');
        // without a nonce: refused
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/access', nonce: 'short')->assertStatus(401)->assertJsonPath('code', 'signature_missing');
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(1, Sale::forCompany($this->company)->count());
    }

    public function test_switching_offline_off_stops_new_use_but_never_blocks_syncing_sales_already_on_tills(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '2']], '5000');
        config(['pos.offline.enabled' => false]);

        $this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])
            ->postJson(route('pos.offline.provision'), ['device' => $this->till->uuid])->assertForbidden()->assertJsonPath('code', 'offline_off');
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/session', '{}')->assertForbidden()->assertJsonPath('code', 'offline_off');
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/catalogue')->assertForbidden()->assertJsonPath('code', 'offline_off');
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/pin', ['password' => 'password'])->assertForbidden()->assertJsonPath('code', 'offline_off');
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/access')->assertOk()
            ->assertJsonPath('offline_enabled', false)->assertJsonPath('credentials', [])->assertJsonPath('grants', []);
        // the sale made before the switch-off still reaches the books
        $this->assertSame('synced', $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0.status'));

        // pilot allowlist: only the listed company may use it
        config(['pos.offline.enabled' => true, 'pos.offline.companies' => [(string) Str::uuid()]]);
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/catalogue')->assertForbidden();
        config(['pos.offline.companies' => [$this->company->uuid]]);
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/catalogue')->assertOk();
        // production default: off unless POS_OFFLINE_ENABLED=true
        $this->assertStringContainsString("env('APP_ENV', 'production') !== 'production'", file_get_contents(config_path('pos.php')));
    }

    public function test_tills_report_what_waits_on_them_and_managers_see_it(): void
    {
        $oldest = now()->subDays(2)->toIso8601String();
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/access?pending=3&value=7500.00&review=1&oldest='.urlencode($oldest))->assertOk();
        $d = $this->till->fresh();
        $this->assertSame([3, '7500.00', 1], [$d->offline_pending_count, $d->offline_pending_value, $d->offline_review_count]);
        $this->assertNotNull($d->offline_reported_at);
        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(PosDeviceManager::class)->assertSee('3 offline sales waiting on this till (7,500.00), 1 for review')->assertSee('older than a day: check this till');
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/access?pending=-1')->assertStatus(422);
    }

    public function test_cogs_policy_offline_sales_are_costed_at_the_average_cost_when_posted(): void
    {
        // sold offline while the average cost was 1,000 ...
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '10']], '25000');
        // ... then 50 more arrive at 2,000 before the till reconnects: average becomes 1,500
        $this->actingAsTenant($this->owner, $this->company);
        $this->stock($this->company, $this->owner, $this->soap, '50', '2000');
        $this->assertSame('synced', $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0.status'));

        $this->actingAsTenant($this->owner, $this->company);
        $posted = Sale::forCompany($this->company)->sole();
        $this->assertSame('15000.0000', (string) $posted->cost_total);            // policy: posting-time average (10 x 1,500)
        $this->assertSame(0, Decimal::cmp('-15000', (string) StockMovement::forCompany($this->company)->where('type', 'sale')->sum('total_cost')));
        $report = app(SalesReport::class)->build($this->company->id, [$this->headOffice($this->company)->id], now()->subDay(), now()->addDay())['summary'];
        $this->assertSame(['15000.00', 1], [$report['cogs'], $report['offline_posted']]);
        $this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])
            ->get(route('sales.reports'))->assertOk()->assertSee('were made offline and recorded later');
    }

    public function test_refunds_of_synced_offline_sales_follow_the_normal_permissions(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '3']], '7500');
        $this->syncSales($this->owner, $this->till, $this->secret, [$sale]);
        $this->actingAsTenant($this->owner, $this->company);
        $posted = Sale::forCompany($this->company)->sole();
        $cash = $this->method($this->company)->id;

        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $this->actingAsTenant($cashier, $this->company);
        $this->assertThrows(fn () => app(SaleReturnService::class)->process($posted, $cashier, (string) Str::uuid(), 'x', $cash,
            [['sale_item_id' => $posted->items()->sole()->id, 'quantity' => '1', 'disposition' => 'restock']]), AuthorizationException::class);

        $this->actingAsTenant($this->owner, $this->company);
        $key = (string) Str::uuid();
        $return = app(SaleReturnService::class)->process($posted, $this->owner, $key, 'Damaged', $cash, [['sale_item_id' => $posted->items()->sole()->id, 'quantity' => '1', 'disposition' => 'restock']]);
        app(SaleReturnService::class)->process($posted, $this->owner, $key, 'Damaged', $cash, [['sale_item_id' => $posted->items()->sole()->id, 'quantity' => '1', 'disposition' => 'restock']]);
        $this->assertSame(['2500.00', 1], [$return->refund_total, SaleReturn::forCompany($this->company)->count()]);
    }

    public function test_two_tills_sell_the_last_stock_offline_one_posts_the_other_goes_to_review(): void
    {
        $till2 = $this->device($this->headOffice($this->company), 'Till 2');
        $secret2 = $this->provisionOffline($till2, $this->owner);
        $asha = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        // both tills saw 50 on the shelf; each sells 2 cartons (48) offline
        $a = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Carton', '1'], ['FAMILY SOAP', 'Piece', '20']], '200000');
        $b = $this->offlineSale($till2, $asha, [['FAMILY SOAP', 'Carton', '1'], ['FAMILY SOAP', 'Piece', '20']], '200000');
        // Asha is deactivated during the outage, after her sale
        $this->travel(2)->minutes();
        CompanyUser::query()->where('company_id', $this->company->id)->where('user_id', $asha->id)->update(['is_active' => false, 'deactivated_at' => now()]);

        // both reconnect: A first
        $ra = $this->syncSales($this->owner, $this->till, $this->secret, [$a])->json('results.0');
        $rb = $this->syncSales($this->owner, $till2, $secret2, [$b])->json('results.0');
        $this->assertSame('synced', $ra['status']);
        $this->assertSame(['needs_review', 'insufficient_stock'], [$rb['status'], $rb['reasons'][0]['code']]);   // deactivation came after the sale: not a reason

        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame('6.0000', (string) StockBalance::forCompany($this->company)->where('product_id', $this->soap->id)->sum('quantity'));   // 50 - 44, never negative
        $sub = PosOfflineSubmission::forCompany($this->company)->where('client_uuid', $b['client_uuid'])->sole();
        $this->assertSame($b, $sub->payload);                                                     // Asha's original sale intact
        $closed = app(OfflineReviewService::class)->close($sub, $this->owner, 'cash_retained', 'Shelf was empty; cash in the safe', $sub->total);
        $this->assertSame(['received', 'needs_review', 'closed_cash_retained'], $closed->events()->pluck('event')->all());
    }

    public function test_full_ledger_reconciles_after_opening_stock_purchases_online_and_offline_sales_and_refunds(): void
    {
        $this->actingAsTenant($this->owner, $this->company);                       // context is lost after HTTP calls in setUp
        $hq = $this->headOffice($this->company);
        $floor = $this->location($hq, LocationType::SalesFloor);
        $tea = $this->makeProduct($this->company, $this->owner, ['name' => 'TEA', 'selling_price' => '1500']);
        // opening stock (new product) + additional stock in (existing product)
        $doc = app(OpeningStockService::class)->saveDraft($this->company, null, ['branch_id' => $hq->id, 'location_id' => $floor->id, 'opening_date' => today()->toDateString()], [
            ['product_id' => $tea->id, 'product_unit_id' => $this->baseUnitOf($tea)->id, 'quantity' => '40', 'unit_cost' => '800'],
            ['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '10', 'unit_cost' => '1300'],
        ], $this->owner);
        app(OpeningStockService::class)->post($doc, $this->owner);
        // purchase + GRN
        $this->stock($this->company, $this->owner, $tea, '20', '900');
        // online sale
        $this->actingAsTenant($this->owner, $this->company);
        $this->sell($this->company, $this->owner, $this->till, [['product_id' => $tea->id, 'product_unit_id' => $this->baseUnitOf($tea)->id, 'quantity' => '5']],
            [['payment_method_id' => $this->method($this->company)->id, 'amount' => '10000']]);
        // three offline sales; one retried twice; one more than stock (review, then closed)
        $o1 = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '4'], ['TEA', 'Piece', '3']], '20000', ['discounts' => ['200']]);
        $o2 = $this->offlineSale($this->till, $this->owner, [['TEA', 'Piece', '10']], '15000');
        $o3 = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Carton', '5']], '300000');
        $this->syncSales($this->owner, $this->till, $this->secret, [$o1, $o2, $o3]);
        $this->syncSales($this->owner, $this->till, $this->secret, [$o1, $o2]);
        $this->actingAsTenant($this->owner, $this->company);
        app(OfflineReviewService::class)->close(PosOfflineSubmission::forCompany($this->company)->where('client_uuid', $o3['client_uuid'])->sole(), $this->owner, 'refunded', 'Goods returned, money back', $o3['totals']['total']);
        // refund part of an offline sale online
        $posted1 = Sale::forCompany($this->company)->where('client_uuid', $o1['client_uuid'])->sole();
        app(SaleReturnService::class)->process($posted1, $this->owner, (string) Str::uuid(), 'Wrong item', $this->method($this->company)->id,
            [['sale_item_id' => $posted1->items()->where('product_id', $tea->id)->sole()->id, 'quantity' => '1', 'disposition' => 'restock']]);

        // 1. every stock balance equals the sum of its immutable movements
        $moves = StockMovement::forCompany($this->company)->groupBy('location_id', 'product_id')->selectRaw('location_id, product_id, sum(quantity) q')->get()
            ->mapWithKeys(fn ($r) => [$r->location_id.'-'.$r->product_id => Decimal::round((string) $r->q, 4)]);
        $balances = StockBalance::forCompany($this->company)->groupBy('location_id', 'product_id')->selectRaw('location_id, product_id, sum(quantity) q')->get()
            ->mapWithKeys(fn ($r) => [$r->location_id.'-'.$r->product_id => Decimal::round((string) $r->q, 4)]);
        $this->assertEquals($moves->sort()->all(), $balances->sort()->all());
        // 2. branch average-cost quantities equal the branch balances
        foreach ([$this->soap, $tea] as $p) {
            $this->assertSame(0, Decimal::cmp((string) InventoryCost::forCompany($this->company)->where('product_id', $p->id)->sum('quantity'),
                (string) StockBalance::forCompany($this->company)->where('product_id', $p->id)->sum('quantity')), $p->name);
        }
        // 3. exactly one sale and one payment per posted sale; payments = totals; the closed sale is not a sale
        $sales = Sale::forCompany($this->company)->get();
        $this->assertSame(3, $sales->count());                                                // 1 online + 2 offline
        $this->assertSame($sales->count(), SalePayment::forCompany($this->company)->distinct('sale_id')->count('sale_id'));
        $this->assertSame(0, Decimal::cmp((string) $sales->sum('total'), (string) SalePayment::forCompany($this->company)->sum('amount')));
        $this->assertSame([$o1['totals']['total'], $o2['totals']['total']], [$posted1->total, Sale::forCompany($this->company)->where('client_uuid', $o2['client_uuid'])->sole()->total]);
        // 4. one sale movement per allocation (nothing posted twice), COGS = movements
        $this->assertSame(DB::table('sale_item_allocations')->where('company_id', $this->company->id)->count(), StockMovement::forCompany($this->company)->where('type', 'sale')->count());
        $this->assertSame(0, Decimal::cmp((string) $sales->sum('cost_total'), Decimal::neg((string) StockMovement::forCompany($this->company)->where('type', 'sale')->sum('total_cost'))));
        // 5. the sales report agrees with the ledger
        $s = app(SalesReport::class)->build($this->company->id, [$hq->id], now()->subDay(), now()->addDay())['summary'];
        $this->assertSame(Decimal::round((string) $sales->sum('total'), 2), $s['gross_sales']);
        $this->assertSame(Decimal::round(Decimal::sub((string) $sales->sum('cost_total'), (string) SaleReturn::forCompany($this->company)->sum('cost_total')), 2), $s['cogs']);
        $this->assertSame(2, $s['offline_posted']);
        // 6. movement types are all there: opening, additional stock in, receipt, sale, return
        $this->assertEqualsCanonicalizing(['goods_receipt', 'opening_stock', 'stock_in', 'sale', 'sale_return'],
            StockMovement::forCompany($this->company)->distinct()->pluck('type')->map->value->all());
    }

    public function test_catalogue_is_served_in_bounded_pages_that_add_up_to_the_whole_snapshot(): void
    {
        $this->actingAsTenant($this->owner, $this->company);
        for ($i = 1; $i <= 7; $i++) {
            $p = $this->makeProduct($this->company, $this->owner, ['name' => "ITEM {$i}", 'selling_price' => (string) (1000 + $i)]);
            if ($i % 2) {
                $this->packaging($p, 'ctn', '12');
            }
        }
        $catalogue = app(OfflineCatalogue::class);
        $whole = $catalogue->build($this->company, $this->headOffice($this->company), $this->till);

        // pages of 3: same products, units, prices and barcodes, in id order, priced at one instant
        $first = $catalogue->page($this->company, $this->headOffice($this->company), $this->till, 0, now(), 3);
        $all = $first['products'];
        $codes = $first['barcodes'];
        $pages = 1;
        for ($next = $first['next']; $next !== null; $pages++) {
            $p = $catalogue->page($this->company, $this->headOffice($this->company), $this->till, $next, CarbonImmutable::parse($first['at']), 3);
            array_push($all, ...$p['products']);
            array_push($codes, ...$p['barcodes']);
            $this->assertArrayNotHasKey('settings', $p);
            $next = $p['next'];
        }
        $this->assertSame(3, $pages);                                                  // 8 products / 3
        $this->assertSame($whole['products'], $all);
        $this->assertSame($whole['barcodes'], $codes);
        $this->assertSame(8, $first['total']);

        // over HTTP: page 1, then a cursor page; an "unchanged" check builds nothing
        $r1 = $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/catalogue')->assertOk();
        $this->assertNull($r1->json('next'));                                           // 8 < page size
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/catalogue?since='.$r1->json('version'))->assertOk()->assertJsonPath('unchanged', true);
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/catalogue?after=1&at='.urlencode(now()->toIso8601String()))->assertOk()->assertJsonMissingPath('settings');
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/catalogue?after=1&at='.urlencode(now()->subHours(3)->toIso8601String()))->assertStatus(422);
        // a sale changes only the STOCK version: the till refreshes stock hints, not the whole catalogue
        $this->actingAsTenant($this->owner, $this->company);
        $stockBefore = $r1->json('stock_version');
        $this->sell($this->company, $this->owner, $this->till, [['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '1']],
            [['payment_method_id' => $this->method($this->company)->id, 'amount' => '2500']]);
        $after = $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/catalogue?since='.$r1->json('version'))->assertOk()->assertJsonPath('unchanged', true);
        $this->assertNotSame($stockBefore, $after->json('stock_version'));
        $stock = $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/stock')->assertOk();
        $this->assertContains([$this->soap->id, '49'], $stock->json('stock'));
        $this->assertNull($stock->json('next'));
    }
}
