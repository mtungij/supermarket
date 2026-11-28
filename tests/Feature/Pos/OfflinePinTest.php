<?php

namespace Tests\Feature\Pos;

use App\Enums\SystemRole;
use App\Livewire\Company\PosDeviceManager;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\PosDevice;
use App\Models\PosOfflineCredential;
use App\Models\PosOfflineGrant;
use App\Models\PosOfflineUnlockEvent;
use App\Models\Role;
use App\Models\User;
use App\Services\Pos\Offline\OfflineDeviceService;
use App\Services\PosDeviceService;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesOfflineSales;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class OfflinePinTest extends TestCase
{
    use CreatesInventory, CreatesOfflineSales, CreatesPos, CreatesTenants, RefreshDatabase;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    private User $asha;

    private PosDevice $till;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->owner = $this->createOwner($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        $soap = $this->makeProduct($this->company, $this->owner, ['name' => 'FAMILY SOAP', 'selling_price' => '2500']);
        $this->stock($this->company, $this->owner, $soap, '50', '1000');
        $this->asha = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $this->asha->forceFill(['password' => Hash::make('asha-password-1')])->save();
        $this->till = $this->device($this->headOffice($this->company));
        $this->secret = $this->provisionOffline($this->till, $this->owner);
    }

    private function setPin(User $user, string $password): TestResponse
    {
        return $this->signedAs($user, $this->till, $this->secret, 'POST', '/pos/offline/pin', ['password' => $password]);
    }

    private function access(User $as): array
    {
        return $this->signedAs($as, $this->till, $this->secret, 'GET', '/pos/offline/access')->assertOk()->json();
    }

    public function test_pin_setup_needs_the_account_password_on_a_signed_register_and_keeps_no_secret(): void
    {
        // unsigned / no register: refused before anything
        $this->actingAs($this->asha)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])->postJson('/pos/offline/pin', ['password' => 'asha-password-1'])->assertStatus(401);

        $this->setPin($this->asha, 'wrong-password')->assertStatus(422)->assertJsonPath('errors.password.0', 'The password is incorrect.');
        $r = $this->setPin($this->asha, 'asha-password-1')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(43, strlen($r->json('pepper')));
        $this->assertSame([$this->asha->id, 'pbkdf2-sha256:600000'], [$r->json('credential.user_id'), $r->json('credential.kdf')]);
        $this->assertStringNotContainsString('asha-password-1', $r->getContent());

        // the server stores neither the pepper nor any PIN verifier
        $row = (array) DB::table('pos_offline_credentials')->sole();
        $this->assertSame(['id', 'uuid', 'company_id', 'branch_id', 'pos_device_id', 'user_id', 'kdf', 'revoked_at', 'revoke_reason', 'revoked_by', 'created_at', 'updated_at'], array_keys($row));
        $this->assertStringNotContainsString($r->json('pepper'), json_encode($row));

        // a new PIN replaces the old one
        $this->setPin($this->asha, 'asha-password-1')->assertOk();
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(['replaced', null], PosOfflineCredential::forCompany($this->company)->orderBy('id')->pluck('revoke_reason')->all());
        $this->assertSame(['issued', 'revoked'], PosOfflineCredential::forCompany($this->company)->orderBy('id')->first()->events()->pluck('event')->all());

        // staff without POS rights cannot get one
        $keeper = $this->addMember($this->company, SystemRole::StoreKeeper, [$this->headOffice($this->company)]);
        $keeper->forceFill(['password' => Hash::make('keeper-pass-1')])->save();
        $this->setPin($keeper, 'keeper-pass-1')->assertForbidden();
    }

    public function test_password_guessing_is_rate_limited(): void
    {
        RateLimiter::clear('pos-pin:'.$this->till->id.':'.$this->asha->id);
        for ($i = 0; $i < 5; $i++) {
            $this->setPin($this->asha, 'guess-'.$i)->assertStatus(422)->assertJsonPath('errors.password.0', 'The password is incorrect.');
        }
        $this->setPin($this->asha, 'asha-password-1')->assertStatus(422)->assertJsonFragment(['Too many wrong passwords. Try again in 10 minutes.']);
    }

    public function test_access_list_fails_closed_for_reset_deactivated_demoted_and_disabled(): void
    {
        $this->setPin($this->asha, 'asha-password-1')->assertOk();
        $this->signedAs($this->asha, $this->till, $this->secret, 'POST', '/pos/offline/session', '{}')->assertOk();
        $a = $this->access($this->owner);
        $this->assertSame([$this->asha->id], array_column($a['credentials'], 'user_id'));
        $this->assertContains($this->asha->id, array_column($a['grants'], 'user_id'));

        // demoted: no POS rights any more -> not listed (the till drops it)
        $membership = CompanyUser::query()->where('company_id', $this->company->id)->where('user_id', $this->asha->id)->first();
        $cashierRole = $membership->role_id;
        $membership->forceFill(['role_id' => Role::query()->where('slug', SystemRole::StoreKeeper->value)->value('id')])->save();
        $this->assertSame([], $this->access($this->owner)['credentials']);
        $membership->forceFill(['role_id' => $cashierRole])->save();
        $this->assertCount(1, $this->access($this->owner)['credentials']);

        // deactivated
        $membership->forceFill(['is_active' => false, 'deactivated_at' => now()])->save();
        $a = $this->access($this->owner);
        $this->assertSame([[], []], [array_column($a['credentials'], 'user_id'), array_values(array_filter(array_column($a['grants'], 'user_id'), fn ($u) => $u === $this->asha->id))]);
        $membership->forceFill(['is_active' => true, 'deactivated_at' => null])->save();

        // manager reset from the POS devices page
        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(PosDeviceManager::class)->assertSee('1 cashier with an offline PIN')->call('resetPins', $this->till->uuid)->assertSee('1 offline PIN withdrawn');
        $this->assertSame([], $this->access($this->owner)['credentials']);
        $this->assertSame('manager_reset', PosOfflineCredential::forCompany($this->company)->sole()->revoke_reason);

        // turning offline off: the register (sync mode) learns that nothing is left
        $this->setPin($this->asha, 'asha-password-1')->assertOk();
        $this->actingAsTenant($this->owner, $this->company);
        app(OfflineDeviceService::class)->disable($this->till->fresh(), $this->owner);
        $this->assertSame(['credentials' => [], 'grants' => []], array_intersect_key($this->access($this->owner), ['credentials' => 1, 'grants' => 1]));
        $this->assertSame(0, PosOfflineCredential::forCompany($this->company)->whereNull('revoked_at')->count());
    }

    public function test_reprovisioning_and_revoking_the_register_withdraw_pins(): void
    {
        $this->setPin($this->asha, 'asha-password-1')->assertOk();
        $this->secret = $this->provisionOffline($this->till, $this->owner);                 // another browser
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame('reprovisioned', PosOfflineCredential::forCompany($this->company)->sole()->revoke_reason);

        $this->setPin($this->asha, 'asha-password-1')->assertOk();
        $this->actingAsTenant($this->owner, $this->company);
        app(PosDeviceService::class)->revoke($this->till->fresh(), $this->owner);
        $this->assertSame(0, PosOfflineCredential::forCompany($this->company)->whereNull('revoked_at')->count());
        $this->assertSame('device_revoked', PosOfflineCredential::forCompany($this->company)->latest('id')->first()->revoke_reason);
    }

    public function test_logout_keeps_the_grant_only_for_cashiers_with_a_pin(): void
    {
        $this->signedAs($this->owner, $this->till, $this->secret, 'POST', '/pos/offline/session', '{}')->assertOk();
        $this->signedAs($this->owner, $this->till, $this->secret, 'DELETE', '/pos/offline/session', '{}')->assertOk()->assertJsonPath('grant_kept', false);
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(0, PosOfflineGrant::forCompany($this->company)->where('user_id', $this->owner->id)->whereNull('revoked_at')->count());

        $this->setPin($this->asha, 'asha-password-1')->assertOk();
        $this->signedAs($this->asha, $this->till, $this->secret, 'POST', '/pos/offline/session', '{}')->assertOk();
        $this->signedAs($this->asha, $this->till, $this->secret, 'DELETE', '/pos/offline/session', '{}')->assertOk()->assertJsonPath('grant_kept', true);
        $this->actingAsTenant($this->owner, $this->company);
        $this->assertSame(1, PosOfflineGrant::forCompany($this->company)->where('user_id', $this->asha->id)->whereNull('revoked_at')->count());

        // the cashier can remove their own PIN
        $this->signedAs($this->asha, $this->till, $this->secret, 'DELETE', '/pos/offline/pin', '{}')->assertOk()->assertJsonPath('revoked', 1);
    }

    public function test_unlock_events_are_stored_once_and_bound_to_this_register(): void
    {
        $cred = $this->setPin($this->asha, 'asha-password-1')->json('credential.uuid');
        $id = (string) Str::uuid();
        $events = [
            ['id' => $id, 'credential_uuid' => $cred, 'type' => 'failed', 'failures' => 1, 'at' => now()->subMinute()->toIso8601String()],
            ['id' => (string) Str::uuid(), 'credential_uuid' => $cred, 'type' => 'unlocked', 'failures' => 0, 'at' => now()->toIso8601String()],
            ['id' => (string) Str::uuid(), 'credential_uuid' => (string) Str::uuid(), 'type' => 'failed', 'at' => now()->toIso8601String()],   // unknown credential
            ['id' => 'nope', 'type' => 'failed', 'at' => now()->toIso8601String()],
            ['id' => (string) Str::uuid(), 'type' => 'drop_table', 'at' => now()->toIso8601String()],
        ];
        $this->signedAs($this->asha, $this->till, $this->secret, 'POST', '/pos/offline/unlock-events', ['events' => $events])->assertOk()->assertJsonPath('stored', 3);
        $this->signedAs($this->asha, $this->till, $this->secret, 'POST', '/pos/offline/unlock-events', ['events' => $events])->assertOk()->assertJsonPath('stored', 0);
        $this->actingAsTenant($this->owner, $this->company);
        $rows = PosOfflineUnlockEvent::forCompany($this->company)->orderBy('id')->get();
        $this->assertSame([['failed', $this->asha->id], ['unlocked', $this->asha->id], ['failed', null]], $rows->map(fn ($r) => [$r->type, $r->user_id])->all());
    }

    public function test_sync_checks_the_pin_credential_at_the_sale_time(): void
    {
        $cred = $this->setPin($this->asha, 'asha-password-1')->json('credential.uuid');
        $grant = $this->grantFor($this->till, $this->asha);
        $ok = $this->offlineSale($this->till, $this->asha, [['FAMILY SOAP', 'Piece', '1']], '2500', ['grant' => $grant, 'auth' => ['method' => 'pin', 'credential_uuid' => $cred]]);
        $late = $this->offlineSale($this->till, $this->asha, [['FAMILY SOAP', 'Piece', '1']], '2500', ['grant' => $grant, 'created_at' => now()->addMinutes(3)->toIso8601String(), 'auth' => ['method' => 'pin', 'credential_uuid' => $cred]]);
        $forged = $this->offlineSale($this->till, $this->asha, [['FAMILY SOAP', 'Piece', '1']], '2500', ['grant' => $grant, 'auth' => ['method' => 'pin', 'credential_uuid' => (string) Str::uuid()]]);
        $bad = $this->offlineSale($this->till, $this->asha, [['FAMILY SOAP', 'Piece', '1']], '2500', ['grant' => $grant, 'auth' => ['method' => 'fingerprint']]);

        $this->travel(1)->minutes();
        $this->actingAsTenant($this->owner, $this->company);
        Livewire::test(PosDeviceManager::class)->call('resetPins', $this->till->uuid);           // PIN withdrawn between the two sales
        $this->travel(5)->minutes();

        $r = $this->syncSales($this->owner, $this->till, $this->secret, [$ok, $late, $forged, $bad])->json('results');
        $this->assertSame(['synced', 'needs_review', 'needs_review', 'rejected'], array_column($r, 'status'));
        $this->assertSame(['pin_revoked', 'pin_unknown', 'tampered'], [$r[1]['reasons'][0]['code'], $r[2]['reasons'][0]['code'], $r[3]['reasons'][0]['code']]);
    }

    public function test_another_company_cannot_use_or_read_this_registers_pins(): void
    {
        $this->setPin($this->asha, 'asha-password-1')->assertOk();
        app(TenantContext::class)->clear();
        $other = $this->createCompany();
        $stranger = $this->createOwner($other);
        $this->actingAs($stranger)->withSession([TenantResolver::SESSION_COMPANY => $other->id]);
        $sig = hash_hmac('sha256', OfflineDeviceService::canonical('GET', '/pos/offline/access', (string) time(), '', 'stranger-nonce-0001'), base64_decode(strtr($this->secret, '-_', '+/')));
        $this->call('GET', '/pos/offline/access', [], [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_POS_DEVICE' => $this->till->uuid,
            'HTTP_X_POS_TIMESTAMP' => (string) time(), 'HTTP_X_POS_SIGNATURE' => $sig, 'HTTP_X_POS_NONCE' => 'stranger-nonce-0001'])->assertForbidden()->assertJsonPath('code', 'device_unknown');
    }

    public function test_panel_offers_pin_setup_in_english_and_swahili(): void
    {
        $this->actingAs($this->asha)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id, 'pos.device.'.$this->headOffice($this->company)->id => $this->till->uuid])
            ->get(route('pos'))->assertOk()->assertSee('Set up offline PIN')->assertSee('data-pin-form', false)->assertSee('Use at least 6 digits');
        $this->actingAs($this->asha)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id, 'pos.device.'.$this->headOffice($this->company)->id => $this->till->uuid, 'locale' => 'sw'])
            ->get(route('pos'))->assertOk()->assertSee(__('Set up offline PIN', [], 'sw'))->assertDontSee('Set up offline PIN');
    }
}
