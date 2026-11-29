<?php

namespace Tests\Feature\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\LocationType;
use App\Enums\StockAdjustmentStatus;
use App\Enums\SystemRole;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidDocumentStateException;
use App\Livewire\Inventory\AdjustmentIndex;
use App\Livewire\Inventory\StockIndex;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentLine;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Reports\Exports\StockOnHandReport;
use App\Services\Inventory\InventoryQueries;
use App\Services\Inventory\StockAdjustmentService;
use App\Services\Inventory\StockValuation;
use App\Services\Pos\Offline\OfflineCatalogue;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\ReadsPdf;
use Tests\TestCase;

/** Stock adjustments post directly: New adjustment -> Save & Post -> stock updated. No approval. */
class StockAdjustmentTest extends TestCase
{
    use CreatesInventory, CreatesPos, CreatesTenants, ReadsPdf, RefreshDatabase;

    protected bool $seed = true;

    /** Company with 48 pieces of Juice (cost 1000) in the receiving area. */
    private function stocked(): array
    {
        $company = $this->createCompany();
        $owner = $this->createOwner($company);
        $this->actingAsTenant($owner, $company);
        $juice = $this->makeProduct($company, $owner, ['name' => 'Juice']);
        $piece = $this->baseUnitOf($juice);
        $order = $this->approvedOrder($company, $this->headOffice($company), $this->makeSupplier($company), [[$juice, $piece, '48', '1000']], $owner);
        $grn = $this->receiveGoods($order, [['purchase_order_line_id' => $order->lines()->sole()->id, 'product_unit_id' => $piece->id, 'quantity' => '48']], $owner);

        return [$company, $owner, $juice, $piece, $grn->location];
    }

    private function line(Product $product, ProductUnit $unit, string $qty, ?string $direction = null): array
    {
        return ['product_id' => $product->id, 'product_unit_id' => $unit->id, 'quantity' => $qty, 'direction' => $direction];
    }

    public function test_authorised_staff_post_directly_and_stock_changes_at_once_with_a_full_audit_trail(): void
    {
        [$company, , $juice, $piece, $location] = $this->stocked();
        $keeper = $this->addMember($company, SystemRole::StoreKeeper, [$this->headOffice($company)]);
        $this->actingAsTenant($keeper, $company);

        $adjustment = app(StockAdjustmentService::class)->post($location, AdjustmentReason::Damaged, 'Crushed cartons in delivery', [$this->line($juice, $piece, '5')], $keeper);

        $this->assertSame(StockAdjustmentStatus::Posted, $adjustment->status);
        $this->assertSame('43.0000', $this->onHand($location, $juice), 'Stock changed immediately, no approval.');
        $this->assertSame($keeper->id, $adjustment->requested_by);
        $this->assertNull($adjustment->approved_by);
        $this->assertNotNull($adjustment->posted_at);
        $this->assertSame(AdjustmentReason::Damaged, $adjustment->reason);

        $line = StockAdjustmentLine::forCompany($company)->sole();
        $this->assertSame(['48.0000', '5.0000', '43.0000'], [$line->balance_before, $line->quantity_base, $line->balance_after]);
        $this->assertSame('1000.0000', $line->unit_cost_base);
        $movement = StockMovement::forCompany($company)->where('type', 'adjustment_out')->sole();
        $this->assertSame(['-5.0000', '1000.0000', $keeper->id, $adjustment->reference], [$movement->quantity, $movement->unit_cost, $movement->performed_by, $movement->reference]);
        $this->assertDatabaseHas('document_events', ['documentable_id' => $adjustment->id, 'event' => 'posted', 'user_id' => $keeper->id]);
    }

    public function test_increases_and_decreases_and_weighted_average_cost(): void
    {
        [$company, $owner, $juice, $piece, $location] = $this->stocked();
        $service = app(StockAdjustmentService::class);

        $service->post($location, AdjustmentReason::Found, 'Found behind shelf', [$this->line($juice, $piece, '3')], $owner);
        $this->assertSame('51.0000', $this->onHand($location, $juice));
        $this->assertSame('1000.0000', (string) $this->branchCost($this->headOffice($company), $juice)->average_cost, 'Found stock enters at the average cost: the average is unchanged.');

        $service->post($location, AdjustmentReason::CountCorrection, 'Monthly stock count', [$this->line($juice, $piece, '1', 'out')], $owner);
        $service->post($location, AdjustmentReason::CountCorrection, 'Recount', [$this->line($juice, $piece, '4', 'in')], $owner);
        $this->assertSame('54.0000', $this->onHand($location, $juice));
        $this->assertSame('54.0000', (string) $this->branchCost($this->headOffice($company), $juice)->quantity);
    }

    public function test_packaging_units_convert_to_base_units(): void
    {
        [$company, $owner, $juice, , $location] = $this->stocked();
        $carton = $this->packaging($juice, 'ctn', '12');

        app(StockAdjustmentService::class)->post($location, AdjustmentReason::Damaged, 'Wet carton', [$this->line($juice, $carton, '2')], $owner);

        $this->assertSame('24.0000', $this->onHand($location, $juice));
        $line = StockAdjustmentLine::forCompany($company)->sole();
        $this->assertSame(['2.0000', '24.0000'], [$line->quantity, $line->quantity_base]);
    }

    public function test_insufficient_stock_is_refused_and_nothing_is_saved(): void
    {
        [$company, $owner, $juice, $piece, $location] = $this->stocked();

        try {
            app(StockAdjustmentService::class)->post($location, AdjustmentReason::Expired, 'Expired stock', [$this->line($juice, $piece, '49')], $owner);
            $this->fail('Negative stock allowed.');
        } catch (InsufficientStockException) {
        }

        $this->assertSame('48.0000', $this->onHand($location, $juice));
        $this->assertSame(0, StockAdjustment::forCompany($company)->count(), 'Rolled back completely: no half-posted document.');
    }

    public function test_direction_must_match_reason_and_an_explanation_is_required(): void
    {
        [, $owner, $juice, $piece, $location] = $this->stocked();
        $service = app(StockAdjustmentService::class);

        foreach ([
            fn () => $service->post($location, AdjustmentReason::Damaged, 'x', [$this->line($juice, $piece, '1', 'in')], $owner),
            fn () => $service->post($location, AdjustmentReason::Damaged, '   ', [$this->line($juice, $piece, '1')], $owner),
            fn () => $service->post($location, AdjustmentReason::CountCorrection, 'count', [$this->line($juice, $piece, '1')], $owner),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Invalid adjustment accepted.');
            } catch (BusinessRuleException) {
            }
        }
        $this->assertSame('48.0000', $this->onHand($location, $juice));
    }

    public function test_unauthorised_staff_cannot_post(): void
    {
        [$company, , $juice, $piece, $location] = $this->stocked();
        $hq = $this->headOffice($company);
        $service = app(StockAdjustmentService::class);

        foreach ([SystemRole::Cashier, SystemRole::Supervisor, SystemRole::Accountant, SystemRole::Auditor] as $role) {
            $user = $this->addMember($company, $role, [$hq]);
            $this->actingAsTenant($user, $company);
            try {
                $service->post($location, AdjustmentReason::Damaged, 'x', [$this->line($juice, $piece, '1')], $user);
                $this->fail($role->value.' posted an adjustment.');
            } catch (AuthorizationException) {
            }
            $this->actingAsTenant($user, $company);
            $canView = $user->can('inventory.view');               // read before Livewire resets the test context
            $page = Livewire::test(AdjustmentIndex::class);
            $canView
                ? $page->assertDontSee('data-new-adjustment', false)->call('create')->assertForbidden()
                : $page->assertForbidden();
        }

        // a store keeper of ANOTHER branch cannot adjust this branch's stock
        $town = $this->createBranch($company, ['name' => 'Town']);
        $keeper = $this->addMember($company, SystemRole::StoreKeeper, [$town]);
        $this->actingAsTenant($keeper, $company);
        $this->expectException(AuthorizationException::class);
        try {
            $service->post($location, AdjustmentReason::Damaged, 'x', [$this->line($juice, $piece, '1')], $keeper);
        } finally {
            $this->assertSame('48.0000', $this->onHand($location, $juice));
        }
    }

    public function test_double_submission_posts_once(): void
    {
        [$company, $owner, $juice, $piece, $location] = $this->stocked();
        $service = app(StockAdjustmentService::class);
        $key = (string) Str::uuid();

        $first = $service->post($location, AdjustmentReason::Damaged, 'Broken', [$this->line($juice, $piece, '2')], $owner, $key);
        $again = $service->post($location, AdjustmentReason::Damaged, 'Broken', [$this->line($juice, $piece, '2')], $owner, $key);

        $this->assertSame($first->id, $again->id);
        $this->assertSame('46.0000', $this->onHand($location, $juice));
        $this->assertSame(1, StockMovement::forCompany($company)->where('type', 'adjustment_out')->count());

        // the page: one key per opened form; posting closes the form, a second click finds nothing to post
        $this->actingAsTenant($owner, $company);
        $page = Livewire::test(AdjustmentIndex::class)->call('create')
            ->set('location', $location->uuid)->set('reason', 'damaged')->set('notes', 'Dropped')
            ->set('lines', [['product_id' => $juice->id, 'product_unit_id' => $piece->id, 'quantity' => '1', 'direction' => '', 'batch_id' => '']]);
        $submission = $page->get('submission');
        $page->call('post')->assertHasNoErrors()->assertSet('showForm', false);
        $page->set('submission', $submission)->call('post')->assertHasErrors('lines');
        $this->assertSame('45.0000', $this->onHand($location, $juice));
    }

    public function test_save_and_post_on_the_page_shows_the_difference_then_updates_stock(): void
    {
        [$company, $owner, $juice, $piece, $location] = $this->stocked();

        $page = Livewire::test(AdjustmentIndex::class)
            ->assertSee('New adjustment')->assertSee('View history')
            ->assertDontSee('Submit for approval')->assertDontSee('Approve &amp; post', false)->assertDontSee('Rejection reason')
            ->assertDontSee('wire:click="approve', false)->assertDontSee('wire:click="reject', false)->assertDontSee('Pending approval')
            ->call('create')
            ->set('location', $location->uuid)->set('reason', 'found')->set('notes', 'Found in back store')
            ->set('lines', [['product_id' => $juice->id, 'product_unit_id' => $piece->id, 'quantity' => '6', 'direction' => '', 'batch_id' => '']])
            ->assertSee('Now: 48')->assertSee('Change: +6')->assertSee('After: 54 Piece')
            ->assertSee('Save & Post');

        $page->call('post')->assertHasNoErrors()->assertSet('showForm', false)->assertSee('Stock updated.');
        $this->assertSame('54.0000', $this->onHand($location, $juice));

        // a decrease that would go negative is flagged before posting and refused when posting
        $this->actingAsTenant($owner, $company);
        Livewire::test(AdjustmentIndex::class)->call('create')
            ->set('location', $location->uuid)->set('reason', 'lost')->set('notes', 'Missing')
            ->set('lines', [['product_id' => $juice->id, 'product_unit_id' => $piece->id, 'quantity' => '60', 'direction' => '', 'batch_id' => '']])
            ->assertSee('Not enough stock');

        // details: reason, who posted, before / change / after
        $this->actingAsTenant($owner, $company);
        Livewire::test(AdjustmentIndex::class)
            ->assertSee('View details')->assertSee('Found goods')->assertSee('Posted by '.$owner->name)
            ->assertSeeInOrder(['Before', 'Change', 'After', '48', '+6', '54']);
    }

    public function test_historical_adjustments_are_kept_and_old_pending_ones_are_never_posted_automatically(): void
    {
        [$company, $owner, $juice, $piece, $location] = $this->stocked();
        $keeper = $this->addMember($company, SystemRole::StoreKeeper, [$this->headOffice($company)]);
        $old = fn (StockAdjustmentStatus $status, string $ref, array $extra = []) => $this->legacy($company, $location, $juice, $piece, $keeper, $status, $ref, $extra);
        $approved = $old(StockAdjustmentStatus::Posted, 'ADJ-OLD-1', ['approved_by' => $owner->id, 'approved_at' => now(), 'posted_at' => now()]);
        $rejected = $old(StockAdjustmentStatus::Rejected, 'ADJ-OLD-2', ['rejected_by' => $owner->id, 'rejected_at' => now(), 'rejection_reason' => 'Found it']);
        $pending = $old(StockAdjustmentStatus::PendingApproval, 'ADJ-OLD-3');
        $pending2 = $old(StockAdjustmentStatus::PendingApproval, 'ADJ-OLD-4');
        $snapshot = fn () => StockAdjustment::forCompany($company)->orderBy('id')->get(['id', 'status', 'approved_by', 'rejected_by', 'rejection_reason'])->toArray();
        $before = $snapshot();

        // a new direct adjustment does not touch the old ones
        app(StockAdjustmentService::class)->post($location, AdjustmentReason::Damaged, 'New', [$this->line($juice, $piece, '1')], $owner);
        $this->assertSame($before, array_slice($snapshot(), 0, 4));
        $this->assertSame('47.0000', $this->onHand($location, $juice), 'The old pending adjustments never changed stock.');

        $this->actingAsTenant($owner, $company);
        Livewire::test(AdjustmentIndex::class)
            ->assertSee('2 adjustments from the old approval process were never posted')
            ->assertSee('Not posted (old workflow)')->assertSee('Rejected (old workflow)')
            ->assertSee('Posted by '.$owner->name)                       // the old approver is shown as the poster
            ->assertSee('Post now')->assertSee('Cancel adjustment')->assertDontSee('Approve &amp; post');

        // explicit choices only: post one (uses today's stock), cancel the other (stock untouched)
        $this->actingAsTenant($owner, $company);
        $posted = app(StockAdjustmentService::class)->postPending($pending, $owner);
        $this->assertSame(StockAdjustmentStatus::Posted, $posted->status);
        $this->assertSame('44.0000', $this->onHand($location, $juice));   // 47 - 3
        $cancelled = app(StockAdjustmentService::class)->cancelPending($pending2, $owner, 'Duplicate request');
        $this->assertSame(StockAdjustmentStatus::Cancelled, $cancelled->status);
        $this->assertSame('44.0000', $this->onHand($location, $juice));
        $this->assertSame(StockAdjustmentStatus::Posted, $approved->fresh()->status);
        $this->assertSame($owner->id, $approved->fresh()->approved_by);
        $this->assertSame('Found it', $rejected->fresh()->rejection_reason);

        // posted adjustments are immutable: neither can be posted or cancelled again
        foreach ([fn () => app(StockAdjustmentService::class)->postPending($posted, $owner), fn () => app(StockAdjustmentService::class)->cancelPending($approved, $owner, 'x')] as $attempt) {
            try {
                $attempt();
                $this->fail('A finished adjustment was changed.');
            } catch (InvalidDocumentStateException) {
            }
        }
        $this->assertSame('44.0000', $this->onHand($location, $juice));
    }

    /** A record as the former approval workflow left it (direct rows: the old code path no longer exists). */
    private function legacy(Company $company, StockLocation $location, Product $product, ProductUnit $unit, User $requester, StockAdjustmentStatus $status, string $ref, array $extra): StockAdjustment
    {
        $adjustment = new StockAdjustment;
        $adjustment->forceFill(['company_id' => $company->id, 'branch_id' => $location->branch_id, 'location_id' => $location->id, 'reference' => $ref,
            'reason' => AdjustmentReason::Damaged, 'status' => $status, 'notes' => 'Old workflow', 'requested_by' => $requester->id, 'submitted_at' => now()] + $extra)->save();
        (new StockAdjustmentLine)->forceFill(['company_id' => $company->id, 'stock_adjustment_id' => $adjustment->id, 'product_id' => $product->id,
            'product_unit_id' => $unit->id, 'direction' => 'out', 'conversion_factor' => 1, 'quantity' => 3, 'quantity_base' => 3])->save();

        return $adjustment;
    }

    public function test_reports_and_pdfs_show_the_adjusted_balances(): void
    {
        [$company, $owner, $juice, $piece, $location] = $this->stocked();
        app(StockAdjustmentService::class)->post($location, AdjustmentReason::Damaged, 'Broken', [$this->line($juice, $piece, '8')], $owner);
        app(StockAdjustmentService::class)->post($location, AdjustmentReason::Found, 'Found', [$this->line($juice, $piece, '2')], $owner);
        $hq = $this->headOffice($company);

        $t = app(StockValuation::class)->totals($company, $hq, StockOnHandReport::filtersFrom([]));
        $this->assertSame('42000.00', $t['buying_value']);                // (48 - 8 + 2) x 1000
        $this->assertSame('42.0000', (string) $this->branchCost($hq, $juice)->quantity);
        Livewire::test(StockIndex::class)->call('loadValuation')->assertSee('42 Piece')->assertSee('42,000.00');

        $get = fn (string $report) => $this->pdfText($this->actingAs($owner)->withSession([TenantResolver::SESSION_COMPANY => $company->id])
            ->get(route('reports.pdf', ['report' => $report]))->assertOk()->getContent());
        $this->assertStringContainsString('42,000.00', $get('stock'));
        $adjustments = $get('adjustments');
        $this->assertStringContainsString('Damaged goods', $adjustments);
        $this->assertStringContainsString('-8,000.00', $adjustments);
        $this->assertStringContainsString('Posted by', $adjustments);
        $movements = $get('movements');
        $this->assertStringContainsString('-8 Piece', $movements);
        $this->assertStringContainsString('+2 Piece', $movements);
    }

    public function test_offline_pos_stock_snapshot_and_dashboard_follow_adjustments(): void
    {
        [$company, $owner, $juice, $piece] = $this->stocked();
        $hq = $this->headOffice($company);
        $floor = $this->location($hq, LocationType::SalesFloor);
        app(StockAdjustmentService::class)->post($floor, AdjustmentReason::Found, 'Found on the floor', [$this->line($juice, $piece, '9')], $owner);
        $device = $this->device($hq);
        $catalogue = app(OfflineCatalogue::class);
        $version = $catalogue->stockVersion($company, $device);

        app(StockAdjustmentService::class)->post($floor, AdjustmentReason::Damaged, 'Broken', [$this->line($juice, $piece, '4')], $owner);

        $this->assertNotSame($version, $catalogue->stockVersion($company, $device), 'Tills see that stock changed.');
        $stock = collect($catalogue->stockPage($company, $hq, $device)['stock'])->firstWhere(0, $juice->id);
        $this->assertSame('5', $stock[1]);                                 // the selling location: 9 found - 4 broken
        $this->assertSame('53000.00', app(InventoryQueries::class)->valuation($hq)['on_hand_value']);   // (48 + 5) x 1000
    }

    public function test_tenant_isolation(): void
    {
        [$company, , $juice, $piece, $location] = $this->stocked();
        app(TenantContext::class)->clear();
        $other = $this->createCompany();
        $rival = $this->createOwner($other);
        $this->actingAsTenant($rival, $other);

        // another company's location / product are never reachable
        try {
            app(StockAdjustmentService::class)->post(StockLocation::withoutTenancy()->findOrFail($location->id), AdjustmentReason::Damaged, 'x', [$this->line($juice, $piece, '1')], $rival);
            $this->fail('Cross-company adjustment accepted.');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\Error::class, $e);
        }
        Livewire::test(AdjustmentIndex::class)->call('create')->set('location', $location->uuid)->set('notes', 'x')
            ->set('lines', [['product_id' => $juice->id, 'product_unit_id' => $piece->id, 'quantity' => '1', 'direction' => '', 'batch_id' => '']])
            ->call('post')->assertHasErrors('location');
        $this->assertSame('48.0000', $this->onHand($location, $juice));
        $this->assertSame(0, DB::table('stock_adjustments')->where('company_id', $other->id)->count());
    }

    public function test_page_is_responsive(): void
    {
        [, $owner, $juice, $piece, $location] = $this->stocked();
        app(StockAdjustmentService::class)->post($location, AdjustmentReason::Damaged, 'x', [$this->line($juice, $piece, '1')], $owner);
        Livewire::test(AdjustmentIndex::class)->call('create')
            ->assertSee('md:grid-cols-2', false)                          // one column on phones, two from md up
            ->assertSee('flex-col gap-3 sm:flex-row', false)             // full-width buttons on phones
            ->assertSee('overflow-x-auto', false);                         // details tables scroll inside their card
    }

    public function test_location_must_belong_to_the_current_branch(): void
    {
        [$company, $owner, $juice, $piece] = $this->stocked();
        $town = $this->createBranch($company, ['name' => 'Town']);
        $townStore = $this->location($town, LocationType::MainStore);

        Livewire::test(AdjustmentIndex::class)->call('create')->set('location', $townStore->uuid)->set('notes', 'x')
            ->set('lines', [['product_id' => $juice->id, 'product_unit_id' => $piece->id, 'quantity' => '1', 'direction' => '', 'batch_id' => '']])
            ->call('post')->assertHasErrors('location');
        $this->assertSame(0, StockAdjustment::forCompany($company)->count());
    }
}
