<?php

namespace Tests\Feature\Pos;

use App\Enums\BarcodeType;
use App\Enums\SystemRole;
use App\Livewire\Company\PosDeviceManager;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PosDevice;
use App\Models\PosOfflineGrant;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;
use App\Services\Catalogue\BarcodeService;
use App\Services\Catalogue\PriceService;
use App\Services\Pos\Offline\OfflineDeviceService;
use App\Services\PosDeviceService;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\WithVat;
use Tests\TestCase;

class OfflineFoundationTest extends TestCase
{
    use CreatesInventory, CreatesPos, CreatesTenants, RefreshDatabase, WithVat;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    private Branch $hq;

    private PosDevice $till;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->owner = $this->createOwner($this->company);
        $this->hq = $this->headOffice($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        $this->till = $this->device($this->hq);
    }

    private function as(User $user, ?Company $company = null, ?Branch $branch = null): static
    {
        $company ??= $this->company;

        return $this->actingAs($user)->withSession([TenantResolver::SESSION_COMPANY => $company->id, TenantResolver::SESSION_BRANCH => ($branch ?? $this->headOffice($company))->id]);
    }

    private function provision(?PosDevice $device = null): string
    {
        $r = $this->as($this->owner)->postJson(route('pos.offline.provision'), ['device' => ($device ?? $this->till)->uuid])->assertOk();

        return $r->json('secret');
    }

    /** A request signed like resources/js/pos/offline/device.js does. */
    private function signed(string $method, string $uri, string $secret, ?PosDevice $device = null, ?int $ts = null, string $body = ''): TestResponse
    {
        $ts ??= time();
        $raw = base64_decode(strtr($secret, '-_', '+/'));
        $nonce = Str::random(24);
        $sig = hash_hmac('sha256', OfflineDeviceService::canonical($method, $uri, (string) $ts, $body, $nonce), $raw);

        return $this->call($method, $uri, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_POS_DEVICE' => ($device ?? $this->till)->uuid, 'HTTP_X_POS_TIMESTAMP' => (string) $ts, 'HTTP_X_POS_SIGNATURE' => $sig, 'HTTP_X_POS_NONCE' => $nonce,
        ], $body);
    }

    public function test_pwa_files_are_public_sessionless_and_carry_no_tenant_data(): void
    {
        $this->get('/manifest.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJsonPath('start_url', '/pos')->assertJsonPath('scope', '/pos')->assertJsonPath('display', 'standalone')
            ->assertJsonPath('icons.1.sizes', '512x512');

        $sw = $this->get('/pos-sw.js')->assertOk()->assertHeader('Cache-Control', 'no-cache, private');
        $this->assertStringContainsString('application/javascript', $sw->headers->get('Content-Type'));
        $js = $sw->getContent();
        $this->assertStringContainsString('"/pos/offline"', $js);
        $this->assertMatchesRegularExpression('#"/build/assets/shell-[\w-]+\.js"#', $js);
        $this->assertStringNotContainsString('__PRECACHE__', $js);
        $this->assertStringNotContainsString('/livewire', $js);                          // Livewire/API never cached

        $this->as($this->owner);                                                          // even when signed in
        $shell = $this->get('/pos/offline')->assertOk()->assertSee('data-offline-shell', false);
        foreach ([$shell, $sw] as $r) {
            $this->assertEmpty($r->headers->getCookies(), 'No session cookie on cacheable PWA files.');
        }
        $shell->assertDontSee('csrf-token', false)->assertDontSee($this->company->name)->assertDontSee($this->owner->email);
    }

    public function test_only_device_managers_provision_and_the_secret_is_shown_once_and_stored_encrypted(): void
    {
        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->hq]);
        $this->as($cashier)->postJson(route('pos.offline.provision'), ['device' => $this->till->uuid])->assertForbidden();

        $r = $this->as($this->owner)->postJson(route('pos.offline.provision'), ['device' => $this->till->uuid])->assertOk()
            ->assertJsonPath('device.uuid', $this->till->uuid)->assertJsonPath('company.uuid', $this->company->uuid)->assertJsonPath('branch.uuid', $this->hq->uuid);
        $secret = $r->json('secret');
        $this->assertSame(43, strlen($secret));
        $this->assertSame(1, $r->json('provision_no'));                                           // 256-bit, base64url

        $row = DB::table('pos_devices')->where('id', $this->till->id)->first();
        $this->assertTrue((bool) $row->offline_enabled);
        $this->assertStringNotContainsString($secret, (string) $row->offline_secret);      // encrypted at rest
        $this->assertSame($secret, $this->till->fresh()->offline_secret);
        $this->assertArrayNotHasKey('offline_secret', $this->till->fresh()->toArray());
        $this->assertSame(['offline_provisioned'], $this->till->fresh()->events()->pluck('event')->all());   // audit trail

        // other branch's register / another company's register: not found here
        $mbezi = $this->createBranch($this->company, ['name' => 'Mbezi']);
        $this->as($this->owner)->postJson(route('pos.offline.provision'), ['device' => $this->device($mbezi, 'Mbezi till')->uuid])->assertNotFound();
        app(TenantContext::class)->clear();
        $other = $this->createCompany();
        $this->actingAsTenant($this->createOwner($other), $other);
        $foreign = $this->device($this->headOffice($other), 'Foreign');
        $this->as($this->owner)->postJson(route('pos.offline.provision'), ['device' => $foreign->uuid])->assertNotFound();
    }

    public function test_signed_requests_are_verified_and_refused_with_stable_codes(): void
    {
        $secret = $this->provision();
        $uri = '/pos/offline/catalogue';

        $this->as($this->owner);
        $this->signed('GET', $uri, $secret)->assertOk()->assertHeader('X-Server-Time')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($uri)->assertStatus(401)->assertJsonPath('code', 'signature_missing');
        $this->signed('GET', $uri, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='))->assertStatus(401)->assertJsonPath('code', 'signature_invalid');
        $this->signed('GET', $uri, $secret, ts: time() - 900)->assertStatus(401)->assertJsonPath('code', 'clock_skew');
        // a signature is bound to the exact request
        $raw = base64_decode(strtr($secret, '-_', '+/'));
        $this->call('GET', $uri.'?since=x', [], [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_POS_DEVICE' => $this->till->uuid, 'HTTP_X_POS_TIMESTAMP' => (string) time(),
            'HTTP_X_POS_NONCE' => 'nonce-for-uri-binding-1',
            'HTTP_X_POS_SIGNATURE' => hash_hmac('sha256', OfflineDeviceService::canonical('GET', $uri, (string) time(), '', 'nonce-for-uri-binding-1'), $raw)])->assertStatus(401)->assertJsonPath('code', 'signature_invalid');

        // re-provisioning (another browser) rotates the key: the old browser is out
        $new = $this->provision();
        $this->as($this->owner)->signed('GET', $uri, $secret)->assertStatus(401)->assertJsonPath('code', 'signature_invalid');
        $this->signed('GET', $uri, $new)->assertOk();
        $this->assertSame(['offline_provisioned', 'offline_reprovisioned'], $this->till->fresh()->events()->pluck('event')->all());

        // header branch must be the register's branch
        $mbezi = $this->createBranch($this->company, ['name' => 'Mbezi']);
        $this->as($this->owner, branch: $mbezi)->signed('GET', $uri, $new)->assertStatus(409)->assertJsonPath('code', 'branch_mismatch');
    }

    public function test_turning_offline_off_or_revoking_the_register_stops_the_browser_and_ends_grants(): void
    {
        $secret = $this->provision();
        $this->as($this->owner)->signed('POST', '/pos/offline/session', $secret, body: '{}')->assertOk();
        $this->assertSame(1, PosOfflineGrant::forCompany($this->company)->whereNull('revoked_at')->count());

        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(PosDeviceManager::class)->assertSee('Offline selling on since')->call('disableOffline', $this->till->uuid)->assertHasNoErrors();
        $this->assertFalse($this->till->fresh()->offline_enabled);
        // the key is kept so sales already on the till can still be handed in (sync only, flagged if made later)
        $this->assertNotNull($this->till->fresh()->offline_secret);
        $this->assertSame(0, PosOfflineGrant::forCompany($this->company)->whereNull('revoked_at')->count());
        $this->as($this->owner)->signed('GET', '/pos/offline/catalogue', $secret)->assertForbidden()->assertJsonPath('code', 'device_revoked');

        $secret = $this->provision();
        $this->as($this->owner)->signed('POST', '/pos/offline/session', $secret, body: '{}')->assertOk();
        $this->actingAsTenant($this->owner, $this->company);
        app(PosDeviceService::class)->revoke($this->till->fresh());
        $this->assertSame(0, PosOfflineGrant::forCompany($this->company)->whereNull('revoked_at')->count());
        $this->as($this->owner)->signed('GET', '/pos/offline/catalogue', $secret)->assertForbidden()->assertJsonPath('code', 'device_revoked');
    }

    public function test_offline_grant_is_issued_to_the_signed_in_cashier_only_and_can_be_ended(): void
    {
        $secret = $this->provision();
        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->hq]);

        $r = $this->as($cashier)->signed('POST', '/pos/offline/session', $secret, body: '{}')->assertOk()
            ->assertJsonPath('grant.user_id', $cashier->id)->assertJsonPath('grant.user_name', $cashier->name)
            ->assertJsonPath('grant.permissions', ['pos.access', 'sales.create']);
        $grant = PosOfflineGrant::forCompany($this->company)->where('uuid', $r->json('grant.uuid'))->sole();
        $this->assertSame([$this->till->id, $this->hq->id, $cashier->id], [$grant->pos_device_id, $grant->branch_id, $grant->user_id]);
        $this->assertEqualsWithDelta(now()->addHours(12)->timestamp, $grant->expires_at->timestamp, 5);
        $this->assertStringNotContainsString('password', strtolower($r->getContent()));

        $this->as($cashier)->signed('DELETE', '/pos/offline/session', $secret, body: '{}')->assertOk();
        $this->assertNotNull($grant->fresh()->revoked_at);

        // a store keeper (no POS access) never gets one, even on a provisioned till
        $keeper = $this->addMember($this->company, SystemRole::StoreKeeper, [$this->hq]);
        $this->as($keeper)->signed('POST', '/pos/offline/session', $secret, body: '{}')->assertForbidden();

        // a member of another company cannot use this register at all
        app(TenantContext::class)->clear();
        $other = $this->createCompany();
        $stranger = $this->createOwner($other);
        $this->as($stranger, $other)->signed('GET', '/pos/offline/catalogue', $secret)->assertForbidden()->assertJsonPath('code', 'device_unknown');
    }

    public function test_catalogue_snapshot_prices_match_the_server_price_rules_for_every_unit(): void
    {
        $soap = $this->makeProduct($this->company, $this->owner, ['name' => 'FAMILY SOAP', 'selling_price' => '2500']);
        $carton = $this->packaging($soap, 'ctn', '24');                                       // derived: 24 x base
        $juice = $this->makeProduct($this->company, $this->owner, ['name' => 'JUICE', 'selling_price' => '1500']);
        $pack = $this->packaging($juice, 'pack', '6');
        $prices = app(PriceService::class);
        $prices->setPrice($juice, $pack, '8000', null, $this->owner);                         // company unit price
        $prices->setPrice($juice, $this->baseUnitOf($juice), '1400', $this->hq, $this->owner); // branch price
        $prices->setPrice($juice, $this->baseUnitOf($juice), '1300', null, $this->owner, now()->addDays(3));   // scheduled
        $free = $this->makeProduct($this->company, $this->owner, ['name' => 'NO PRICE', 'selling_price' => '0']);
        $this->makeProduct($this->company, $this->owner, ['name' => 'OLD STOCK'])->forceFill(['is_active' => false])->save();
        $hidden = $this->makeProduct($this->company, $this->owner, ['name' => 'BULK ONLY']);
        $bag = $this->packaging($hidden, 'bag', '50');
        $bag->forceFill(['can_sell' => false])->save();
        $this->stock($this->company, $this->owner, $soap, '30', '1000');
        app(BarcodeService::class)->add($soap, '6001234500018', BarcodeType::Packaging, $carton);

        // another company's product never appears
        app(TenantContext::class)->clear();
        $other = $this->createCompany();
        $otherOwner = $this->createOwner($other);
        $this->actingAsTenant($otherOwner, $other);
        $this->makeProduct($other, $otherOwner, ['name' => 'FOREIGN TEA']);

        $secret = $this->provision();
        $data = $this->as($this->owner)->signed('GET', '/pos/offline/catalogue', $secret)->assertOk()->json();

        $names = array_column($data['products'], 'name');
        $this->assertContains('FAMILY SOAP', $names);
        $this->assertNotContains('OLD STOCK', $names);
        $this->assertNotContains('FOREIGN TEA', $names);
        $this->assertSame([$this->company->uuid, $this->hq->uuid, $this->till->uuid], [$data['company']['uuid'], $data['branch']['uuid'], $data['device']['uuid']]);

        // every unit priced exactly like the online POS would price it now
        $this->actingAsTenant($this->owner, $this->company);
        foreach ($data['products'] as $p) {
            $product = Product::forCompany($this->company)->findOrFail($p['id']);
            foreach ($p['units'] as $u) {
                $quote = $prices->resolve($product, ProductUnit::forCompany($this->company)->findOrFail($u['id']), $this->hq);
                $this->assertSame([$quote->price, $quote->source, $quote->productPriceId], [$u['price'], $u['price_source'], $u['product_price_id']], "{$p['name']} / {$u['name']}");
            }
        }
        $byName = collect($data['products'])->keyBy('name');
        $this->assertSame(['2500.00', '60000.00'], array_column($byName['FAMILY SOAP']['units'], 'price'));
        $this->assertSame(['1400.00', '8000.00'], array_column($byName['JUICE']['units'], 'price'));
        $this->assertSame('0.00', $byName['NO PRICE']['units'][0]['price']);                 // shown as "no price", never sold
        $this->assertSame(['Piece'], array_column($byName['BULK ONLY']['units'], 'name'));     // bag is not sellable
        $this->assertSame('30', $byName['FAMILY SOAP']['available']);
        $this->assertSame('18.00', $byName['FAMILY SOAP']['tax_rate']);
        $this->assertNotNull($data['valid_until']);                                            // scheduled change bounds the snapshot

        $code = collect($data['barcodes'])->firstWhere('code', '6001234500018');
        $this->assertSame($carton->id, $code['product_unit_id']);
        $this->assertSame(['cash'], array_column($data['payment_methods'], 'code'));          // cash only offline
        $this->assertNotNull($this->till->fresh()->last_synced_at);

        // unchanged catalogue: short answer
        $this->as($this->owner)->signed('GET', '/pos/offline/catalogue?since='.$data['version'], $secret)->assertOk()
            ->assertJsonPath('unchanged', true)->assertJsonMissingPath('products');
        unset($free);
    }

    public function test_pos_page_offers_offline_setup_only_to_managers_and_is_installable(): void
    {
        $this->as($this->owner)->withSession(['pos.device.'.$this->hq->id => $this->till->uuid])->get(route('pos'))->assertOk()
            ->assertSee('rel="manifest"', false)->assertSee('data-offline-panel', false)->assertSee('data-enable-offline', false)
            ->assertSee('data-connectivity', false)->assertSee('data-logout-form', false);

        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->hq]);
        $this->as($cashier)->withSession(['pos.device.'.$this->hq->id => $this->till->uuid])->get(route('pos'))->assertOk()
            ->assertSee('data-offline-panel', false)->assertDontSee('data-enable-offline', false)->assertSee('Ask a manager to enable it');

        // other pages are not part of the PWA
        $this->as($this->owner)->get(route('company.dashboard'))->assertOk()->assertDontSee('rel="manifest"', false);
    }

    public function test_catalogue_query_count_does_not_grow_with_products(): void
    {
        $secret = $this->provision();
        $count = function () use ($secret) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->as($this->owner)->signed('GET', '/pos/offline/catalogue', $secret)->assertOk();
            // catalogue queries only (session/throttle bookkeeping varies per request)
            $n = count(array_filter(DB::getQueryLog(), fn ($q) => preg_match('/`(products|product_units|product_prices|product_barcodes|stock_balances|units)`/', $q['query'])));
            DB::disableQueryLog();

            return $n;
        };
        $this->makeProduct($this->company, $this->owner, ['name' => 'A']);
        $few = $count();
        $this->actingAsTenant($this->owner, $this->company);
        for ($i = 0; $i < 15; $i++) {
            $p = $this->makeProduct($this->company, $this->owner, ['name' => 'P'.$i]);
            $this->packaging($p, 'ctn', '12');
        }
        $this->assertSame($few, $count());
    }
}
