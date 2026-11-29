<?php

namespace App\Reports\Exports;

use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Services\Pos\SalesReport;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * The Sales reports page as a PDF: headline figures, EVERY product sold
 * (the page shows the top 20) and the category / cashier / branch / payment
 * breakdowns. Cost, COGS and profit only with reports.financial, as on screen.
 */
class SalesSummaryReport extends BaseReport
{
    public function __construct(private readonly SalesReport $report) {}

    public function permitted(User $user): bool
    {
        return $user->can('reports.view');
    }

    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch' => ['nullable', 'uuid'],
        ];
    }

    /** @return array{0: string, 1: string} local dates, defaulting like the page (month to date) */
    private function dates(ReportContext $context, array $input): array
    {
        $tz = $context->timezone();

        return [$input['from'] ?? today($tz)->startOfMonth()->toDateString(), $input['to'] ?? today($tz)->toDateString()];
    }

    public function rowCount(ReportContext $context, array $input): int
    {
        [$f, $t] = $this->dates($context, $input);
        [$from, $to] = SalesReport::range($f, $t, $context->timezone());

        return DB::query()->fromSub($this->report->byProduct($context->company->id, $context->branchIds($input['branch'] ?? null), $from, $to)->toBase(), 'x')->count();
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        [$f, $t] = $this->dates($context, $input);
        [$from, $to] = SalesReport::range($f, $t, $context->timezone());
        $ids = $context->branchIds($input['branch'] ?? null);
        $cid = $context->company->id;
        $financial = $context->user->can('reports.financial');
        $r = $this->report->build($cid, $ids, $from, $to);
        $s = $r['summary'];
        $margin = Decimal::isPositive($s['net_revenue_ex_tax'])
            ? Decimal::round(Decimal::div(Decimal::mul($s['gross_profit'], '100'), $s['net_revenue_ex_tax']), 1) : null;

        $summary = [[__('Total sales'), $this->money($s['gross_sales'])], [__('Net sales'), $this->money($s['net_sales'])]];
        $summary = $financial
            ? [...$summary, [__('Gross profit'), $this->money($s['gross_profit'])], [__('Profit margin'), $this->percent($margin)]]
            : [...$summary, [__('Transactions'), number_format($s['transactions'])], [__('Returns & refunds'), $this->money($s['refunds'])]];

        // VAT lines only when this period's sales actually carried VAT (older, VAT-era sales keep theirs)
        $hasVat = Decimal::isPositive($s['tax']);
        $key = [
            [__('Transactions'), number_format($s['transactions'])],
            [__('Items sold'), $s['items_sold']],
            [__('Returns & refunds'), $this->money($s['refunds']).'  ('.number_format($s['returns']).')'],
            [__('Discounts'), $this->money($s['discounts'])],
            ...($hasVat ? [[__('VAT'), $this->money($s['tax'])]] : []),
        ];
        if ($financial) {
            $key[] = [$hasVat ? __('Net revenue (excl. VAT)') : __('Net revenue'), $this->money($s['net_revenue_ex_tax'])];
            $key[] = [__('Cost of goods sold'), $this->money($s['cogs'])];
            $key[] = [__('Gross profit'), $this->money($s['gross_profit'])];
        }
        $sections = [
            new ReportSection(__('Summary'), [ReportColumn::text(__('Item'), 2), ReportColumn::money(__('Amount'), 1)], $key),
            $this->products($cid, $ids, $from, $to, $financial, $hasVat),
            $this->categories($r['by_category'], $financial, $hasVat),
        ];

        $simple = fn (string $title, string $key, string $countLabel, string $countField) => new ReportSection(
            $title,
            [ReportColumn::text(__('Name'), 2.4), ReportColumn::int($countLabel, 1), ReportColumn::money(__('Total'), 1.3)],
            $r[$key]->map(fn ($row) => [__((string) $row->label), number_format((int) $row->{$countField}), $this->money((string) $row->total)])->all(),
            [[__('Total'), number_format((int) $r[$key]->sum($countField)), $this->money((string) $r[$key]->reduce(fn ($c, $row) => Decimal::add($c, (string) $row->total), '0'))]],
        );
        $sections[] = $simple(__('Sales by cashier'), 'by_cashier', __('Sales'), 'transactions');
        if ($r['by_branch']->count() > 1) {
            $sections[] = $simple(__('Sales by branch'), 'by_branch', __('Sales'), 'transactions');
        }
        $sections[] = $simple(__('Sales by payment method'), 'by_payment', __('Payments'), 'payments');
        if ($r['refunds_by_method']->isNotEmpty()) {
            $sections[] = $simple(__('Refunds by method'), 'refunds_by_method', __('Returns'), 'returns');
        }

        return new ReportDocument(
            title: __('Sales report'),
            scope: $context->branchLabel($input['branch'] ?? null),
            period: $this->period($f, $t),
            filters: [],
            summary: $summary,
            sections: $sections,
            notes: [__('Net sales are after returns. Sales by product and by category are before returns.')],
            orientation: 'P',
            filename: 'sales-report',
        );
    }

    private function products(int $cid, array $ids, $from, $to, bool $financial, bool $hasVat): ReportSection
    {
        $query = $this->report->byProduct($cid, $ids, $from, $to)->toBase();
        $totals = DB::query()->fromSub($query, 'x')->selectRaw('coalesce(sum(qty),0) qty, coalesce(sum(total),0) total, coalesce(sum(net),0) net, coalesce(sum(cost),0) cost, count(*) n')->first();

        // finance view: sales excl. VAT - cost = gross profit on every line; others see sales incl. VAT
        $columns = $financial
            ? [ReportColumn::text(__('Product'), 2.6), ReportColumn::qty(__('Quantity'), 0.9), ReportColumn::money($hasVat ? __('Sales (excl. VAT)') : __('Sales'), 1.25),
                ReportColumn::money(__('Cost'), 1.2), ReportColumn::money(__('Gross profit'), 1.2), ReportColumn::percent(__('Margin'), 0.8)]
            : [ReportColumn::text(__('Product'), 3), ReportColumn::qty(__('Quantity'), 1), ReportColumn::int(__('Sales'), 0.8), ReportColumn::money($hasVat ? __('Total (incl. VAT)') : __('Total'), 1.3)];

        $line = function (object $p) use ($financial): array {
            if (! $financial) {
                return [$this->qty($p->qty), number_format((int) ($p->transactions ?? 0)), $this->money($p->total)];
            }
            $gp = Decimal::sub((string) $p->net, (string) $p->cost, Decimal::MONEY);

            return [$this->qty($p->qty), $this->money($p->net), $this->money($p->cost), $this->money($gp),
                $this->percent(Decimal::isPositive((string) $p->net) ? Decimal::round(Decimal::div(Decimal::mul($gp, '100'), (string) $p->net), 1) : null)];
        };
        $rows = (function () use ($query, $line) {
            foreach ($query->cursor() as $p) {
                yield [$p->label, ...$line($p)];
            }
        })();
        $total = [__('Total (:n products)', ['n' => number_format((int) $totals->n)]), ...$line($totals)];
        if (! $financial) {
            $total[2] = '';                                 // a count of sales per product does not add up
        }

        return new ReportSection(__('Sales by product'), $columns, $rows, [$total], __('No data for this period.'));
    }

    private function categories($rows, bool $financial, bool $hasVat): ReportSection
    {
        $sum = fn (string $f) => (string) $rows->reduce(fn ($c, $r) => Decimal::add($c, (string) $r->{$f}), '0');
        $columns = $financial
            ? [ReportColumn::text(__('Category'), 2.6), ReportColumn::money($hasVat ? __('Sales (excl. VAT)') : __('Sales'), 1.25), ReportColumn::money(__('Cost'), 1.2), ReportColumn::money(__('Gross profit'), 1.2)]
            : [ReportColumn::text(__('Category'), 3), ReportColumn::money($hasVat ? __('Total (incl. VAT)') : __('Total'), 1.3)];
        $line = fn (string $total, string $net, string $cost) => $financial
            ? [$this->money($net), $this->money($cost), $this->money(Decimal::sub($net, $cost))]
            : [$this->money($total)];

        return new ReportSection(__('Sales by category'), $columns,
            $rows->map(fn ($r) => [__((string) $r->label), ...$line((string) $r->total, (string) $r->net, (string) $r->cost)])->all(),
            [[__('Total'), ...$line($sum('total'), $sum('net'), $sum('cost'))]],
            __('No data for this period.'));
    }
}
