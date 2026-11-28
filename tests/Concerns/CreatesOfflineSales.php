<?php

namespace Tests\Concerns;

use App\Models\Branch;
use App\Models\Company;
use App\Models\PosDevice;
use App\Models\PosOfflineGrant;
use App\Models\User;
use App\Services\Pos\CartCalculator;
use App\Services\Pos\Offline\OfflineCatalogue;
use App\Services\Pos\Offline\OfflineDeviceService;
use App\Services\Pos\Offline\OfflineGrantService;
use App\Support\Decimal;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Offline sales built exactly like resources/js/pos/offline/outbox.js does
 * (from the register's catalogue snapshot), and requests signed like
 * resources/js/pos/offline/device.js. Requires CreatesTenants.
 */
trait CreatesOfflineSales
{
    protected function grantFor(PosDevice $device, User $cashier, ?Company $company = null): PosOfflineGrant
    {
        $company ??= Company::find($device->company_id);
        $this->actingAsTenant($cashier, $company);

        return app(OfflineGrantService::class)->issue($device, Branch::withoutTenancy()->find($device->branch_id), $cashier);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $picks  [product name, unit name, quantity]
     * @param  array{discounts?: array, created_at?: string, grant?: PosOfflineGrant, snapshot?: array}  $o
     */
    protected function offlineSale(PosDevice $device, User $cashier, array $picks, string $tendered, array $o = []): array
    {
        $company = Company::find($device->company_id);
        $branch = Branch::withoutTenancy()->find($device->branch_id);
        $grant = $o['grant'] ?? $this->grantFor($device, $cashier, $company);
        $this->actingAsTenant($cashier, $company);
        $snap = $o['snapshot'] ?? app(OfflineCatalogue::class)->build($company, $branch, $device);
        $calc = app(CartCalculator::class);
        $lines = [];
        foreach ($picks as $i => [$name, $unitName, $qty]) {
            $p = collect($snap['products'])->firstWhere('name', $name) ?? throw new \RuntimeException("{$name} not in snapshot");
            $u = collect($p['units'])->firstWhere('name', $unitName);
            $m = $calc->line(Decimal::normalize($qty, 4), $u['price'], $o['discounts'][$i] ?? '0', $p['tax_rate'], $snap['settings']['prices_include_tax']);
            $lines[] = ['product_id' => $p['id'], 'product_unit_id' => $u['id'], 'barcode' => null, 'name' => $p['name'], 'sku' => $p['sku'], 'unit_name' => $u['name'],
                'factor' => $u['factor'], 'quantity' => Decimal::normalize($qty, 4), 'quantity_base' => Decimal::normalize(Decimal::mul($qty, $u['factor']), 4),
                'unit_price' => $u['price'], 'price_source' => $u['price_source'], 'product_price_id' => $u['product_price_id'], 'tax_class' => $p['tax_class'], 'tax_rate' => $p['tax_rate'],
                'discount' => $m['discount'], 'gross' => $m['gross'], 'tax' => $m['tax'], 'net' => $m['net'], 'total' => $m['total'], 'stock_warning' => false];
        }
        $totals = $calc->totals(array_map(fn ($l) => array_intersect_key($l, array_flip(['gross', 'discount', 'tax', 'net', 'total'])), $lines));
        $tendered = Decimal::normalize($tendered, 2);

        return [
            'schema' => 1, 'client_uuid' => (string) Str::uuid(), 'local_ref' => 'OFF-'.strtoupper(substr(str_replace('-', '', $device->uuid), -4)).'-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
            'device_uuid' => $device->uuid, 'device_name' => $device->name, 'company_uuid' => $company->uuid, 'company_name' => $company->name,
            'branch_uuid' => $branch->uuid, 'branch_name' => $branch->name, 'grant_uuid' => $grant->uuid,
            'cashier_id' => $cashier->id, 'cashier_name' => $cashier->name, 'created_at' => $o['created_at'] ?? now()->toIso8601String(), 'clock_offset_s' => 0,
            'catalogue_version' => $snap['version'], 'catalogue_generated_at' => $snap['generated_at'], 'currency' => $company->currency, 'prices_include_tax' => (bool) $snap['settings']['prices_include_tax'],
            'lines' => $lines, 'totals' => $totals,
            'payment' => ['payment_method_id' => $snap['payment_methods'][0]['id'], 'method_name' => $snap['payment_methods'][0]['name'], 'method_type' => 'cash',
                'tendered' => $tendered, 'change' => Decimal::sub($tendered, $totals['total'], 2), 'amount' => $totals['total']],
        ] + (isset($o['auth']) ? ['auth' => $o['auth']] : []);
    }

    /** Provision a register for offline selling over HTTP as $manager; returns the one-time secret. */
    protected function provisionOffline(PosDevice $device, User $manager): string
    {
        return $this->actingAs($manager)->withSession([TenantResolver::SESSION_COMPANY => $device->company_id, TenantResolver::SESSION_BRANCH => $device->branch_id])
            ->postJson(route('pos.offline.provision'), ['device' => $device->uuid])->assertOk()->json('secret');
    }

    /** A signed device request made as $user (with that user's session on the register's branch). */
    protected function signedAs(User $user, PosDevice $device, string $secret, string $method, string $uri, array|string|null $body = null, ?int $ts = null, array $headers = [], ?string $nonce = null): TestResponse
    {
        $content = is_string($body) ? $body : ($body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $ts ??= time();
        $nonce ??= Str::random(24);
        $sig = hash_hmac('sha256', OfflineDeviceService::canonical($method, $uri, (string) $ts, $content, $nonce), base64_decode(strtr($secret, '-_', '+/')));
        $this->actingAs($user)->withSession([TenantResolver::SESSION_COMPANY => $device->company_id, TenantResolver::SESSION_BRANCH => $device->branch_id]);

        return $this->call($method, $uri, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_POS_DEVICE' => $device->uuid, 'HTTP_X_POS_TIMESTAMP' => (string) $ts, 'HTTP_X_POS_SIGNATURE' => $sig, 'HTTP_X_POS_NONCE' => $nonce,
        ] + $headers, $content);
    }

    protected function syncSales(User $user, PosDevice $device, string $secret, array $sales): TestResponse
    {
        return $this->signedAs($user, $device, $secret, 'POST', '/pos/offline/sales', ['sales' => array_map(fn ($s) => ['sale' => $s, 'checksum' => hash('sha256', json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))], $sales)]);
    }
}
