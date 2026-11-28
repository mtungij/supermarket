<?php

namespace App\Livewire\Company;

use App\Livewire\Concerns\InteractsWithTenant;
use App\Services\Dashboard\CompanyDashboard;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Live company dashboard. Branch ids are resolved on the server on every
 * render from the membership (never from the request): "branch" = the
 * header branch, "all" = every branch this member may access. Nothing is
 * cached, so a refresh always reads the current posted records.
 */
class Dashboard extends Component
{
    use InteractsWithTenant;

    #[Url]
    public string $period = 'today';

    #[Url]
    public string $scope = 'branch';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function placeholder(): View
    {
        return view('livewire.company.dashboard-skeleton');
    }

    public function refreshData(): void
    {
        // re-render only: every figure is re-queried
    }

    public function render(CompanyDashboard $dashboard): View
    {
        $company = $this->company();
        $user = $this->actor();
        $branches = $this->accessibleBranches();
        $current = $this->currentBranch();

        // tampering: unknown values fall back to safe defaults
        if (! in_array($this->period, CompanyDashboard::PERIODS, true)) {
            $this->period = 'today';
        }
        if ($this->scope !== 'all' || $branches->count() < 2) {
            $this->scope = 'branch';
        }
        $ids = $this->scope === 'all' ? $branches->pluck('id')->all() : [$current->id];

        $this->resetErrorBag();
        try {
            [$start, $end] = $dashboard->range($this->period, $company->timezone, $this->from, $this->to);
        } catch (InvalidArgumentException) {
            $this->addError('range', __('Choose a valid date range of up to one year.'));
            [$start, $end] = $dashboard->range('today', $company->timezone);
        }

        $can = [
            'sales' => $user->can('reports.view'),
            'financial' => $user->can('reports.financial'),
            'inventory' => $user->can('inventory.view'),
            'purchases' => $user->can('purchases.view'),
        ];

        return view('livewire.company.dashboard', [
            'data' => $dashboard->build($company, $ids, $start, $end, $can),
            'can' => $can,
            'currency' => $company->currency,
            'branchName' => $this->scope === 'all' ? __('All my branches (:n)', ['n' => count($ids)]) : $current->name,
            'multiBranch' => $branches->count() > 1,
            'timezone' => $company->timezone,
        ]);
    }
}
