<?php

namespace App\Reports\Exports;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * Purchases list (purchase orders) over the accessible branches. Paid is 0
 * until supplier payments exist; Balance = value of goods actually received
 * (posted GRNs incl. tax) - Paid, exactly as on the Purchases page.
 */
class PurchasesReport extends BaseReport
{
    public function permitted(User $user): bool
    {
        return $user->can('purchases.view');
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::enum(PurchaseOrderStatus::class)],
            'supplier' => ['nullable', 'uuid'],
        ];
    }

    /** THE Purchases page filter: which orders match (no columns or order added). */
    public static function matching(array $branchIds, array $filters): Builder
    {
        $search = strtoupper(trim((string) ($filters['search'] ?? '')));
        $status = (string) ($filters['status'] ?? '');
        $supplier = (string) ($filters['supplier'] ?? '');

        return PurchaseOrder::query()
            ->whereIn('branch_id', $branchIds)
            ->when($search !== '', fn ($q) => $q->where('reference', 'like', '%'.addcslashes($search, '%_').'%'))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($supplier !== '', fn ($q) => $q->whereHas('supplier', fn ($s) => $s->where('uuid', $supplier)));
    }

    /** THE Purchases page list (also used by PurchaseOrderIndex): received value and progress, newest first. */
    public static function query(array $branchIds, array $filters): Builder
    {
        return self::matching($branchIds, $filters)
            ->withSum(['goodsReceipts as received_value' => fn ($q) => $q->where('status', GoodsReceiptStatus::Posted->value)], 'total')
            ->withSum('lines as ordered_base', 'quantity_base')
            ->withSum('lines as received_base', 'received_quantity_base')
            ->latest('order_date')->latest('id');
    }

    public function rowCount(ReportContext $context, array $input): int
    {
        return self::matching($context->branchIds(null), $input)->count();
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        $ids = $context->branchIds(null);
        $query = self::query($ids, $input)->with(['supplier:id,name', 'branch:id,name']);
        $sum = self::matching($ids, $input)->toBase()->selectRaw('count(*) n, coalesce(sum(total), 0) total')->first();
        $t = ['n' => (int) $sum->n, 'total' => Decimal::round((string) $sum->total, Decimal::MONEY)];
        $received = Decimal::round((string) GoodsReceipt::query()->whereIn('purchase_order_id', self::matching($ids, $input)->select('purchase_orders.id'))
            ->where('status', GoodsReceiptStatus::Posted->value)->sum('total'), Decimal::MONEY);

        $multiBranch = count($ids) > 1;
        $rows = (function () use ($query, $multiBranch) {
            foreach ($query->lazy(500) as $o) {
                $pct = Decimal::isPositive((string) $o->ordered_base) ? (int) Decimal::round(Decimal::div(Decimal::mul((string) $o->received_base, '100'), (string) $o->ordered_base), 0) : 0;
                yield [$o->reference, $o->supplier?->name, ...($multiBranch ? [$o->branch?->name] : []), $o->order_date?->format('d/m/Y'),
                    __($o->status->label()).($pct > 0 && $pct < 100 ? ' ('.$pct.'%)' : ''),
                    $this->money($o->total), $this->money(Decimal::round((string) ($o->received_value ?? '0'), Decimal::MONEY))];
            }
        })();

        return new ReportDocument(
            title: __('Purchases report'),
            scope: $context->branchLabel(null),
            period: null,
            filters: $this->filters([
                __('Purchase number') => $input['search'] ?? null,
                __('Status') => ($s = PurchaseOrderStatus::tryFrom((string) ($input['status'] ?? ''))) ? __($s->label()) : null,
                __('Supplier') => ($input['supplier'] ?? null) ? Supplier::query()->where('uuid', $input['supplier'])->value('name') : null,
            ]),
            // supplier payments are not recorded yet: the balance owed is the value received
            summary: [
                [__('Purchase orders'), number_format($t['n'])],
                [__('Ordered value'), $this->money($t['total'])],
                [__('Received value'), $this->money($received)],
                [__('Balance owed'), $this->money($received)],
            ],
            sections: [new ReportSection(null, [
                ReportColumn::text(__('Purchase number'), 1.25), ReportColumn::text(__('Supplier'), 1.9), ...($multiBranch ? [ReportColumn::text(__('Branch'), 1.2)] : []),
                ReportColumn::date(__('Date'), 1.0), ReportColumn::text(__('Status'), 1.3),
                ReportColumn::money(__('Ordered'), 1.2), ReportColumn::money(__('Received'), 1.2),
            ], $rows, [[__('Total (:n orders)', ['n' => number_format($t['n'])]), '', ...($multiBranch ? [''] : []), '', '', $this->money($t['total']), $this->money($received)]],
                __('No purchases match these filters.'))],
            orientation: 'P',
            filename: 'purchases',
        );
    }
}
