<?php

namespace App\Livewire\Inventory;

use App\Enums\OpeningStockStatus;
use App\Livewire\Concerns\InteractsWithTenant;
use App\Reports\Exports\OpeningStockReport;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Opening-stock history for the branches the user may access. */
#[Layout('components.layouts.tenant')]
#[Title('Opening stock')]
class OpeningStockIndex extends Component
{
    use InteractsWithTenant, WithPagination;

    #[Url]
    public string $status = '';

    #[Url]
    public string $branch = '';

    #[Url]
    public string $search = '';

    public function mount(): void
    {
        $this->authorize('inventory.view');
    }

    public function updating(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $branches = $this->accessibleBranches();
        $ids = $this->branch === '' ? $branches->pluck('id')->all() : $branches->where('uuid', $this->branch)->pluck('id')->values()->all();
        $scope = OpeningStockReport::scope($ids);

        return view('livewire.inventory.opening-stock-index', [
            'documents' => OpeningStockReport::query($scope, ['status' => $this->status, 'search' => $this->search])
                ->with(['branch:id,name', 'location:id,name', 'creator:id,name', 'poster:id,name'])
                ->paginate(20),
            'pdf' => ['status' => $this->status, 'branch' => $this->branch, 'search' => $this->search],
            'totals' => [
                'posted_value' => (string) (clone $scope)->where('status', OpeningStockStatus::Posted->value)->sum('total_value'),
                'posted' => (clone $scope)->where('status', OpeningStockStatus::Posted->value)->count(),
                'drafts' => (clone $scope)->where('status', OpeningStockStatus::Draft->value)->count(),
            ],
            'branches' => $branches,
            'statuses' => OpeningStockStatus::cases(),
            'currency' => $this->company()->currency,
            'canManage' => auth()->user()->can('inventory.opening.manage'),
        ]);
    }
}
