<?php

namespace Tests\Feature\Pos;

use App\Enums\SystemRole;
use App\Enums\TaxClass;
use App\Exceptions\BusinessRuleException;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\PosDevice;
use App\Models\PosOfflineSubmission;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Catalogue\PriceService;
use App\Services\Pos\CheckoutService;
use App\Services\Pos\Offline\OfflineCatalogue;
use App\Services\Pos\Offline\OfflineDeviceService;
use App\Services\Pos\Offline\OfflineReviewService;
use App\Services\Pos\Offline\OfflineSyncService;
use App\Services\PosDeviceService;
use App\Support\Decimal;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesOfflineSales;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class OfflineSyncTest extends TestCase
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

    private function moves(): int
    {
        return StockMovement::forCompany($this->company)->count();
    }

    private function subFor(array $sale): PosOfflineSubmission
    {
        return PosOfflineSubmission::forCompany($this->company)->where('client_uuid', $sale['client_uuid'])->sole();
    }

    public function test_first_sync_posts_through_checkout_with_the_charged_amounts_stock_cogs_and_audit(): void
    {
        $soldAt = now()->addMinute();
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '3'], ['FAMILY SOAP', 'Carton', '1']], '70000',
            ['discounts' => ['500'], 'created_at' => $soldAt->toIso8601String()]);
        $this->travel(20)->minutes();                                         // the connection comes back later

        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->assertOk()->json('results.0');
        $this->assertSame(['synced', $sale['client_uuid'], $sale['local_ref']], [$r['status'], $r['client_uuid'], $r['local_ref']]);
        $this->actingAsTenant($this->owner, $this->company);
        $posted = Sale::forCompany($this->company)->sole();
        $this->assertSame([$posted->id, $posted->sale_number, $posted->uuid], [$r['sale']['id'], $r['sale']['sale_number'], $r['sale']['uuid']]);
        $this->assertNotEmpty($r['sale']['recorded_at']);
        $this->assertStringContainsString('/receipt', $r['sale']['receipt_url']);

        // amounts exactly as charged, at the till's time, with its reference and cashier/register
        $this->assertSame([$sale['totals']['total'], $sale['totals']['tax'], $sale['totals']['discount'], $sale['payment']['change'], $sale['payment']['tendered']],
            [$posted->total, $posted->tax_total, $posted->discount_total, $posted->change_total, $posted->tendered_total]);
        $this->assertEqualsWithDelta($soldAt->timestamp, $posted->sold_at->timestamp, 2);                // the till's time, not the upload time
        $this->assertGreaterThan($posted->sold_at, $posted->created_at);
        $this->assertSame([$sale['local_ref'], $this->owner->id, $this->till->id], [$posted->offline_local_ref, $posted->cashier_id, $posted->pos_device_id]);

        // stock: 3 + 24 pieces out of the sales floor, COGS at WAC 1,000
        $this->assertSame(0, Decimal::cmp('-27', (string) StockMovement::forCompany($this->company)->where('type', 'sale')->sum('quantity')));
        $this->assertSame('27000.0000', (string) $posted->cost_total);
        $this->assertSame(1, SalePayment::forCompany($this->company)->count());
        $this->assertSame($sale['totals']['total'], (string) SalePayment::forCompany($this->company)->sole()->amount);

        $sub = $this->subFor($sale);
        $this->assertSame([PosOfflineSubmission::SYNCED, $posted->id, 1], [$sub->status, $sub->sale_id, $sub->attempts]);
        $this->assertSame(['received', 'synced'], $sub->events()->pluck('event')->all());
        $this->assertSame(hash('sha256', json_encode($sale, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $sub->payload_hash);
        $this->assertTrue($sub->payloadIntact());                                                    // stored byte-for-byte
        $this->assertSame($sale, $sub->payload);
    }

    public function test_retries_timeouts_and_parallel_tabs_never_post_twice(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '2']], '5000');
        $first = $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0');
        $moves = $this->moves();

        // the response was lost (timeout after commit): the till sends the same sale again, twice, in one batch
        $again = $this->syncSales($this->owner, $this->till, $this->secret, [$sale, $sale])->assertOk()->json('results');
        $this->assertSame(['synced', 'synced'], array_column($again, 'status'));
        $this->assertSame([$first['sale']['sale_number'], $first['sale']['sale_number']], array_column(array_column($again, 'sale'), 'sale_number'));
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(1, Sale::forCompany($this->company)->count());
        $this->assertSame(1, SalePayment::forCompany($this->company)->count());
        $this->assertSame($moves, $this->moves());
        $this->assertSame(1, $this->subFor($sale)->attempts);

        // the status endpoint gives the same acknowledgement
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales/status', ['client_uuids' => [$sale['client_uuid']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced')->assertJsonPath('results.0.sale.sale_number', $first['sale']['sale_number']);
    }

    public function test_a_reused_uuid_with_different_content_is_refused_and_the_original_kept(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '2']], '5000');
        $this->syncSales($this->owner, $this->till, $this->secret, [$sale]);
        $forged = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $forged['client_uuid'] = $sale['client_uuid'];

        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$forged])->json('results.0');
        $this->assertSame(['rejected', 'uuid_reused'], [$r['status'], $r['reasons'][0]['code']]);
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame('5000.00', Sale::forCompany($this->company)->sole()->total);
        $this->assertSame($sale['totals']['total'], $this->subFor($sale)->payload['totals']['total']);

        // an online sale's uuid cannot be taken over either
        $online = $this->sell($this->company, $this->owner, $this->till, [['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '1']],
            [['payment_method_id' => $this->method($this->company)->id, 'amount' => '2500']]);
        $other = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $other['client_uuid'] = $online->client_uuid;
        $this->assertSame('uuid_reused', $this->syncSales($this->owner, $this->till, $this->secret, [$other])->json('results.0.reasons.0.code'));
    }

    public function test_registers_cashiers_tenants_and_branches_cannot_be_mixed(): void
    {
        $asha = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $till2 = $this->device($this->headOffice($this->company), 'Till 2');
        $secret2 = $this->provisionOffline($till2, $this->owner);
        $ashaSale = $this->offlineSale($this->till, $asha, [['FAMILY SOAP', 'Piece', '1']], '2500');

        // Till 2 cannot hand in Till 1's sale
        $this->assertSame('wrong_register', $this->syncSales($asha, $till2, $secret2, [$ashaSale])->json('results.0.reasons.0.code'));
        // another cashier signed in on Till 1 may upload it; the sale stays Asha's
        $this->assertSame('synced', $this->syncSales($this->owner, $this->till, $this->secret, [$ashaSale])->json('results.0.status'));
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame($asha->id, Sale::forCompany($this->company)->sole()->cashier_id);

        $mk = fn () => $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $cases = [
            'wrong_tenant' => fn ($s) => array_merge($s, ['company_uuid' => (string) Str::uuid()]),
            'wrong_tenant ' => fn ($s) => array_merge($s, ['branch_uuid' => $this->createBranch($this->company, ['name' => 'Mbezi '.uniqid()])->uuid]),
            'grant_unknown' => fn ($s) => array_merge($s, ['cashier_id' => $asha->id, 'cashier_name' => $asha->name]),
            'grant_unknown ' => fn ($s) => array_merge($s, ['grant_uuid' => $this->grantFor($till2, $this->owner)->uuid]),
        ];
        foreach ($cases as $code => $tamper) {
            $r = $this->syncSales($this->owner, $this->till, $this->secret, [$tamper($mk())])->json('results.0');
            $this->assertSame(['rejected', trim($code)], [$r['status'], $r['reasons'][0]['code']], $code);
        }

        // a member of another company cannot use this register at all
        app(TenantContext::class)->clear();
        $other = $this->createCompany();
        $stranger = $this->createOwner($other);
        $this->actingAs($stranger)->withSession([TenantResolver::SESSION_COMPANY => $other->id]);
        $sig = hash_hmac('sha256', OfflineDeviceService::canonical('POST', '/pos/offline/sales', (string) time(), '{"sales":[]}', 'stranger-nonce-0001'), base64_decode(strtr($this->secret, '-_', '+/')));
        $this->call('POST', '/pos/offline/sales', [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_POS_DEVICE' => $this->till->uuid,
            'HTTP_X_POS_TIMESTAMP' => (string) time(), 'HTTP_X_POS_SIGNATURE' => $sig, 'HTTP_X_POS_NONCE' => 'stranger-nonce-0001'], '{"sales":[]}')->assertForbidden()->assertJsonPath('code', 'device_unknown');
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(1, Sale::forCompany($this->company)->count());
    }

    public function test_tampered_or_altered_records_are_never_posted(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '2']], '5000');
        $sale['totals']['total'] = '4000.00';
        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0');
        $this->assertSame(['rejected', 'tampered'], [$r['status'], $r['reasons'][0]['code']]);
        $this->assertSame(PosOfflineSubmission::REJECTED, $this->subFor($sale)->status);            // kept for reconciliation

        // consistent figures but the till's checksum does not match: a manager must look
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $r = $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales', ['sales' => [['sale' => $sale, 'checksum' => str_repeat('a', 64)]]])->json('results.0');
        $this->assertSame(['needs_review', 'checksum_mismatch'], [$r['status'], $r['reasons'][0]['code']]);
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(0, Sale::forCompany($this->company)->count());
    }

    public function test_insufficient_stock_goes_to_review_and_posts_after_stock_is_received(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Carton', '3']], '200000');   // 72 > 50 on the floor
        $moves = $this->moves();
        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0');
        $this->assertSame(['needs_review', 'insufficient_stock'], [$r['status'], $r['reasons'][0]['code']]);
        $this->assertStringContainsString('Not enough FAMILY SOAP', $r['reasons'][0]['message']);
        $this->assertSame($moves, $this->moves());
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(0, Sale::forCompany($this->company)->count());

        // the till asking again changes nothing until a manager acts
        $this->assertSame('needs_review', $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0.status'));
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(0, Sale::forCompany($this->company)->count());

        // posting "as charged" never bypasses stock
        $sub = app(OfflineReviewService::class)->postAsCharged($this->subFor($sale), $this->owner, 'Customer paid; check stock');
        $this->assertSame(PosOfflineSubmission::NEEDS_REVIEW, $sub->status);
        $this->assertSame(0, Sale::forCompany($this->company)->count());

        $this->stock($this->company, $this->owner, $this->soap, '30', '1000');
        $this->actingAsTenant($this->owner, $this->company);
        $sub = app(OfflineReviewService::class)->retry($this->subFor($sale), $this->owner);
        $this->assertSame(PosOfflineSubmission::SYNCED, $sub->status);
        $this->assertSame($sale['totals']['total'], Sale::forCompany($this->company)->sole()->total);
        $this->assertContains('retried_posted', $sub->events()->pluck('event')->all());
        $this->assertSame('synced', $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales/status', ['client_uuids' => [$sale['client_uuid']]])->json('results.0.status'));
    }

    public function test_prices_are_judged_at_the_sale_time_and_real_conflicts_need_a_manager_with_price_rights(): void
    {
        $prices = app(PriceService::class);
        $base = $this->baseUnitOf($this->soap);

        // a recorded price history (the first price lives only on the product: see docs §7 limitations)
        $this->actingAsTenant($this->owner, $this->company);
        $prices->setPrice($this->soap, $base, '2500', null, $this->owner);
        $this->travel(1)->minutes();

        // price rises AFTER the sale: the sale was right, it syncs at the old price
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '2']], '5000');
        $this->travel(10)->minutes();
        $this->actingAsTenant($this->owner, $this->company);
        $prices->setPrice($this->soap, $base, '2700', null, $this->owner);
        $res = $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0');
        $this->assertSame('synced', $res['status'], json_encode($res['reasons']));

        // the till had an old snapshot: charged 2,500 when the price was already 2,700
        $this->actingAsTenant($this->owner, $this->company);
        $snapshot = app(OfflineCatalogue::class)->build($this->company, $this->headOffice($this->company), $this->till);
        data_set($snapshot, 'products.0.units.0.price', '2500.00');
        $stale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '2']], '5000', ['snapshot' => $snapshot]);
        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$stale])->json('results.0');
        $this->assertSame(['needs_review', 'price_changed'], [$r['status'], $r['reasons'][0]['code']]);
        $this->assertSame(['line' => 0, 'charged' => '2500.00', 'server' => '2700.00'], $r['reasons'][0]['details']);

        // a supervisor (sales.void, no price rights) cannot approve a price difference
        $super = $this->addMember($this->company, SystemRole::Supervisor, [$this->headOffice($this->company)]);
        $this->actingAsTenant($super, $this->company);
        $this->assertThrows(fn () => app(OfflineReviewService::class)->postAsCharged($this->subFor($stale), $super, 'Old price on till'), AuthorizationException::class);
        // a cashier cannot touch the review queue
        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $this->actingAsTenant($cashier, $this->company);
        $this->assertThrows(fn () => app(OfflineReviewService::class)->retry($this->subFor($stale), $cashier), AuthorizationException::class);

        $this->actingAsTenant($this->owner, $this->company);
        $sub = app(OfflineReviewService::class)->postAsCharged($this->subFor($stale), $this->owner, 'Till had the old price list; honour it');
        $this->assertSame([PosOfflineSubmission::SYNCED, 'posted_as_charged', $this->owner->id], [$sub->status, $sub->resolution, $sub->resolved_by]);
        $posted = Sale::forCompany($this->company)->findOrFail($sub->sale_id);
        $this->assertSame(['5000.00', 'offline_charged', '2500.00'], [$posted->total, $posted->items()->sole()->price_source, $posted->items()->sole()->unit_price]);
        $this->assertSame(['received', 'needs_review', 'posted_as_charged'], $sub->events()->pluck('event')->all());
        $this->assertSame('Till had the old price list; honour it', $sub->events()->reorder('id', 'desc')->first()->notes);
    }

    public function test_discount_and_tax_conflicts(): void
    {
        $this->company->forceFill(['vat_enabled' => true])->save();      // a tax-class change only matters while VAT is on
        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $sale = $this->offlineSale($this->till, $cashier, [['FAMILY SOAP', 'Piece', '2']], '5000', ['discounts' => ['100']]);
        $this->assertSame('discount_not_permitted', $this->syncSales($cashier, $this->till, $this->secret, [$sale])->json('results.0.reasons.0.code'));

        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $this->soap->forceFill(['tax_class' => TaxClass::Exempt])->save();
        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0');
        $this->assertSame(['needs_review', 'tax_changed'], [$r['status'], $r['reasons'][0]['code']]);
    }

    public function test_expired_grants_revoked_registers_and_deactivated_cashiers(): void
    {
        $asha = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $grant = $this->grantFor($this->till, $asha);

        // inside the grant: fine; 13 h later: expired
        $ok = $this->offlineSale($this->till, $asha, [['FAMILY SOAP', 'Piece', '1']], '2500', ['grant' => $grant]);
        $late = $this->offlineSale($this->till, $asha, [['FAMILY SOAP', 'Piece', '1']], '2500', ['grant' => $grant, 'created_at' => now()->addHours(13)->toIso8601String()]);
        $this->travel(14)->hours();
        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$ok, $late])->json('results');
        $this->assertSame(['synced', 'needs_review'], array_column($r, 'status'));
        $this->assertSame('grant_expired', $r[1]['reasons'][0]['code']);
        $this->travelBack();

        // offline turned off: sales made BEFORE still sync (the key keeps working for sync only), later ones are flagged
        $before = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $grant2 = $this->grantFor($this->till, $this->owner);
        $this->actingAsTenant($this->owner, $this->company);
        $this->travel(1)->minutes();
        app(OfflineDeviceService::class)->disable($this->till->fresh(), $this->owner);
        $this->travel(1)->minutes();
        $after = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500', ['grant' => $grant2]);
        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$before, $after])->json('results');
        $this->assertSame('synced', $r[0]['status']);
        $this->assertSame('needs_review', $r[1]['status']);
        $this->assertEqualsCanonicalizing(['grant_revoked', 'device_revoked'], array_column($r[1]['reasons'], 'code'));
        // ...but a disabled register gets nothing else
        $this->signedAs($this->owner, $this->till, $this->secret, 'GET', '/pos/offline/catalogue')->assertForbidden()->assertJsonPath('code', 'device_revoked');
        $this->travelBack();

        // revoked register: same rule
        $till2 = $this->device($this->headOffice($this->company), 'Till 2');
        $secret2 = $this->provisionOffline($till2, $this->owner);
        $made = $this->offlineSale($till2, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $this->travel(1)->minutes();
        $this->actingAsTenant($this->owner, $this->company);
        app(PosDeviceService::class)->revoke($till2->fresh(), $this->owner);
        $this->assertSame('synced', $this->syncSales($this->owner, $till2, $secret2, [$made])->json('results.0.status'));

        // cashier deactivated after the sale: fine; sale made after deactivation: review
        $bob = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $this->secret = $this->provisionOffline($this->till, $this->owner);                   // till back in service
        $g = $this->grantFor($this->till, $bob);
        $s1 = $this->offlineSale($this->till, $bob, [['FAMILY SOAP', 'Piece', '1']], '2500', ['grant' => $g]);
        $s2 = $this->offlineSale($this->till, $bob, [['FAMILY SOAP', 'Piece', '1']], '2500', ['grant' => $g, 'created_at' => now()->addMinutes(2)->toIso8601String()]);
        $this->travel(1)->minutes();
        CompanyUser::query()->where('company_id', $this->company->id)->where('user_id', $bob->id)->update(['is_active' => false, 'deactivated_at' => now()]);
        $this->travel(3)->minutes();
        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$s1, $s2])->json('results');
        $this->assertSame(['synced', 'needs_review'], array_column($r, 'status'), json_encode(array_column($r, 'reasons')));
        $this->assertSame('cashier_deactivated', $r[1]['reasons'][0]['code']);
    }

    public function test_server_errors_are_retryable_and_leave_nothing_half_done(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '2']], '5000');
        $broken = \Mockery::mock(CheckoutService::class);
        $broken->shouldReceive('checkout')->andThrow(new \RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'));
        $this->app->instance(CheckoutService::class, $broken);

        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0');
        $this->assertSame(['retryable', 'server_busy'], [$r['status'], $r['reasons'][0]['code']]);
        $this->assertSame(30, $r['retry_after']);
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(0, PosOfflineSubmission::forCompany($this->company)->count());          // rolled back entirely
        $this->assertSame(0, Sale::forCompany($this->company)->count());

        $this->app->forgetInstance(CheckoutService::class);
        $this->assertSame('synced', $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->json('results.0.status'));
    }

    public function test_reconciliation_close_import_and_api_limits(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Carton', '3']], '200000');
        $this->syncSales($this->owner, $this->till, $this->secret, [$sale]);
        $this->actingAsTenant($this->owner, $this->company);
        $review = app(OfflineReviewService::class);
        $sub = $this->subFor($sale);

        $this->assertThrows(fn () => $review->close($sub, $this->owner, 'cash_retained', 'Goods never existed', '1.00'), BusinessRuleException::class);   // must type the total
        $this->assertThrows(fn () => $review->close($sub, $this->owner, 'cash_retained', 'x', $sub->total), BusinessRuleException::class);              // must explain
        $closed = $review->close($sub, $this->owner, 'cash_retained', 'Cash handed to the accountant as unposted offline cash', number_format((float) $sub->total, 2));
        $this->assertSame([PosOfflineSubmission::CLOSED, 'cash_retained'], [$closed->status, $closed->resolution]);
        $this->assertSame(0, Sale::forCompany($this->company)->count());
        $this->assertSame($sale['totals'], $closed->fresh()->payload['totals']);                 // original amounts kept, key order too
        $this->assertTrue($closed->fresh()->payloadIntact());
        $this->assertThrows(fn () => $review->retry($closed, $this->owner), BusinessRuleException::class);
        $this->assertSame('rejected', $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales/status', ['client_uuids' => [$sale['client_uuid']]])->json('results.0.status'));

        // import from an exported file: always reviewed, then posted as charged
        $exported = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $this->actingAsTenant($this->owner, $this->company);
        $r = $review->import($this->company, $this->owner, ['sales' => [['sale' => $exported, 'checksum' => null]]]);
        $this->assertSame(['needs_review', 'manual_import'], [$r[0]['status'], $r[0]['reasons'][0]['code']]);
        $this->assertSame(PosOfflineSubmission::SYNCED, $review->postAsCharged($this->subFor($exported), $this->owner, 'Imported from Till 1 export')->status);

        // API limits
        $many = array_fill(0, 26, ['sale' => $exported]);
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales', ['sales' => $many])->assertStatus(422);
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales', '{"sales":[{"sale":{"x":"'.str_repeat('a', 1_100_000).'"}}]}')->assertStatus(413);
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales', ['sales' => [['sale' => ['client_uuid' => 'nope']]]])
            ->assertOk()->assertJsonPath('results.0.status', 'rejected');
        // unsigned: refused before anything
        $this->postJson('/pos/offline/sales', ['sales' => [['sale' => $exported]]])->assertStatus(401);
    }

    public function test_sync_is_rate_limited_per_register(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        for ($i = 0; $i < 30; $i++) {
            $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales/status', ['client_uuids' => [$sale['client_uuid']]])->assertOk();
        }
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/sales/status', ['client_uuids' => [$sale['client_uuid']]])->assertStatus(429);
    }

    public function test_concurrent_submissions_of_one_sale_post_once(): void
    {
        // the second request arrives while the first holds the row: simulated by a submission already in "processing"
        // that the first request then finishes (the second waits on the row lock and returns the stored result)
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $sync = app(OfflineSyncService::class);
        $this->actingAsTenant($this->owner, $this->company);
        $branch = $this->headOffice($this->company);
        $a = $sync->process($this->company, $branch, $this->till, $this->owner, $sale);
        $b = $sync->process($this->company, $branch, $this->till, $this->owner, $sale);
        $this->assertSame($a['sale']['id'], $b['sale']['id']);
        $this->assertSame(1, Sale::forCompany($this->company)->count());
        // and the database itself refuses a second submission row or sale for the same uuid
        $this->assertThrows(fn () => DB::table('pos_offline_submissions')->insert(DB::table('pos_offline_submissions')->select(DB::raw('*'))->first() ? array_merge((array) DB::table('pos_offline_submissions')->first(), ['id' => null, 'uuid' => (string) Str::uuid()]) : []), UniqueConstraintViolationException::class);
    }
}
