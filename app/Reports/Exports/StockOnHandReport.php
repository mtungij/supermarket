<?php

namespace App\Reports\Exports;

use App\Models\Category;
use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Services\Inventory\StockValuation;
use App\Support\Decimal;
use App\Support\Vat;

/**
 * Stock & profit report for the branch in the branch selector: buying value,
 * expected sales and expected profit per product (StockValuation; the
 * definitions are in docs/reports-valuation-and-pdf.md, not in the PDF).
 */
class StockOnHandReport extends BaseReport
{
    public const STOCK_FILTERS = ['in', 'low', 'out'];

    public function __construct(private readonly StockValuation $valuation) {}

    public function permitted(User $user): bool
    {
        return $user->can('inventory.view');
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'uuid'],
            'stock' => ['nullable', 'in:'.implode(',', self::STOCK_FILTERS)],
            'details' => ['nullable', 'boolean'],          // report option: add SKU and category columns
        ];
    }

    /**
     * The page's filters as the shared stock query expects them. The category
     * uuid is looked up inside the tenant (CompanyScope): a foreign uuid matches nothing.
     *
     * @return array{search: string, category: ?int, stock: string, category_missing: bool}
     */
    public static function filtersFrom(array $input): array
    {
        $uuid = (string) ($input['category'] ?? '');
        $id = $uuid !== '' ? Category::query()->where('uuid', $uuid)->value('id') : null;

        return [
            'search' => trim((string) ($input['search'] ?? '')),
            'category' => $id ?? ($uuid !== '' ? -1 : null),          // unknown uuid: no products, never "all"
            'stock' => in_array($input['stock'] ?? '', self::STOCK_FILTERS, true) ? $input['stock'] : '',
        ];
    }

    public function rowCount(ReportContext $context, array $input): int
    {
        return $this->valuation->count($context->currentBranch(), self::filtersFrom($input));
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        $branch = $context->currentBranch();
        $company = $context->company;
        $filters = self::filtersFrom($input);
        $details = (bool) ($input['details'] ?? false);
        $t = $this->valuation->totals($company, $branch, $filters);
        $stockLabels = ['in' => __('In stock'), 'low' => __('At or below reorder level'), 'out' => __('Out of stock')];

        // Main table: the SELLABLE quantity, so Quantity x Unit price = Total on every line.
        // Expired / quarantined stock is listed separately (never in expected sales or profit).
        $unavailable = [];
        $na = __('N/A');
        $rows = (function () use ($company, $branch, $filters, $details, &$unavailable, $na) {
            foreach ($this->valuation->each($company, $branch, $filters) as ['product' => $p, 'valuation' => $v]) {
                if (! Decimal::isZero($v['expired']) || ! Decimal::isZero($v['unavailable'])) {
                    $unavailable[] = [$p->name, $this->qty($v['expired'], $p->base_unit), $this->qty($v['unavailable'], $p->base_unit),
                        $this->money(Decimal::round(Decimal::mul(Decimal::add($v['expired'], $v['unavailable']), $v['average_cost']), Decimal::MONEY))];
                }
                $row = [
                    $p->name,
                    ...($details ? [$p->sku, $p->category ? __($p->category) : ''] : []),
                    $this->qty($v['sellable'], $p->base_unit),
                    $v['cost_missing'] ? $na : $this->money($v['average_cost']),
                    $v['buying_value'] === null ? $na : $this->money($v['buying_value']),
                    $v['unit_sell_ex_vat'] === null ? $na : $this->money($v['unit_sell_ex_vat']),
                    $v['sales_value'] === null ? $na : $this->money($v['sales_value']),
                    $v['profit'] === null ? $na : $this->money($v['profit']),
                    self::statusLabel($v['status']),
                ];
                if (in_array($v['status'], ['loss', 'profit'], true)) {
                    $row['_tone'] = $v['status'];
                }
                yield $row;
            }
        })();

        // only while VAT is on do shelf prices contain VAT that the report must take out
        $inclusive = Vat::enabled($company) && (bool) data_get($company->settings, 'prices_include_tax', true);
        $columns = [
            ReportColumn::text(__('Product'), $details ? 2.4 : 2.9),
            ...($details ? [ReportColumn::text(__('SKU'), 1.35), ReportColumn::text(__('Category'), 1.15)] : []),
            ReportColumn::qty(__('Quantity'), 1.1),
            ReportColumn::money(__('Unit Buy Price'), 1.05),
            ReportColumn::money(__('Total Buy Price'), 1.25),
            ReportColumn::money($inclusive ? __('Unit Sell Price (excl. VAT)') : __('Unit Sell Price'), 1.15),
            ReportColumn::money(__('Total Sell Price'), 1.25),
            ReportColumn::money(__('Expected Profit'), 1.2),
            ReportColumn::status(__('Status'), 1.0),
        ];
        $totalStatus = Decimal::isNegative($t['profit']) ? 'loss' : (Decimal::isPositive($t['profit']) ? 'profit' : 'break_even');
        $total = [__('Total (:n products)', ['n' => number_format($t['products'])]), ...($details ? ['', ''] : []),
            '', '', $this->money($t['buying_value']), '', $this->money($t['sales_value']), $this->money($t['profit']), self::statusLabel($totalStatus),
            '_tone' => $totalStatus === 'break_even' ? null : $totalStatus];

        $sections = [new ReportSection(null, $columns, $rows, [$total], __('No products match these filters.'))];
        if ($t['not_sellable_products'] > 0) {
            $sections[] = new ReportSection(
                __('Stock not available for sale'),
                [ReportColumn::text(__('Product'), 2.6), ReportColumn::qty(__('Expired'), 1.1), ReportColumn::qty(__('Damaged / quarantine'), 1.2), ReportColumn::money(__('Value at cost'), 1.2)],
                (function () use (&$unavailable) {
                    yield from $unavailable;
                })(),   // filled while the main table prints
                [[__('Total'), '', '', $this->money(Decimal::add($t['expired_value'], $t['unavailable_value'], Decimal::MONEY))]],
                notes: [__('Not included in expected sales or expected profit.')],
            );
        }

        $notes = [__('Expected profit is calculated using current selling prices before operating expenses.')];
        if ($inclusive) {
            $notes[] = __('Selling prices include VAT; the sell prices and totals above are shown without VAT.');
        }
        if ($t['missing_cost'] > 0 || $t['missing_price'] > 0) {
            $notes[] = trans_choice(':count product with stock has no cost or selling price yet and is not included in the totals.|:count products with stock have no cost or selling price yet and are not included in the totals.',
                $t['missing_cost'] + $t['missing_price']);
        }

        return new ReportDocument(
            title: __('Stock & profit report'),
            scope: $branch->name,
            period: __('Date: :date', ['date' => now()->setTimezone($context->timezone())->format('d/m/Y')]),
            filters: $this->filters([
                __('Search') => $filters['search'],
                __('Category') => ($input['category'] ?? null) ? (Category::query()->where('uuid', $input['category'])->value('name') ?? __('Unknown')) : null,
                __('Stock') => $stockLabels[$filters['stock']] ?? null,
            ]),
            summary: [
                [__('Total Buy Value'), $this->money($t['buying_value'])],
                [__('Total Expected Sales'), $this->money($t['sales_value'])],
                [__('Total Expected Profit'), $this->money($t['profit'])],
                [__('Products at Loss'), number_format($t['negative_margin'])],
            ],
            sections: $sections,
            notes: $notes,
            orientation: 'L',                                   // eight money-heavy columns: landscape keeps them readable
            filename: 'stock-and-profit',
        );
    }

    /** Profit / Loss / Break-even (or why there is none) for one product or the total. */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'profit' => __('Profit'),
            'loss' => __('Loss'),
            'break_even' => __('Break-even'),
            'cost_missing' => __('Cost missing'),
            'price_missing' => __('Price missing'),
            default => '—',
        };
    }
}
