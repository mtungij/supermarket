<?php

namespace App\Livewire\Inventory;

use App\Livewire\Concerns\InteractsWithTenant;
use App\Models\Category;
use App\Reports\Exports\StockOnHandReport;
use App\Services\Inventory\InventoryQueries;
use App\Services\Inventory\StockValuation;
use App\Support\Vat;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Stock on hand for the branch chosen in the branch selector (read-only),
 * with buying value, expected sales value and PROJECTED gross profit
 * (App\Services\Inventory\StockValuation). Totals cover every product
 * matching the filters, not just the visible page.
 */
#[Layout('components.layouts.tenant')]
#[Title('Stock on hand')]
class StockIndex extends Component
{
    use InteractsWithTenant, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $stock = '';

    #[Url]
    public string $tab = 'stock';

    /** Grand totals are computed after the first paint (large catalogues: seconds when not cached). */
    public bool $valued = false;

    public function mount(): void
    {
        $this->authorize('inventory.view');
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'category', 'stock'], true)) {
            $this->resetPage();
        }
    }

    public function loadValuation(): void
    {
        $this->valued = true;
    }

    public function render(InventoryQueries $queries, StockValuation $valuation): View
    {
        $branch = $this->currentBranch();
        $company = $this->company();
        $input = ['search' => $this->search, 'category' => $this->category, 'stock' => $this->stock];
        $filters = StockOnHandReport::filtersFrom($input);
        $products = $this->tab === 'stock' ? $queries->branchStock($branch, $filters) : null;

        return view('livewire.inventory.stock-index', [
            'branch' => $branch,
            'products' => $products,
            // valuation of the visible page only; totals below cover every matching product
            'values' => $products ? $valuation->rows($company, $branch, $products->getCollection()->pluck('id')->all()) : [],
            'totals' => $valuation->cachedTotals($company, $branch, $filters) ?? ($this->valued ? $valuation->totals($company, $branch, $filters) : null),
            'filtered' => $filters['search'] !== '' || $filters['category'] !== null || $filters['stock'] !== '',
            'lowStock' => $this->tab === 'low' ? $queries->lowStock($branch) : collect(),
            'lowStockCount' => $queries->lowStockCount($branch),
            'expiring' => $this->tab === 'expiry' ? $queries->expiring($branch) : collect(),
            'expiringCount' => $queries->expiringCount($branch),
            'inTransitOut' => $queries->inTransitOutValue($branch),
            'categories' => Category::query()->orderBy('name')->get(['uuid', 'name']),
            'expiryDays' => (int) config('inventory.expiry_alert_days'),
            'currency' => $company->currency,
            'inclusive' => Vat::enabled($company) && (bool) data_get($company->settings, 'prices_include_tax', true),
            'pdf' => array_filter($input, fn ($v) => $v !== ''),
        ]);
    }
}
