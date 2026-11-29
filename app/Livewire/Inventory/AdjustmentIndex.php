<?php

namespace App\Livewire\Inventory;

use App\Enums\AdjustmentDirection;
use App\Enums\AdjustmentReason;
use App\Enums\StockAdjustmentStatus;
use App\Livewire\Concerns\InteractsWithTenant;
use App\Livewire\Concerns\PicksProducts;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockAdjustment;
use App\Models\StockBalance;
use App\Models\StockBatch;
use App\Models\StockLocation;
use App\Reports\Exports\StockAdjustmentsReport;
use App\Services\Inventory\StockAdjustmentService;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Stock adjustments for the current branch: New adjustment -> Save & Post ->
 * stock updated at once (StockAdjustmentService::post, inventory.adjust).
 * No approval step. Adjustments left pending by the former approval workflow
 * are listed for an explicit Post or Cancel; they are never posted automatically.
 */
#[Layout('components.layouts.tenant')]
#[Title('Stock adjustments')]
class AdjustmentIndex extends Component
{
    use InteractsWithTenant, PicksProducts, WithPagination;

    #[Url]
    public string $status = '';

    public bool $showForm = false;

    public string $location = '';

    public string $reason = 'damaged';

    public string $notes = '';

    public array $lines = [];

    /** One key per opened form: a double click or a retried request posts once. */
    public string $submission = '';

    public string $cancellation = '';

    public function mount(): void
    {
        $this->authorize('inventory.view');
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function create(): void
    {
        $this->authorize('inventory.adjust');
        $this->reset(['location', 'notes', 'lines']);
        $this->reason = 'damaged';
        $this->submission = (string) Str::uuid();
        $this->reset(['scan', 'scanMessage']);
        $this->resetErrorBag();
        $this->showForm = true;
        $this->dispatch('scan-focus');
    }

    protected function newLine(Product $product, ProductUnit $unit): array
    {
        return ['product_id' => $product->id, 'product_unit_id' => $unit->id, 'direction' => '', 'batch_id' => ''];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    /** Save & Post: the adjustment and its stock movements in one transaction. */
    public function post(StockAdjustmentService $service): void
    {
        $this->authorize('inventory.adjust');
        $this->validate([
            'location' => ['required', 'uuid'],
            'reason' => ['required', Rule::enum(AdjustmentReason::class)],
            'notes' => ['required', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.quantity' => ['required', 'string', 'max:20'],
            'lines.*.product_unit_id' => ['required', 'integer'],
            'lines.*.direction' => ['nullable', 'in:in,out'],
            'lines.*.batch_id' => ['nullable', 'integer'],
        ]);

        $location = $this->locationModel();
        if ($location === null) {
            $this->addError('location', __('Select a location in the current branch.'));

            return;
        }

        $adjustment = $service->post($location, AdjustmentReason::from($this->reason), $this->notes, array_map(fn ($l) => [
            'product_id' => $l['product_id'], 'product_unit_id' => $l['product_unit_id'], 'quantity' => $l['quantity'],
            'direction' => $l['direction'] ?: null, 'batch_id' => $l['batch_id'] ?: null,
        ], $this->lines), $this->actor(), $this->submission ?: null);

        $this->showForm = false;
        $this->reset(['lines', 'notes', 'submission']);
        session()->flash('status', __('Adjustment :ref posted. Stock updated.', ['ref' => $adjustment->reference]));
    }

    /** Old-workflow pending adjustment: post it now (explicit, never automatic). */
    public function postPending(string $uuid, StockAdjustmentService $service): void
    {
        $this->authorize('inventory.adjust');
        $adjustment = $service->postPending($this->find($uuid), $this->actor());
        session()->flash('status', __('Adjustment :ref posted. Stock updated.', ['ref' => $adjustment->reference]));
    }

    /** Old-workflow pending adjustment that should not change stock: cancel it with a reason. */
    public function cancelPending(string $uuid, StockAdjustmentService $service): void
    {
        $this->authorize('inventory.adjust');
        $this->validate(['cancellation' => ['required', 'string', 'max:255']]);
        $adjustment = $service->cancelPending($this->find($uuid), $this->actor(), $this->cancellation);
        $this->cancellation = '';
        session()->flash('status', __('Adjustment :ref cancelled. Stock was not changed.', ['ref' => $adjustment->reference]));
    }

    private function find(string $uuid): StockAdjustment
    {
        $adjustment = StockAdjustment::query()->where('uuid', $uuid)->firstOrFail();
        $this->ensureBranchAccess($adjustment->branch_id);

        return $adjustment;
    }

    private function locationModel(): ?StockLocation
    {
        return $this->location === '' ? null
            : StockLocation::query()->where('uuid', $this->location)->where('branch_id', $this->currentBranch()->id)->where('is_active', true)->first();
    }

    /**
     * Review before posting: per line the current balance at the chosen location
     * (and batch), the change in base units and the balance after. Display only:
     * the server recalculates and re-checks everything when posting.
     *
     * @return array<int, array{before: ?string, change: ?string, after: ?string, unit: string, short: bool}>
     */
    private function preview(): array
    {
        $location = $this->locationModel();
        $reason = AdjustmentReason::tryFrom($this->reason);
        $out = [];
        foreach ($this->lines as $i => $line) {
            $product = Product::query()->with('baseUnit:id,name')->find($line['product_id']);
            $unit = ProductUnit::query()->where('product_id', $line['product_id'])->find($line['product_unit_id']);
            $qty = str_replace(',', '', (string) ($line['quantity'] ?? ''));
            $allowed = $reason?->allowedDirections() ?? [];
            $direction = AdjustmentDirection::tryFrom((string) ($line['direction'] ?? '')) ?? (count($allowed) === 1 ? $allowed[0] : null);
            $before = $location && $product ? (string) (StockBalance::query()->where('location_id', $location->id)->where('product_id', $product->id)
                ->when($line['batch_id'] ?? '', fn ($q, $b) => $q->where('batch_id', (int) $b))->sum('quantity') ?: '0') : null;
            $change = ($unit && Decimal::isValid($qty) && Decimal::isPositive($qty) && $direction)
                ? Decimal::round(Decimal::mul($qty, (string) $unit->factor), Decimal::QTY) : null;
            $signed = $change === null ? null : ($direction === AdjustmentDirection::Out ? Decimal::neg($change) : $change);
            $after = ($before !== null && $signed !== null) ? Decimal::round(Decimal::add($before, $signed), Decimal::QTY) : null;
            $out[$i] = ['before' => $before, 'change' => $signed, 'after' => $after, 'unit' => (string) $product?->baseUnit?->name,
                'short' => $after !== null && Decimal::isNegative($after)];
        }

        return $out;
    }

    /** Batches with stock for a product in the current branch. */
    public function batchesFor(int $productId): Collection
    {
        return StockBatch::query()->where('product_id', $productId)->orderBy('expires_on')->get(['id', 'batch_number', 'expires_on']);
    }

    public function render(): View
    {
        $branch = $this->currentBranch();

        return view('livewire.inventory.adjustment-index', [
            'branch' => $branch,
            'adjustments' => StockAdjustmentsReport::query($branch->id, ['status' => $this->status])
                ->with(['location:id,name', 'requester:id,name', 'approver:id,name', 'lines.product:id,name,base_unit_id', 'lines.product.baseUnit:id,name', 'lines.batch:id,batch_number'])
                ->paginate(15),
            'pendingOld' => StockAdjustment::query()->where('branch_id', $branch->id)->where('status', StockAdjustmentStatus::PendingApproval->value)->count(),
            'pdf' => ['status' => $this->status],
            'locations' => StockLocation::query()->where('branch_id', $branch->id)->where('is_active', true)->orderBy('name')->get(['uuid', 'name']),
            'reasons' => AdjustmentReason::cases(),
            'statuses' => StockAdjustmentStatus::filterable(),
            'products' => Product::query()->whereIn('id', array_column($this->lines, 'product_id'))->get()->keyBy('id'),
            'preview' => $this->showForm ? $this->preview() : [],
            'results' => $this->productResults(),
            'canAdjust' => auth()->user()->can('inventory.adjust'),
            'tz' => $this->company()->timezone ?: config('app.timezone'),
        ]);
    }
}
