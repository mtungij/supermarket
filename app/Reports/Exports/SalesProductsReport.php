<?php

namespace App\Reports\Exports;

use App\Models\SaleItem;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/** The Products sold tab of /sales: per product and unit, from the immutable sale-line snapshots. */
class SalesProductsReport extends SalesListReport
{
    public function rowCount(ReportContext $context, array $input): int
    {
        [$from, $to] = $this->range($context, $input);
        $ids = (clone $this->scoped($context, $input))->whereBetween('sales.sold_at', [$from, $to])->select('sales.id');

        return DB::query()->fromSub(SaleItem::query()->whereIn('sale_id', $ids)
            ->groupBy('product_id', 'product_unit_id', 'unit_name', 'conversion_factor')->select('product_id')->toBase(), 'x')->count();
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        [$from, $to, $label] = $this->range($context, $input);
        $scoped = $this->scoped($context, $input);
        $summary = $this->report->build($scoped, $from, $to);
        $products = $this->report->productsSold($scoped, $from, $to);   // aggregated rows (one per product + unit)
        $sum = fn (string $f) => (string) $products->reduce(fn ($c, $p) => Decimal::add($c, $p->{$f}), '0');

        $byType = array_filter([
            [__('Cash'), $summary['cash']], [__('Mobile money'), $summary['mobile_money']], [__('Card / bank'), $summary['card_bank']],
            [__('Other'), $summary['other']], [__('Exchange credit'), $summary['exchange_credit']],
        ], fn ($r) => Decimal::isPositive($r[1]));

        return new ReportDocument(
            title: __('Products sold report'),
            scope: $this->scope($context, $input),
            period: $label,
            filters: $this->appliedFilters($context, $input),
            summary: [
                [__('Transactions'), number_format($summary['transactions'])],
                [__('Total sales'), $this->money($summary['gross_sales'])],
                [__('Refunded'), $this->money($summary['refunds'])],
                [__('Net sales'), $this->money($summary['net_sales'])],
            ],
            sections: [
                new ReportSection(null, [
                    ReportColumn::text(__('Product'), 2.7), ReportColumn::text(__('Unit'), 0.9), ReportColumn::qty(__('Quantity'), 0.9),
                    ReportColumn::money(__('Average price'), 1.1), ReportColumn::money(__('Sales'), 1.2), ReportColumn::money(__('Refunded'), 1.05), ReportColumn::money(__('Net'), 1.2),
                ], $products->map(fn ($p) => [$p->product_name, __((string) $p->unit), $p->quantity, $this->money($p->average_price), $this->money($p->gross),
                    Decimal::isPositive($p->refunded) ? $this->money($p->refunded) : '', $this->money($p->net)])->all(),
                    [[__('Total (:n lines)', ['n' => number_format($products->count())]), '', '', '', $this->money($sum('gross')), $this->money($sum('refunded')), $this->money($sum('net'))]],
                    __('No sales in this period.')),
                new ReportSection(__('Collected by payment type'), [ReportColumn::text(__('Payment type'), 2), ReportColumn::money(__('Amount'), 1)],
                    array_map(fn ($r) => [$r[0], $this->money($r[1])], array_values($byType)),
                    [[__('Total'), $this->money(array_reduce($byType, fn ($c, $r) => Decimal::add($c, $r[1], Decimal::MONEY), '0.00'))]],
                    __('No payments in this period.')),
            ],
            orientation: 'P',
            filename: 'products-sold',
        );
    }
}
