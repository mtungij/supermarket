<?php

namespace Tests\Feature\Inventory;

use App\Enums\LocationType;
use App\Enums\SystemRole;
use App\Exceptions\InvalidDocumentStateException;
use App\Livewire\Inventory\OpeningStockForm;
use App\Models\Branch;
use App\Models\Company;
use App\Models\InventoryCost;
use App\Models\OpeningStock;
use App\Models\OpeningStockLine;
use App\Models\OpeningStockRegistration;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Inventory\OpeningStockService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Regression: a product with posted opening stock can be selected again in the
 * stock entry workflow; the new quantity is "Additional stock in" (stock_in),
 * added on top of the balance, never a second opening balance.
 */
class AdditionalStockInTest extends TestCase
{
    use CreatesInventory, CreatesTenants, RefreshDatabase;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    private Branch $hq;

    private Product $soap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->owner = $this->createOwner($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        $this->hq = $this->headOffice($this->company);
        $this->soap = $this->makeProduct($this->company, $this->owner, ['name' => 'FAMILY SOAP', 'barcode' => '6203013430060']);   // 1. registered
    }

    /** The stock entry screen: scan the product, enter quantity and cost, confirm, post. */
    private function enter(string $qty, string $cost, ?User $as = null, ?string $unitId = null): OpeningStock
    {
        $this->actingAsTenant($as ?? $this->owner, $this->company);
        $form = Livewire::test(OpeningStockForm::class)
            ->set('scan', '6203013430060')->call('scanBarcode')
            ->set('lines.0.quantity', $qty)->set('lines.0.unit_cost', $cost);
        if ($unitId !== null) {
            $form->set('lines.0.product_unit_id', $unitId);
        }
        $form->call('confirmPost')->assertHasNoErrors()->call('post')->assertHasNoErrors();
        $this->actingAsTenant($this->owner, $this->company);

        return OpeningStock::forCompany($this->company)->latest('id')->firstOrFail();
    }

    private function onHand(?Product $product = null, LocationType $type = LocationType::SalesFloor, ?Branch $branch = null): string
    {
        $location = $this->location($branch ?? $this->hq, $type);

        return (string) (StockBalance::forCompany($this->company)->where('location_id', $location->id)->where('product_id', ($product ?? $this->soap)->id)->sum('quantity') ?: '0');
    }

    private function cost(?Branch $branch = null): InventoryCost
    {
        return InventoryCost::forCompany($this->company)->where('branch_id', ($branch ?? $this->hq)->id)->where('product_id', $this->soap->id)->sole();
    }

    public function test_opening_50_then_additional_30_and_20_gives_100_with_weighted_average_cost(): void
    {
        $opening = $this->enter('50', '1000');                                         // 2. opening stock 50
        $this->assertSame('50.0000', $this->onHand());
        $this->assertSame('opening', $opening->lines()->sole()->line_type);

        $second = $this->enter('30', '1200');                                          // 3-5. selected again: Additional stock in
        $this->assertSame('additional', $second->lines()->sole()->line_type);
        $this->assertSame('80.0000', $this->onHand());                               // 6.
        $this->assertSame('1075.0000', (string) $this->cost()->average_cost);        // (50x1000 + 30x1200) / 80

        $third = $this->enter('20', '1500');                                           // 7.
        $this->assertSame('additional', $third->lines()->sole()->line_type);
        $this->assertSame('100.0000', $this->onHand());                              // 8.
        $this->assertSame('100.0000', (string) $this->cost()->quantity);
        $this->assertSame('1160.0000', (string) $this->cost()->average_cost);        // (80x1075 + 20x1500) / 100

        // 9. the original opening stock is unchanged; only ONE opening balance exists
        $line = OpeningStockLine::forCompany($this->company)->where('opening_stock_id', $opening->id)->sole();
        $this->assertSame(['50.0000', '1000.0000', 'posted'], [$line->quantity_base, $line->unit_cost_base, $opening->fresh()->status->value]);
        $this->assertSame(1, OpeningStockRegistration::forCompany($this->company)->where('product_id', $this->soap->id)->count());

        // 10. every entry is in the movement history, in order, with running balances
        $moves = StockMovement::forCompany($this->company)->where('product_id', $this->soap->id)->orderBy('id')->get();
        $this->assertSame(['opening_stock', 'stock_in', 'stock_in'], $moves->map(fn ($m) => $m->type->value)->all());
        $this->assertSame(['50.0000', '30.0000', '20.0000'], $moves->pluck('quantity')->all());
        $this->assertSame(['50.0000', '80.0000', '100.0000'], $moves->pluck('balance_after')->all());
        $this->assertSame([$opening->reference, $second->reference, $third->reference], $moves->pluck('reference')->all());
    }

    public function test_posting_the_same_document_twice_never_duplicates_stock(): void
    {
        $this->enter('50', '1000');
        $service = app(OpeningStockService::class);
        $draft = $service->saveDraft($this->company, null, ['branch_id' => $this->hq->id, 'location_id' => $this->location($this->hq, LocationType::SalesFloor)->id,
            'opening_date' => today()->toDateString()], [['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '30', 'unit_cost' => '1200']], $this->owner);

        $service->post($draft, $this->owner);
        try {
            $service->post($draft, $this->owner);                                      // retry / double click
            $this->fail('Posted twice.');
        } catch (InvalidDocumentStateException) {
        }

        $this->assertSame('80.0000', $this->onHand());
        $this->assertSame(1, StockMovement::forCompany($this->company)->where('type', 'stock_in')->count());
    }

    public function test_packaging_units_convert_to_base_units(): void
    {
        $this->enter('50', '1000');
        $carton = $this->packaging($this->soap, 'ctn', '12');

        $doc = $this->enter('2', '12000', unitId: (string) $carton->id);              // 2 cartons of 12 at 12,000 per carton

        $line = $doc->lines()->sole();
        $this->assertSame(['additional', '24.0000', '1000.0000'], [$line->line_type, $line->quantity_base, $line->unit_cost_base]);
        $this->assertSame('74.0000', $this->onHand());
        $this->assertSame('1000.0000', (string) $this->cost()->average_cost);
    }

    public function test_other_locations_and_branches_follow_their_own_rules(): void
    {
        $this->enter('50', '1000');

        // another branch has its own first opening balance and cost
        $town = $this->createBranch($this->company, ['name' => 'Town']);
        $doc = app(OpeningStockService::class)->saveDraft($this->company, null, ['branch_id' => $town->id, 'location_id' => $this->location($town, LocationType::SalesFloor)->id,
            'opening_date' => today()->toDateString()], [['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '10', 'unit_cost' => '900']], $this->owner);
        $this->assertSame('opening', $doc->lines()->sole()->line_type);
        app(OpeningStockService::class)->post($doc, $this->owner);
        $this->assertSame('10.0000', $this->onHand(branch: $town));
        $this->assertSame('900.0000', (string) $this->cost($town)->average_cost);
        $this->assertSame('50.0000', $this->onHand(), 'HQ unchanged.');

        // the main store of HQ after an additional stock-in at the floor: additional there too
        $this->enter('5', '1000');
        $store = app(OpeningStockService::class)->saveDraft($this->company, null, ['branch_id' => $this->hq->id, 'location_id' => $this->location($this->hq, LocationType::MainStore)->id,
            'opening_date' => today()->toDateString()], [['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '7', 'unit_cost' => '1000']], $this->owner);
        $this->assertSame('additional', $store->lines()->sole()->line_type);
        app(OpeningStockService::class)->post($store, $this->owner);
        $this->assertSame('7.0000', $this->onHand(type: LocationType::MainStore));
        $this->assertSame('62.0000', (string) $this->cost()->quantity);              // branch total 55 + 7
    }

    public function test_branch_permissions_apply(): void
    {
        $this->enter('50', '1000');
        $town = $this->createBranch($this->company, ['name' => 'Town']);
        $keeper = $this->addMember($this->company, SystemRole::StoreKeeper, [$town]);  // may enter stock, but not post it, and not for HQ

        $this->actingAsTenant($keeper, $this->company);
        $this->expectException(AuthorizationException::class);
        app(OpeningStockService::class)->saveDraft($this->company, null, ['branch_id' => $this->hq->id, 'location_id' => $this->location($this->hq, LocationType::SalesFloor)->id,
            'opening_date' => today()->toDateString()], [['product_id' => $this->soap->id, 'product_unit_id' => $this->baseUnitOf($this->soap)->id, 'quantity' => '30', 'unit_cost' => '1200']], $keeper);
    }
}
