<?php

namespace App\Services\Dashboard;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\InventoryCost;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Services\Inventory\InventoryQueries;
use App\Services\Pos\SalesReport;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Company dashboard figures from POSTED records only, for one company and
 * an explicit list of branch ids (the caller resolves which branches the
 * user may see). No new accounting: sales, refunds, COGS and gross profit
 * come from SalesReport::build(); stock value and low-stock rules from
 * InventoryQueries. Every query is company-scoped and aggregated or bounded.
 *
 * KPI definitions
 *  - Total sales     = sum(sales.total) in the period (incl. tax, after discounts)
 *  - Net sales       = total sales - refunds of returns processed in the period
 *  - Gross profit    = net revenue excl. tax - net COGS, where COGS is the cost
 *                      RECORDED on each sale (weighted average at the time of sale)
 *                      minus the cost reversed by returns. Never current prices.
 *  - Gross margin %  = gross profit / net revenue excl. tax
 *  - Voids           = sales have no void status: every recorded sale is completed.
 *  - Expenses, net profit, supplier balances = no expense or supplier-ledger data
 *                      exists yet, so they are reported as "not available".
 */
class CompanyDashboard
{
    public const PERIODS = ['today', 'yesterday', 'last_7_days', 'this_month', 'custom'];

    public function __construct(
        private readonly SalesReport $sales,
        private readonly InventoryQueries $inventory,
    ) {}

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} local start/end of the period
     *
     * @throws InvalidArgumentException
     */
    public function range(string $period, string $timezone, ?string $from = null, ?string $to = null): array
    {
        $now = CarbonImmutable::now($timezone);

        return match ($period) {
            'today' => [$now->startOfDay(), $now->endOfDay()],
            'yesterday' => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
            'last_7_days' => [$now->subDays(6)->startOfDay(), $now->endOfDay()],
            'this_month' => [$now->startOfMonth(), $now->endOfDay()],
            'custom' => $this->custom($timezone, $from, $to),
            default => throw new InvalidArgumentException('Unknown period.'),
        };
    }

    private function custom(string $timezone, ?string $from, ?string $to): array
    {
        try {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', (string) $from, $timezone)->startOfDay();
            $end = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($to ?: $from), $timezone)->endOfDay();
        } catch (\Throwable) {
            throw new InvalidArgumentException('Invalid custom range.');
        }
        if ($start > $end || $start->diffInDays($end) > 366) {
            throw new InvalidArgumentException('Invalid custom range.');
        }

        return [$start, $end];
    }

    /**
     * @param  list<int>  $branchIds  branches the user may see (already validated)
     * @param  array{sales: bool, financial: bool, inventory: bool, purchases: bool}  $can
     */
    public function build(Company $company, array $branchIds, CarbonImmutable $from, CarbonImmutable $to, array $can): array
    {
        [$fromUtc, $toUtc] = [$from->utc(), $to->utc()];
        $data = ['period' => ['from' => $from, 'to' => $to]];

        if ($can['sales']) {
            $report = $this->sales->build($company->id, $branchIds, $fromUtc, $toUtc);
            $s = $report['summary'];
            $uncosted = $s['transactions'] === 0 ? 0 : Sale::forCompany($company)->whereIn('branch_id', $branchIds)
                ->whereBetween('sold_at', [$fromUtc, $toUtc])->where('cost_total', '<=', 0)->count();
            $net = $s['net_revenue_ex_tax'];
            $data['sales'] = $s + [
                'margin' => Decimal::isPositive($net) ? Decimal::round(Decimal::div(Decimal::mul($s['gross_profit'], '100'), $net), 1) : null,
                // gross profit needs the cost recorded on each sale; sales without one are counted, never guessed
                'uncosted' => $uncosted,
                'cost_known' => $s['transactions'] === 0 || $uncosted < $s['transactions'],
                'top_products' => collect($report['by_product'])->take(5),
                'by_payment' => $report['by_payment'],
                'series' => $this->series($company, $branchIds, $from, $to),
                'recent' => Sale::forCompany($company)->whereIn('branch_id', $branchIds)->whereBetween('sold_at', [$fromUtc, $toUtc])
                    ->with(['cashier:id,name', 'branch:id,name'])->withSum('returns as returned_total', 'refund_total')
                    ->latest('sold_at')->latest('id')->limit(8)
                    ->get(['id', 'uuid', 'sale_number', 'branch_id', 'cashier_id', 'total', 'sold_at']),
            ];
            if (! $can['financial']) {
                unset($data['sales']['cogs'], $data['sales']['gross_profit'], $data['sales']['margin'], $data['sales']['uncosted']);
            }
        }

        if ($can['inventory']) {
            $data['inventory'] = $this->inventory($company, $branchIds, $fromUtc, $toUtc);
        }

        if ($can['purchases']) {
            $data['purchases'] = $this->purchases($company, $branchIds, $from, $to, $fromUtc, $toUtc);
        }

        return $data;
    }

    /**
     * Sales totals per local day (per month for ranges over 62 days),
     * grouped in SQL with the timezone's UTC offset.
     *
     * @return list<array{label: string, date: string, total: string, count: int}>
     */
    private function series(Company $company, array $branchIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $monthly = $from->diffInDays($to) > 62;
        $offset = $from->format('P');                         // e.g. +03:00 (Africa/Dar_es_Salaam has no DST)
        $local = "CONVERT_TZ(sold_at, '+00:00', '{$offset}')";
        $bucket = $monthly ? "DATE_FORMAT({$local}, '%Y-%m-01')" : "DATE({$local})";

        $rows = Sale::forCompany($company)->whereIn('branch_id', $branchIds)->whereBetween('sold_at', [$from->utc(), $to->utc()])
            ->selectRaw("{$bucket} as bucket, count(*) as cnt, coalesce(sum(total), 0) as amount")
            ->groupByRaw($bucket)->get()->keyBy(fn ($r) => (string) $r->bucket);

        $out = [];
        for ($d = $monthly ? $from->startOfMonth() : $from->startOfDay(); $d <= $to; $d = $monthly ? $d->addMonth() : $d->addDay()) {
            $key = $d->format($monthly ? 'Y-m-01' : 'Y-m-d');
            $out[] = ['label' => $d->format($monthly ? 'M Y' : 'd M'), 'date' => $key,
                'total' => Decimal::round((string) ($rows[$key]->amount ?? '0'), Decimal::MONEY), 'count' => (int) ($rows[$key]->cnt ?? 0)];
        }

        return $out;
    }

    private function inventory(Company $company, array $branchIds, CarbonImmutable $fromUtc, CarbonImmutable $toUtc): array
    {
        $branches = Branch::forCompany($company)->whereIn('id', $branchIds)->get();
        $value = '0';
        $low = 0;
        $out = 0;
        foreach ($branches as $branch) {
            $value = Decimal::add($value, $this->inventory->valuation($branch)['on_hand_value']);
            $low += $this->inventory->lowStockCount($branch);
            $out += $this->inventory->outOfStockCount($branch);
        }

        $movementsByType = StockMovement::forCompany($company)->whereIn('branch_id', $branchIds)->whereBetween('occurred_at', [$fromUtc, $toUtc])
            ->groupBy('type')->selectRaw('type, count(*) as moves, sum(quantity) as qty, sum(total_cost) as value')->get()
            ->mapWithKeys(fn ($r) => [$r->type->value => ['moves' => (int) $r->moves, 'qty' => Decimal::trim(Decimal::round((string) $r->qty, Decimal::QTY)), 'value' => Decimal::round((string) $r->value, Decimal::MONEY)]]);

        return [
            'active_products' => Product::forCompany($company)->where('is_active', true)->count(),
            'quantity' => Decimal::trim(Decimal::round((string) (InventoryCost::forCompany($company)->whereIn('branch_id', $branchIds)->where('quantity', '>', 0)->sum('quantity') ?: '0'), Decimal::QTY)),
            'valuation' => Decimal::round($value, Decimal::MONEY),
            'low_stock' => $low,
            'out_of_stock' => $out,
            'branch_count' => $branches->count(),
            'movements_by_type' => $movementsByType,
            'recent_movements' => StockMovement::forCompany($company)->whereIn('branch_id', $branchIds)->whereBetween('occurred_at', [$fromUtc, $toUtc])
                ->with(['product:id,name', 'location:id,name', 'branch:id,name'])->latest('occurred_at')->latest('id')->limit(8)
                ->get(['id', 'product_id', 'location_id', 'branch_id', 'type', 'quantity', 'total_cost', 'reference', 'occurred_at']),
            // stock value per location: balance x the branch's weighted-average cost (never retail value)
            'by_location' => StockBalance::forCompany($company)->whereIn('stock_balances.branch_id', $branchIds)->where('stock_balances.quantity', '>', 0)
                ->join('stock_locations as l', 'l.id', '=', 'stock_balances.location_id')
                ->join('branches as b', 'b.id', '=', 'stock_balances.branch_id')
                ->leftJoin('inventory_costs as ic', fn ($j) => $j->on('ic.product_id', '=', 'stock_balances.product_id')->on('ic.branch_id', '=', 'stock_balances.branch_id'))
                ->groupBy('l.id', 'l.name', 'b.name', 'l.is_sellable')
                ->selectRaw('l.name as location, b.name as branch, l.is_sellable as sellable, count(distinct stock_balances.product_id) as products,
                    sum(stock_balances.quantity) as qty, sum(stock_balances.quantity * coalesce(ic.average_cost, 0)) as value')
                ->orderByDesc('value')->limit(12)->get(),
        ];
    }

    private function purchases(Company $company, array $branchIds, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $fromUtc, CarbonImmutable $toUtc): array
    {
        $orders = PurchaseOrder::forCompany($company)->whereIn('branch_id', $branchIds);
        $agg = fn ($q) => (clone $q)->selectRaw('count(*) as n, coalesce(sum(total), 0) as amount')->first();

        $period = $agg((clone $orders)->whereBetween('order_date', [$from->toDateString(), $to->toDateString()])->where('status', '!=', PurchaseOrderStatus::Cancelled->value));
        $awaitingApproval = $agg((clone $orders)->where('status', PurchaseOrderStatus::Submitted->value));
        $toReceive = $agg((clone $orders)->whereIn('status', [PurchaseOrderStatus::Approved->value, PurchaseOrderStatus::PartiallyReceived->value]));
        $receipts = GoodsReceipt::forCompany($company)->whereIn('branch_id', $branchIds)->where('status', GoodsReceiptStatus::Posted->value)
            ->whereBetween('posted_at', [$fromUtc, $toUtc]);
        $received = $agg($receipts);

        return [
            'ordered' => ['count' => (int) $period->n, 'total' => Decimal::round((string) $period->amount, Decimal::MONEY)],
            'awaiting_approval' => ['count' => (int) $awaitingApproval->n, 'total' => Decimal::round((string) $awaitingApproval->amount, Decimal::MONEY)],
            'to_receive' => ['count' => (int) $toReceive->n, 'total' => Decimal::round((string) $toReceive->amount, Decimal::MONEY)],
            'received' => ['count' => (int) $received->n, 'total' => Decimal::round((string) $received->amount, Decimal::MONEY)],
            'recent_receipts' => (clone $receipts)->with(['supplier:id,name', 'branch:id,name'])->latest('posted_at')->limit(5)
                ->get(['id', 'uuid', 'reference', 'supplier_id', 'branch_id', 'total', 'posted_at']),
            'pending_orders' => (clone $orders)->whereIn('status', [PurchaseOrderStatus::Submitted->value, PurchaseOrderStatus::Approved->value, PurchaseOrderStatus::PartiallyReceived->value])
                ->with('supplier:id,name')->latest('order_date')->limit(5)->get(['id', 'uuid', 'reference', 'supplier_id', 'status', 'total', 'order_date']),
        ];
    }
}
