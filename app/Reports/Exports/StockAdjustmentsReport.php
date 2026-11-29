<?php

namespace App\Reports\Exports;

use App\Enums\StockAdjustmentStatus;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentLine;
use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/** Stock adjustments of the current branch, one row per product line. */
class StockAdjustmentsReport extends BaseReport
{
    public function permitted(User $user): bool
    {
        return $user->can('inventory.view');
    }

    public function rules(): array
    {
        return ['status' => ['nullable', Rule::enum(StockAdjustmentStatus::class)]];
    }

    /** THE Stock adjustments page query (also used by AdjustmentIndex). */
    public static function query(int $branchId, array $filters): Builder
    {
        $status = (string) ($filters['status'] ?? '');

        return StockAdjustment::query()->where('branch_id', $branchId)
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->latest('id');
    }

    private function lines(ReportContext $context, array $input): Builder
    {
        return StockAdjustmentLine::query()->whereIn('stock_adjustment_id', self::query($context->currentBranch()->id, $input)->reorder()->select('id'));
    }

    public function rowCount(ReportContext $context, array $input): int
    {
        return $this->lines($context, $input)->count();
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        $branch = $context->currentBranch();
        $tz = $context->timezone();
        $query = self::query($branch->id, $input);
        $v = $this->lines($context, $input)->toBase()->selectRaw("coalesce(sum(case when direction = 'in' then round(quantity_base * coalesce(unit_cost_base, 0), 2) end), 0) vin,
            coalesce(sum(case when direction = 'out' then round(quantity_base * coalesce(unit_cost_base, 0), 2) end), 0) vout")->first();
        $n = (clone $query)->reorder()->count();

        $rows = (function () use ($query, $tz) {
            foreach ($query->with(['location:id,name', 'requester:id,name', 'approver:id,name', 'lines.product:id,name,base_unit_id', 'lines.product.baseUnit:id,name', 'lines.batch:id,batch_number'])->lazy(200) as $a) {
                foreach ($a->lines as $l) {
                    $out = $l->direction->value === 'out';
                    yield [$a->reference, $this->date($a->posted_at ?? $a->submitted_at ?? $a->created_at, $tz), __($a->reason->label()), __((string) $a->location?->name),
                        __($a->status->label()), $l->product?->name.($l->batch ? ' ('.$l->batch->batch_number.')' : ''),
                        ($out ? '-' : '+').$this->qty($l->quantity_base, $l->product?->baseUnit?->name),
                        $l->unit_cost_base === null ? '' : ($out ? '-' : '').$this->money(Decimal::round(Decimal::mul((string) $l->quantity_base, (string) $l->unit_cost_base), Decimal::MONEY)),
                        ($a->approver ?? $a->requester)?->name ?? '—'];
                }
            }
        })();
        $status = StockAdjustmentStatus::tryFrom((string) ($input['status'] ?? ''));
        $net = Decimal::sub((string) $v->vin, (string) $v->vout, Decimal::MONEY);

        return new ReportDocument(
            title: __('Stock adjustments report'),
            scope: $branch->name,
            period: null,
            filters: $this->filters([__('Status') => $status ? __($status->label()) : null]),
            summary: [
                [__('Adjustments'), number_format($n)],
                [__('Stock added at cost'), $this->money($v->vin)],
                [__('Stock removed at cost'), $this->money($v->vout)],
                [__('Net value change'), $this->money($net)],
            ],
            sections: [new ReportSection(null, [
                ReportColumn::text(__('Reference'), 1.1), ReportColumn::date(__('Date'), 0.8), ReportColumn::text(__('Reason'), 1.1), ReportColumn::text(__('Location'), 1.0),
                ReportColumn::text(__('Status'), 1.0), ReportColumn::text(__('Product'), 2.2), ReportColumn::qty(__('Quantity'), 0.9),
                ReportColumn::money(__('Value at cost'), 1.0), ReportColumn::text(__('Posted by'), 1.4),
            ], $rows, [[__('Total (net)'), '', '', '', '', '', '', $this->money($net), '']], __('No adjustments match these filters.'))],
            orientation: 'L',
            filename: 'stock-adjustments',
        );
    }
}
