<?php

namespace App\Reports\Exports;

use App\Models\GoodsReceipt;
use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use Illuminate\Database\Eloquent\Builder;

/** Goods received notes (GRNs) over the accessible branches. */
class GoodsReceiptsReport extends BaseReport
{
    public function permitted(User $user): bool
    {
        return $user->can('purchases.view');
    }

    public function rules(): array
    {
        return ['search' => ['nullable', 'string', 'max:64']];
    }

    /** THE Goods received page query (also used by GoodsReceiptIndex). */
    public static function query(array $branchIds, array $filters): Builder
    {
        $term = addcslashes(strtoupper(trim((string) ($filters['search'] ?? ''))), '%_');

        return GoodsReceipt::query()
            ->whereIn('branch_id', $branchIds)
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('reference', 'like', "%{$term}%")->orWhere('supplier_reference', 'like', "%{$term}%")))
            ->latest('id');
    }

    public function rowCount(ReportContext $context, array $input): int
    {
        return self::query($context->branchIds(null), $input)->count();
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        $query = self::query($context->branchIds(null), $input);
        $byStatus = (clone $query)->reorder()->toBase()->groupBy('status')->selectRaw('status, count(*) n, coalesce(sum(total),0) total')->get()->keyBy('status');
        $posted = $byStatus['posted'] ?? (object) ['n' => 0, 'total' => '0'];
        $all = (object) ['n' => $byStatus->sum('n'), 'total' => $byStatus->reduce(fn ($c, $g) => bcadd($c, (string) $g->total, 2), '0')];

        $multiBranch = count($context->branchIds(null)) > 1;
        $rows = (function () use ($query, $multiBranch) {
            foreach ($query->with(['supplier:id,name', 'branch:id,name', 'purchaseOrder:id,reference', 'location:id,name'])->lazy(500) as $r) {
                yield [$r->reference, $r->supplier_reference, $r->supplier?->name, $r->purchaseOrder?->reference,
                    ...($multiBranch ? [$r->branch?->name] : []), $r->received_date?->format('d/m/Y'), __($r->status->label()), $this->money($r->total)];
            }
        })();

        return new ReportDocument(
            title: __('Goods received report'),
            scope: $context->branchLabel(null),
            period: null,
            filters: $this->filters([__('Reference') => $input['search'] ?? null]),
            summary: [
                [__('Goods receipts'), number_format((int) $all->n)],
                [__('Posted'), number_format((int) $posted->n)],
                [__('Posted value (incl. VAT)'), $this->money($posted->total)],
            ],
            sections: [new ReportSection(null, [
                ReportColumn::text(__('GRN number'), 1.2), ReportColumn::text(__('Supplier invoice'), 1.15), ReportColumn::text(__('Supplier'), 1.8),
                ReportColumn::text(__('Purchase order'), 1.15), ...($multiBranch ? [ReportColumn::text(__('Branch'), 1.1)] : []),
                ReportColumn::date(__('Date'), 1.0), ReportColumn::text(__('Status'), 0.95), ReportColumn::money(__('Total'), 1.2),
            ], $rows, [[__('Total (:n receipts)', ['n' => number_format((int) $all->n)]), '', '', '', ...($multiBranch ? [''] : []), '', '', $this->money($all->total)]],
                __('No goods receipts match these filters.'))],
            orientation: 'P',
            filename: 'goods-received',
        );
    }
}
