<?php

namespace Tests\Feature\Pos;

use App\Enums\SystemRole;
use App\Livewire\Sales\OfflineReview;
use App\Models\Company;
use App\Models\PosDevice;
use App\Models\PosOfflineSubmission;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Concerns\CreatesInventory;
use Tests\Concerns\CreatesOfflineSales;
use Tests\Concerns\CreatesPos;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class OfflineReviewPageTest extends TestCase
{
    use CreatesInventory, CreatesOfflineSales, CreatesPos, CreatesTenants, RefreshDatabase;

    protected bool $seed = true;

    private Company $company;

    private User $owner;

    private PosDevice $till;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->owner = $this->createOwner($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        $soap = $this->makeProduct($this->company, $this->owner, ['name' => 'FAMILY SOAP', 'selling_price' => '2500']);
        $this->packaging($soap, 'ctn', '24');
        $this->stock($this->company, $this->owner, $soap, '10', '1000');
        $this->till = $this->device($this->headOffice($this->company));
        $this->secret = $this->provisionOffline($this->till, $this->owner);
    }

    /** An offline sale of 2 cartons (48 pieces) while only 10 are on the floor: needs review. */
    private function shortSale(): array
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Carton', '2']], '120000');
        $this->syncSales($this->owner, $this->till, $this->secret, [$sale])->assertJsonPath('results.0.status', 'needs_review');
        $this->actingAsTenant($this->owner, $this->company);

        return $sale;
    }

    public function test_page_is_for_managers_only_and_branch_scoped(): void
    {
        $sale = $this->shortSale();
        $this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])->get(route('sales.offline-review'))
            ->assertOk()->assertSee($sale['local_ref'])->assertSee('Offline sales review');

        $cashier = $this->addMember($this->company, SystemRole::Cashier, [$this->headOffice($this->company)]);
        $this->actingAs($cashier)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])->get(route('sales.offline-review'))->assertForbidden();

        // a supervisor of another branch sees nothing, even with the uuid in the URL
        $mbezi = $this->createBranch($this->company, ['name' => 'Mbezi']);
        $super = $this->addMember($this->company, SystemRole::Supervisor, [$mbezi]);
        $uuid = PosOfflineSubmission::forCompany($this->company)->sole()->uuid;
        $this->actingAsTenant($super, $this->company);
        Livewire::withQueryParams(['sale' => $uuid])->test(OfflineReview::class)
            ->assertDontSee($sale['local_ref'])->assertSee('No offline sales need action.')->assertSee('Select an offline sale');
    }

    public function test_manager_sees_reasons_and_stock_then_records_after_stock_arrives(): void
    {
        $sale = $this->shortSale();
        $uuid = PosOfflineSubmission::forCompany($this->company)->sole()->uuid;

        $page = Livewire::test(OfflineReview::class)->call('select', $uuid)
            ->assertSee('Why it was not recorded automatically')->assertSee('Not enough FAMILY SOAP')
            ->assertSeeHtml('data-reason="insufficient_stock"')->assertSee('120,000.00')->assertSee('Unchanged since received');

        // approving does not bypass stock
        $page->set('notes', 'Customer paid in cash')->call('postAsCharged')->assertSee('Still needs review');
        $this->assertSame(0, Sale::forCompany($this->company)->count());

        $this->actingAsTenant($this->owner, $this->company);                     // context is lost after Livewire calls
        $this->stock($this->company, $this->owner, Product::forCompany($this->company)->sole(), '50', '1000');
        $this->actingAsTenant($this->owner, $this->company);
        $page->call('retry')->assertHasNoErrors();
        $posted = Sale::forCompany($this->company)->sole();
        $this->assertSame([$sale['local_ref'], '120000.00'], [$posted->offline_local_ref, $posted->total]);
        $page->assertSee($posted->sale_number);

        // the official receipt names the offline reference and says it was recorded later
        $this->actingAs($this->owner)->withSession([TenantResolver::SESSION_COMPANY => $this->company->id])->get(route('sales.receipt', $posted))
            ->assertOk()->assertSee('Offline ref')->assertSee($sale['local_ref'])->assertSee('Sold offline, recorded');
    }

    public function test_closing_records_the_cash_outcome_and_needs_a_typed_total(): void
    {
        $this->shortSale();
        $uuid = PosOfflineSubmission::forCompany($this->company)->sole()->uuid;
        $page = Livewire::test(OfflineReview::class)->call('select', $uuid);
        $page->set('outcome', 'refunded')->set('notes', 'Customer brought the goods back')->set('confirmAmount', '100')->call('close')->assertHasErrors('confirmAmount');
        $page->set('confirmAmount', '120,000.00')->call('close')->assertHasNoErrors()->assertSee('Closed without posting');
        $sub = PosOfflineSubmission::forCompany($this->company)->sole();
        $this->assertSame([PosOfflineSubmission::CLOSED, 'refunded', $this->owner->id], [$sub->status, $sub->resolution, $sub->resolved_by]);
        $this->assertContains('closed_refunded', $sub->events()->pluck('event')->all());
        $this->assertSame(0, Sale::forCompany($this->company)->count());
        Livewire::test(OfflineReview::class)->set('status', 'closed')->assertSee($sub->local_ref);
    }

    public function test_import_of_an_exported_file_enters_the_review_queue(): void
    {
        $sale = $this->offlineSale($this->till, $this->owner, [['FAMILY SOAP', 'Piece', '1']], '2500');
        $this->actingAsTenant($this->owner, $this->company);
        $file = UploadedFile::fake()->createWithContent('export.json', json_encode(['device' => $this->till->uuid, 'sales' => [['sale' => $sale, 'checksum' => null, 'status' => 'pending']]]));
        Livewire::test(OfflineReview::class)->set('importFile', $file)->call('import')->assertHasNoErrors()->assertSee($sale['local_ref'].': Needs review');
        $this->assertSame([PosOfflineSubmission::NEEDS_REVIEW, 'manual_import'], [PosOfflineSubmission::forCompany($this->company)->sole()->status, PosOfflineSubmission::forCompany($this->company)->sole()->reasons[0]['code']]);
    }
}
