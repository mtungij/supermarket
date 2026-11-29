<?php

namespace App\Services\Pos;

use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see which sales:
 *  - sales.view          -> all sales of the branches the user can access
 *                           (owners/accountants/auditors: every branch)
 *  - otherwise (cashier) -> only sales they rang up themselves
 * Always within the current company (tenant scope).
 */
class SalesQueries
{
    public function __construct(private readonly TenantContext $context, private readonly TenantResolver $resolver) {}

    public function visibleTo(User $user): Builder
    {
        $branchIds = $this->resolver->accessibleBranches($this->context->membership())->pluck('id');

        return Sale::query()->whereIn('sales.branch_id', $branchIds)
            ->when(! $user->can('sales.view'), fn ($q) => $q->where('sales.cashier_id', $user->id));
    }

    /**
     * visibleTo() narrowed by the Sales page filters: a branch (uuid, matched
     * inside the visible branches only) and, for users who may see others'
     * sales, a cashier. Filters can only NARROW the scope.
     *
     * @param  array{branch?: ?string, cashier?: int|string|null}  $filters
     */
    public function filtered(User $user, array $filters): Builder
    {
        $branch = (string) ($filters['branch'] ?? '');
        $cashier = (string) ($filters['cashier'] ?? '');

        return $this->visibleTo($user)
            ->when($branch !== '', fn ($q) => $q->whereHas('branch', fn ($b) => $b->where('uuid', $branch)))
            ->when($cashier !== '' && $user->can('sales.view'), fn ($q) => $q->where('sales.cashier_id', (int) $cashier));
    }

    /**
     * The Transactions list: scoped sales in [from, to] with the search /
     * customer / payment-method filters, newest first.
     *
     * @param  array{search?: ?string, customer?: ?string, method?: ?string}  $filters
     */
    public function transactions(Builder $scoped, CarbonInterface $from, CarbonInterface $to, array $filters): Builder
    {
        $term = addcslashes(trim((string) ($filters['search'] ?? '')), '%_');
        $customer = trim((string) ($filters['customer'] ?? ''));
        $method = (string) ($filters['method'] ?? '');

        return (clone $scoped)->whereBetween('sales.sold_at', [$from, $to])
            ->when($term !== '', fn ($q) => $q->where('sale_number', 'like', '%'.strtoupper($term).'%'))
            ->when($customer !== '', fn ($q) => $q->whereHas('customer', fn ($c) => $c->where('name', 'like', '%'.addcslashes($customer, '%_').'%')))
            ->when($method !== '', fn ($q) => $q->whereHas('payments', fn ($p) => $p->where('payment_method_id', PaymentMethod::query()->where('uuid', $method)->value('id') ?? 0)))
            ->latest('sold_at')->latest('id');
    }

    public function canSee(User $user, Sale $sale): bool
    {
        return $this->visibleTo($user)->whereKey($sale->id)->exists();
    }
}
