<?php

namespace App\Reports\Exports;

use App\Models\SaleReturn;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Support\Decimal;

/** The Transactions tab of /sales: every matching sale, not only one page. */
class SalesTransactionsReport extends SalesListReport
{
    public function rowCount(ReportContext $context, array $input): int
    {
        [$from, $to] = $this->range($context, $input);

        return $this->queries->transactions($this->scoped($context, $input), $from, $to, $input)->count();
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        [$from, $to, $label] = $this->range($context, $input);
        $tz = $context->timezone();
        $query = $this->queries->transactions($this->scoped($context, $input), $from, $to, $input);
        $totals = (clone $query)->reorder()->toBase()
            ->selectRaw('count(*) n, coalesce(sum(sales.total),0) total, coalesce(sum(sales.tax_total),0) tax, coalesce(sum(sales.discount_total),0) discount')->first();
        $returned = (string) SaleReturn::query()->whereIn('sale_id', (clone $query)->reorder()->select('sales.id'))->sum('refund_total');

        // branch column only when the export covers more than one branch
        $multiBranch = count($context->branchIds($input['branch'] ?? null)) > 1;
        $net = Decimal::sub((string) $totals->total, $returned, Decimal::MONEY);
        $rows = (function () use ($query, $tz, $multiBranch) {
            foreach ($query->with(['branch:id,name', 'cashier:id,name', 'customer:id,name', 'payments:id,sale_id,method_name,amount'])
                ->withSum('returns as returned_total', 'refund_total')->lazy(500) as $s) {
                yield [
                    $this->date($s->sold_at, $tz, 'd/m/Y H:i'),
                    $s->sale_number,
                    ...($multiBranch ? [$s->branch?->name] : []),
                    $s->cashier?->name,
                    $s->customer?->name ?? __('Walk-in'),
                    $s->payments->map(fn ($p) => __($p->method_name))->unique()->implode(', '),
                    $this->money($s->total),
                    Decimal::isPositive((string) ($s->returned_total ?? '0')) ? $this->money($s->returned_total) : '',
                ];
            }
        })();

        return new ReportDocument(
            title: __('Sales transactions report'),
            scope: $this->scope($context, $input),
            period: $label,
            filters: $this->appliedFilters($context, $input),
            summary: [
                [__('Transactions'), number_format((int) $totals->n)],
                [__('Total sales'), $this->money($totals->total)],
                [__('Refunded'), $this->money($returned)],
                [__('Net sales'), $this->money($net)],
            ],
            sections: [new ReportSection(null, [
                ReportColumn::date(__('Date'), 1.45), ReportColumn::text(__('Sale number'), 1.15),
                ...($multiBranch ? [ReportColumn::text(__('Branch'), 1.15)] : []),
                ReportColumn::text(__('Cashier'), 1.25), ReportColumn::text(__('Customer'), 1.15), ReportColumn::text(__('Payment'), 1.0),
                ReportColumn::money(__('Total'), 1.15), ReportColumn::money(__('Refunded'), 1.0),
            ], $rows, [[__('Total (:n sales)', ['n' => number_format((int) $totals->n)]), ...($multiBranch ? [''] : []), '', '', '', '', $this->money($totals->total), $this->money($returned)]],
                __('No sales in this period.'))],
            orientation: 'P',
            filename: 'sales-transactions',
        );
    }
}
