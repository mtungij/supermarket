<?php

namespace App\Livewire\Purchasing;

use App\Livewire\Concerns\InteractsWithTenant;
use App\Reports\Exports\GoodsReceiptsReport;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.tenant')]
#[Title('Goods received')]
class GoodsReceiptIndex extends Component
{
    use InteractsWithTenant, WithPagination;

    #[Url]
    public string $search = '';

    public function mount(): void
    {
        $this->authorize('purchases.view');
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        return view('livewire.purchasing.goods-receipt-index', [
            'receipts' => GoodsReceiptsReport::query($this->accessibleBranches()->pluck('id')->all(), ['search' => $this->search])
                ->with(['supplier:id,name', 'branch:id,name', 'purchaseOrder:id,uuid,reference', 'location:id,name'])
                ->paginate(20),
            'pdf' => ['search' => $this->search],
        ]);
    }
}
