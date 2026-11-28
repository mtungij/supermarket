<?php

namespace App\Livewire\Sales;

use App\Exceptions\BusinessRuleException;
use App\Livewire\Concerns\InteractsWithTenant;
use App\Models\DocumentEvent;
use App\Models\PosOfflineSubmission;
use App\Models\Product;
use App\Services\Pos\Offline\OfflineReviewService;
use App\Services\Pos\PosCatalog;
use App\Services\Pos\PosRegisterResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Offline sales the server could not post by itself (needs review /
 * rejected), plus history. Branch-scoped; actions are authorised, locked and
 * audited in OfflineReviewService. Nothing here edits what was charged.
 */
#[Layout('components.layouts.tenant')]
#[Title('Offline sales review')]
class OfflineReview extends Component
{
    use InteractsWithTenant, WithFileUploads, WithPagination;

    #[Url]
    public string $status = 'open';

    #[Url(as: 'sale')]
    public string $selected = '';

    public string $notes = '';

    public string $outcome = '';

    public string $confirmAmount = '';

    public $importFile = null;

    public array $importResults = [];

    public function mount(): void
    {
        $this->authorize('sales.void');
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    private function branchIds(): array
    {
        return $this->accessibleBranches()->pluck('id')->all();
    }

    private function submission(): ?PosOfflineSubmission
    {
        return $this->selected === '' ? null
            : PosOfflineSubmission::query()->whereIn('branch_id', $this->branchIds())->where('uuid', $this->selected)->first();
    }

    public function select(string $uuid): void
    {
        $this->selected = $uuid;
        $this->reset('notes', 'outcome', 'confirmAmount');
        $this->resetErrorBag();
    }

    private function act(callable $fn, string $done): void
    {
        $this->resetErrorBag();
        $sub = $this->submission() ?? abort(404);
        try {
            $result = $fn(app(OfflineReviewService::class), $sub);
            session()->flash('status', $result->status === PosOfflineSubmission::SYNCED
                ? __('Recorded as sale :ref.', ['ref' => $result->sale?->sale_number ?? $result->fresh()->sale?->sale_number])
                : ($result->status === PosOfflineSubmission::CLOSED ? $done : __('Still needs review: :reasons', ['reasons' => collect($result->reasons)->pluck('message')->join(' ')])));
            $this->reset('notes', 'outcome', 'confirmAmount');
        } catch (BusinessRuleException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError(in_array($field, ['notes', 'outcome', 'confirmAmount'], true) ? $field : 'action', $messages[0]);
            }
        } catch (AuthorizationException $e) {
            $this->addError('action', $e->getMessage() ?: __('You are not allowed to do this.'));
        }
    }

    public function retry(): void
    {
        $this->act(fn ($svc, $sub) => $svc->retry($sub, $this->actor()), '');
    }

    public function postAsCharged(): void
    {
        $this->act(fn ($svc, $sub) => $svc->postAsCharged($sub, $this->actor(), $this->notes), '');
    }

    public function close(): void
    {
        $this->act(fn ($svc, $sub) => $svc->close($sub, $this->actor(), $this->outcome, $this->notes, $this->confirmAmount), __('Closed without posting. The cash outcome is recorded.'));
    }

    public function import(OfflineReviewService $review): void
    {
        $this->validate(['importFile' => ['required', 'file', 'max:5120', 'mimetypes:application/json,text/plain']]);
        $data = json_decode((string) file_get_contents($this->importFile->getRealPath()), true);
        if (! is_array($data) || ! isset($data['sales'])) {
            $this->addError('importFile', __('This is not an offline sales export file.'));

            return;
        }
        $this->importResults = $review->import($this->company(), $this->actor(), $data);
        $this->reset('importFile');
    }

    public function render(PosCatalog $catalog, PosRegisterResolver $registers): View
    {
        $ids = $this->branchIds();
        $base = PosOfflineSubmission::query()->whereIn('branch_id', $ids);
        $filter = match ($this->status) {
            'synced' => [PosOfflineSubmission::SYNCED],
            'closed' => [PosOfflineSubmission::CLOSED],
            'all' => null,
            default => [PosOfflineSubmission::NEEDS_REVIEW, PosOfflineSubmission::REJECTED],
        };
        $counts = (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $sub = $this->submission();
        $stock = [];
        $events = collect();
        if ($sub !== null) {
            $device = $sub->device;
            $location = $device ? $registers->sellingLocation($sub->branch, $device) : null;
            foreach ($sub->payload['lines'] ?? [] as $l) {
                $stock[$l['product_id']] ??= $location ? $catalog->available($location, (int) $l['product_id']) : null;
            }
            $events = DocumentEvent::query()->withoutGlobalScopes()->where('company_id', $sub->company_id)
                ->where('documentable_type', $sub->getMorphClass())->where('documentable_id', $sub->id)->with('user:id,name')->orderBy('id')->get();
        }

        return view('livewire.sales.offline-review', [
            'rows' => (clone $base)->when($filter, fn ($q) => $q->whereIn('status', $filter))->with(['device:id,name', 'cashier:id,name', 'branch:id,name', 'sale:id,uuid,sale_number'])
                ->latest('transacted_at')->latest('id')->paginate(20),
            'counts' => $counts,
            // cash taken offline that was never recorded as a sale: must match what was handed in to the cash office
            'unposted' => (clone $base)->where('status', PosOfflineSubmission::CLOSED)->where('resolution', 'cash_retained')
                ->selectRaw('count(*) as n, coalesce(sum(cast(total as decimal(15,2))), 0) as amount')->first(),
            'sub' => $sub?->load(['device:id,name,status', 'cashier:id,name', 'branch:id,name', 'sale:id,uuid,sale_number,sold_at', 'resolver:id,name', 'grant']),
            'stock' => $stock,
            'events' => $events,
            'currency' => $this->company()->currency,
            'canPriceOverride' => $this->actor()->can('products.prices.manage'),
            'unitNames' => $sub ? Product::query()->whereIn('id', array_column($sub->payload['lines'] ?? [], 'product_id'))->with('baseUnit:id,name')->get()->mapWithKeys(fn ($p) => [$p->id => $p->baseUnit?->name])->all() : [],
        ]);
    }
}
