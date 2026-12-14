<?php

namespace Tests\Feature;

use App\Enums\AdjustmentReason;
use App\Enums\LocationType;
use App\Livewire\Pos\Terminal;
use App\Models\Company;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Inventory\StockAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** An expired trial or subscription never makes a company read-only (business decision 2026-12-14). */
class ExpiredSubscriptionTest extends TestCase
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

    private function expire(): void
    {
        Subscription::withoutTenancy()->where('company_id', $this->company->id)->update(['status' => 'trialing', 'ends_at' => now()->subDays(9), 'trial_ends_at' => now()->subDays(9)]);
        $this->assertNull($this->company->fresh()->currentSubscription());
        $this->actingAsTenant($this->owner, $this->company);
    }

    public function test_pos_products_purchases_and_stock_keep_working_after_the_trial_ends(): void
    {
        $soap = $this->makeProduct($this->company, $this->owner, ['name' => 'Soap', 'selling_price' => '2500']);
        $this->stock($this->company, $this->owner, $soap, '10', '1000');
        $this->expire();

        // POS sale (where the message used to appear)
        $device = $this->device($this->headOffice($this->company));
        $pos = Livewire::test(Terminal::class)->call('selectDevice', $device->uuid)->call('scan', $soap->sku)
            ->assertDontSee('Your subscription is not active');
        $this->actingAsTenant($this->owner, $this->company);                     // Livewire::test resets the test's tenant context
        $sale = $this->sell($this->company, $this->owner, $device,
            [['product_id' => $soap->id, 'product_unit_id' => $this->baseUnitOf($soap)->id, 'quantity' => '2']],
            [['payment_method_id' => $this->method($this->company)->id, 'amount' => '5000']]);
        $this->assertSame('5000.00', $sale->total);

        // new product, purchase + goods receipt, stock adjustment
        $this->actingAsTenant($this->owner, $this->company);
        $juice = $this->makeProduct($this->company, $this->owner, ['name' => 'Juice']);
        $this->stock($this->company, $this->owner, $juice, '5', '700');
        $this->actingAsTenant($this->owner, $this->company);
        app(StockAdjustmentService::class)->post($this->location($this->headOffice($this->company), LocationType::SalesFloor), AdjustmentReason::Damaged, 'Broken',
            [['product_id' => $soap->id, 'product_unit_id' => $this->baseUnitOf($soap)->id, 'quantity' => '1']], $this->owner);

        $floor = $this->location($this->headOffice($this->company), LocationType::SalesFloor);
        $this->assertSame('5.0000', $this->onHand($floor, $juice));
        $this->assertSame('7.0000', $this->onHand($floor, $soap));                 // 10 - 2 sold - 1 damaged
    }
}
