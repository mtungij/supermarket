<?php

namespace App\Reports\Exports;

use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Services\Inventory\InventoryQueries;
use Illuminate\Support\Carbon;

/** Expired / soon-expiring lots with stock (the "Expiry alerts" tab), valued at the branch average cost. */
class ExpiryReport extends BaseReport
{
    public function __construct(private readonly InventoryQueries $queries) {}

    public function permitted(User $user): bool
    {
        return $user->can('inventory.view');
    }

    public function rules(): array
    {
        return [];
    }

    public function rowCount(ReportContext $context, array $input): int
    {
        return $this->queries->expiringCount($context->currentBranch());
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        $branch = $context->currentBranch();
        $days = (int) config('inventory.expiry_alert_days');
        $base = $this->queries->expiringQuery($branch)
            ->join('products as p', 'p.id', '=', 'stock_balances.product_id')
            ->join('stock_locations as l', 'l.id', '=', 'stock_balances.location_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.base_unit_id')
            ->leftJoin('inventory_costs as ic', fn ($j) => $j->on('ic.product_id', '=', 'stock_balances.product_id')->where('ic.branch_id', $branch->id));
        $totals = tap((clone $base)->toBase(), fn ($q) => $q->columns = null)->selectRaw('COALESCE(SUM(ROUND(stock_balances.quantity * COALESCE(ic.average_cost, 0), 2)), 0) as value,
            COALESCE(SUM(CASE WHEN b.expires_on < ? THEN ROUND(stock_balances.quantity * COALESCE(ic.average_cost, 0), 2) END), 0) as expired_value,
            SUM(b.expires_on < ?) as expired_lots, COUNT(*) as lots', [today()->toDateString(), today()->toDateString()])->first();
        $query = $base->select('p.name', 'p.sku', 'b.batch_number', 'b.expires_on', 'l.name as location', 'u.name as unit', 'stock_balances.quantity', 'ic.average_cost')
            ->orderBy('b.expires_on')->orderBy('stock_balances.id')->toBase();

        $rows = (function () use ($query) {
            foreach ($query->cursor() as $e) {
                $expires = Carbon::parse($e->expires_on);
                yield [$e->name, $e->batch_number, __($e->location), $expires->format('d/m/Y'),
                    $expires->lt(today()) ? __('Expired') : trans_choice(':count day|:count days', (int) today()->diffInDays($expires)),
                    $this->qty($e->quantity, $e->unit), $this->money(bcmul((string) $e->quantity, (string) ($e->average_cost ?? '0'), 2))];
            }
        })();

        return new ReportDocument(
            title: __('Expiry report'),
            scope: $branch->name,
            period: __('Date: :date', ['date' => now()->setTimezone($context->timezone())->format('d/m/Y')]).'   ·   '.__('Expired or expiring within :days days', ['days' => $days]),
            filters: [],
            summary: [
                [__('Lots listed'), number_format((int) $totals->lots)],
                [__('Already expired'), number_format((int) $totals->expired_lots)],
                [__('Value at cost'), $this->money($totals->value)],
                [__('Expired value at cost'), $this->money($totals->expired_value)],
            ],
            sections: [new ReportSection(null, [
                ReportColumn::text(__('Product'), 2.6), ReportColumn::text(__('Batch'), 1.1), ReportColumn::text(__('Location'), 1.1),
                ReportColumn::date(__('Expiry'), 1.0), ReportColumn::text(__('Status'), 0.9), ReportColumn::qty(__('Quantity'), 1.0), ReportColumn::money(__('Value at cost'), 1.2),
            ], $rows, [[__('Total'), '', '', '', '', '', $this->money($totals->value)]], __('No expiry alerts.'))],
            filename: 'expiry-alerts',
        );
    }
}
