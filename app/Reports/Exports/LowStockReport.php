<?php

namespace App\Reports\Exports;

use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Services\Inventory\InventoryQueries;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/** Low-stock alerts (the Stock on hand "Low stock alerts" tab), every product, not only the first 200. */
class LowStockReport extends BaseReport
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
        return $this->queries->lowStockCount($context->currentBranch());
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        $branch = $context->currentBranch();
        $query = $this->queries->lowStockQuery($branch)
            ->leftJoin('units as u', 'u.id', '=', 'products.base_unit_id')
            ->select('products.name', 'products.sku', 'products.min_stock_level', 'products.reorder_level', 'u.name as unit', DB::raw('COALESCE(ic.quantity, 0) as on_hand'))
            ->orderByRaw('COALESCE(ic.quantity, 0) - products.min_stock_level')->orderBy('products.id')
            ->toBase();
        $critical = 0;
        $rows = (function () use ($query, &$critical) {
            foreach ($query->cursor() as $p) {
                $isCritical = Decimal::cmp((string) $p->on_hand, (string) $p->min_stock_level) <= 0;
                $critical += $isCritical ? 1 : 0;
                yield [$p->name, $p->sku, $this->qty($p->on_hand, $p->unit), $this->qty($p->min_stock_level), $this->qty($p->reorder_level),
                    $isCritical ? __('Below minimum') : __('Reorder')];
            }
        })();
        $count = $this->queries->lowStockCount($branch);

        return new ReportDocument(
            title: __('Low stock report'),
            scope: $branch->name,
            period: __('Date: :date', ['date' => now()->setTimezone($context->timezone())->format('d/m/Y')]),
            filters: [],
            summary: [[__('Products to reorder'), number_format($count)]],
            sections: [new ReportSection(null, [
                ReportColumn::text(__('Product'), 3), ReportColumn::text(__('SKU'), 1.3), ReportColumn::qty(__('On hand'), 1.1),
                ReportColumn::qty(__('Minimum'), 0.9), ReportColumn::qty(__('Reorder level'), 0.9), ReportColumn::text(__('Alert'), 1.1),
            ], $rows, [[__('Total: :n products', ['n' => number_format($count)]), '', '', '', '', '']], __('No low-stock alerts.'))],
            filename: 'low-stock',
        );
    }
}
