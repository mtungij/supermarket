<?php

namespace Tests\Feature\Pos;

use App\Enums\ProductType;
use App\Enums\SystemRole;
use App\Exceptions\BusinessRuleException;
use App\Models\Company;
use App\Models\PosDevice;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Services\Catalogue\UnitConversionService;
use App\Services\Pos\CartCalculator;
use App\Services\Pos\CheckoutService;
use App\Services\Pos\Offline\OfflineCatalogue;
use App\Services\Pos\Offline\OfflineGrantService;
use App\Services\Pos\Offline\OfflineSalePayload;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Phase 2 contract: the till's arithmetic equals the server's, and the
 * offline sale payload is exactly what CheckoutService::checkout() takes.
 */
class OfflineCheckoutContractTest extends TestCase
{
    use CreatesInventory, CreatesPos, CreatesTenants, RefreshDatabase;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->owner = $this->createOwner($this->company);
        $this->actingAsTenant($this->owner, $this->company);
    }

    private function vectors(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/offline-cart-vectors.json')), true);
    }

    public function test_shared_vectors_are_the_real_server_results(): void
    {
        $calc = app(CartCalculator::class);
        $v = $this->vectors();
        $lines = [];
        foreach ($v['lines'] as $row) {
            $i = $row['in'];
            $this->assertSame($row['out'], $lines[] = $calc->line($i['q'], $i['p'], $i['d'], $i['r'], $i['inc']), json_encode($i));
        }
        $this->assertSame($v['totals'][0]['out'], $calc->totals($lines));
        foreach ($v['errors'] as $row) {
            $i = $row['in'];
            $this->assertThrows(fn () => $calc->line($i['q'], $i['p'], $i['d'], $i['r'], $i['inc']), BusinessRuleException::class);
        }

        // unit conversion vectors against the REAL UnitConversionService
        $messages = ['qty_decimals' => 'at most 4 decimal', 'qty_positive' => 'greater than zero', 'qty_inexact' => 'represented exactly', 'qty_whole' => 'counted in whole'];
        foreach ($v['to_base'] as $row) {
            $product = (new Product)->forceFill(['id' => 1, 'name' => 'P', 'product_type' => $row['in']['whole'] ? ProductType::Standard : ProductType::Weighed]);
            $product->setRelation('baseUnit', (new Unit)->forceFill(['name' => 'Piece']));
            $unit = (new ProductUnit)->forceFill(['product_id' => 1, 'is_active' => true, 'factor' => $row['in']['factor']]);
            try {
                $out = app(UnitConversionService::class)->toBase($product, $unit, $row['in']['q']);
                $this->assertSame($row['out'] ?? 'error '.($row['error'] ?? ''), Decimal::normalize($out, 4), json_encode($row['in']));
            } catch (BusinessRuleException $e) {
                $this->assertArrayHasKey('error', $row, json_encode($row['in']).' '.$e->getMessage());
                $this->assertStringContainsString($messages[$row['error']], collect($e->errors())->flatten()->first(), json_encode($row['in']));
            }
        }
    }

    /** Build a payload the way resources/js/pos/offline/outbox.js does (from the offline catalogue snapshot). */
    private function payload(PosDevice $device, User $cashier, array $picks, string $tendered, array $discounts = []): array
    {
        $snap = app(OfflineCatalogue::class)->build($this->company, $this->headOffice($this->company), $device);
        $calc = app(CartCalculator::class);
        $lines = [];
        foreach ($picks as $i => [$name, $unitName, $qty]) {
            $p = collect($snap['products'])->firstWhere('name', $name);
            $u = collect($p['units'])->firstWhere('name', $unitName);
            $m = $calc->line($qty, $u['price'], $discounts[$i] ?? '0', $p['tax_rate'], $snap['settings']['prices_include_tax']);
            $lines[] = ['product_id' => $p['id'], 'product_unit_id' => $u['id'], 'barcode' => null, 'name' => $p['name'], 'sku' => $p['sku'], 'unit_name' => $u['name'],
                'factor' => $u['factor'], 'quantity' => Decimal::normalize($qty, 4), 'quantity_base' => Decimal::normalize(Decimal::mul($qty, $u['factor']), 4),
                'unit_price' => $u['price'], 'price_source' => $u['price_source'], 'product_price_id' => $u['product_price_id'], 'tax_class' => $p['tax_class'], 'tax_rate' => $p['tax_rate'],
                'discount' => $m['discount'], 'gross' => $m['gross'], 'tax' => $m['tax'], 'net' => $m['net'], 'total' => $m['total'], 'stock_warning' => false];
        }
        $totals = $calc->totals(array_map(fn ($l) => array_intersect_key($l, array_flip(['gross', 'discount', 'tax', 'net', 'total'])), $lines));
        $grant = app(OfflineGrantService::class)->issue($device, $this->headOffice($this->company), $cashier);

        return [
            'schema' => 1, 'client_uuid' => (string) Str::uuid(), 'local_ref' => 'OFF-ABCD-000001',
            'device_uuid' => $device->uuid, 'device_name' => $device->name, 'company_uuid' => $this->company->uuid, 'company_name' => $this->company->name,
            'branch_uuid' => $this->headOffice($this->company)->uuid, 'branch_name' => 'HQ', 'grant_uuid' => $grant->uuid,
            'cashier_id' => $cashier->id, 'cashier_name' => $cashier->name, 'created_at' => now()->toIso8601String(), 'clock_offset_s' => 0,
            'catalogue_version' => $snap['version'], 'catalogue_generated_at' => $snap['generated_at'], 'currency' => 'TZS', 'prices_include_tax' => true,
            'lines' => $lines, 'totals' => $totals,
            'payment' => ['payment_method_id' => $snap['payment_methods'][0]['id'], 'method_name' => 'Cash', 'method_type' => 'cash',
                'tendered' => Decimal::normalize($tendered, 2), 'change' => Decimal::sub($tendered, $totals['total'], 2), 'amount' => $totals['total']],
        ];
    }

    public function test_payload_replays_through_checkout_service_idempotently_with_the_same_totals(): void
    {
        $soap = $this->makeProduct($this->company, $this->owner, ['name' => 'FAMILY SOAP', 'selling_price' => '2500']);
        $this->packaging($soap, 'ctn', '24');
        $this->stock($this->company, $this->owner, $soap, '100', '1000');
        $device = $this->device($this->headOffice($this->company));

        $data = $this->payload($device, $this->owner, [['FAMILY SOAP', 'Piece', '3'], ['FAMILY SOAP', 'Carton', '1']], '70000', ['500']);
        $payload = OfflineSalePayload::fromArray($data, app(CartCalculator::class));
        $this->assertSame([['payment_method_id' => $data['payment']['payment_method_id'], 'amount' => '70000.00']], $payload->checkoutPayments());

        $checkout = fn () => app(CheckoutService::class)->checkout($this->company, $this->headOffice($this->company), $device, $this->owner,
            $payload->clientUuid(), $payload->checkoutLines(), $payload->checkoutPayments());
        $sale = $checkout();
        $this->assertSame([$data['totals']['total'], $data['totals']['tax'], $data['totals']['discount'], $data['payment']['change']],
            [$sale->total, $sale->tax_total, $sale->discount_total, $sale->change_total]);
        $this->assertSame(0, Decimal::cmp('-27', (string) StockMovement::forCompany($this->company)->where('type', 'sale')->sum('quantity')), '3 pieces + 1 carton of 24 left stock');

        // a retry of the same offline sale records nothing new
        $moves = StockMovement::forCompany($this->company)->count();
        $this->assertSame($sale->id, $checkout()->id);
        $this->assertSame(1, Sale::forCompany($this->company)->count());
        $this->assertSame($moves, StockMovement::forCompany($this->company)->count());
    }

    public function test_payload_must_be_well_formed_cash_only_and_add_up(): void
    {
        $tea = $this->makeProduct($this->company, $this->owner, ['name' => 'TEA', 'selling_price' => '1500']);
        $device = $this->device($this->headOffice($this->company));
        $good = $this->payload($device, $this->owner, [['TEA', 'Piece', '2']], '5000');
        $calc = app(CartCalculator::class);
        $this->assertSame('3000.00', OfflineSalePayload::fromArray($good, $calc)->data['totals']['total']);

        $bad = [
            'total changed' => fn ($d) => data_set($d, 'totals.total', '2999.00'),
            'line price changed' => fn ($d) => data_set($d, 'lines.0.unit_price', '1400.00'),
            'line total changed' => fn ($d) => data_set($d, 'lines.0.total', '2000.00'),
            'quantity_base wrong' => fn ($d) => data_set($d, 'lines.0.quantity_base', '3.0000'),
            'card payment' => fn ($d) => data_set($d, 'payment.method_type', 'card'),
            'short cash' => fn ($d) => data_set($d, 'payment.tendered', '2000.00'),
            'change wrong' => fn ($d) => data_set($d, 'payment.change', '0.00'),
            'bad uuid' => fn ($d) => data_set($d, 'client_uuid', 'not-a-uuid'),
            'unknown schema' => fn ($d) => data_set($d, 'schema', 2),
            'no lines' => fn ($d) => data_set($d, 'lines', []),
            'negative price' => fn ($d) => data_set($d, 'lines.0.unit_price', '-1500.00'),
        ];
        foreach ($bad as $case => $mutate) {
            $d = $mutate($good);                      // data_set() returns the changed copy
            $this->assertNotSame($good, $d, $case);
            try {
                OfflineSalePayload::fromArray($d, $calc);
                $this->fail("Accepted: {$case}");
            } catch (BusinessRuleException) {
                $this->addToAssertionCount(1);
            }
        }
        unset($tea);
    }

    /** A payload produced by the real browser till (resources/js/pos/offline/outbox.js), captured by the browser test. */
    public function test_payload_produced_by_the_browser_till_is_valid(): void
    {
        $data = json_decode(file_get_contents(base_path('tests/Fixtures/offline-sale-payload.json')), true);
        $payload = OfflineSalePayload::fromArray($data, app(CartCalculator::class));
        $this->assertSame(1, $data['schema']);
        $this->assertSame(count($data['lines']), count($payload->checkoutLines()));
        $this->assertSame($data['payment']['tendered'], $payload->checkoutPayments()[0]['amount']);
        $this->assertSame(['product_id', 'product_unit_id', 'quantity', 'discount', 'barcode'], array_keys($payload->checkoutLines()[0]));

        $data['lines'][0]['discount'] = '0.00';                       // any edit after completion breaks it
        $this->assertThrows(fn () => OfflineSalePayload::fromArray($data, app(CartCalculator::class)), BusinessRuleException::class);
    }

    public function test_grant_carries_discount_permission_only_for_cashiers_who_hold_it_and_snapshot_has_receipt_data(): void
    {
        $device = $this->device($this->headOffice($this->company));
        $this->assertContains('sales.discount', app(OfflineGrantService::class)->issue($device, $this->headOffice($this->company), $this->owner)->permissions);
        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $this->actingAsTenant($cashier, $this->company);
        $this->assertSame(['pos.access', 'sales.create'], app(OfflineGrantService::class)->issue($device, $this->headOffice($this->company), $cashier)->permissions);

        $this->actingAsTenant($this->owner, $this->company);
        $settings = app(OfflineCatalogue::class)->build($this->company, $this->headOffice($this->company), $device)['settings'];
        $this->assertSame($this->company->name, $settings['receipt']['company']);
        $this->assertSame('Africa/Dar_es_Salaam', $settings['timezone']);
        $this->assertNotEmpty($settings['receipt']['footer']);
    }
}
