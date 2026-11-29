<?php

namespace App\Reports\Exports;

use App\Enums\StockTransferStatus;
use App\Models\StockTransfer;
use App\Models\StockTransferLine;
use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/** Transfers in and out of the current branch, one row per product line. */
class StockTransfersReport extends BaseReport
{
    public function permitted(User $user): bool
    {
        return $user->can('inventory.view');
    }

    public function rules(): array
    {
        return ['status' => ['nullable', Rule::enum(StockTransferStatus::class)]];
    }

    /** THE Stock transfers page query (also used by TransferIndex). */
    public static function query(int $branchId, array $filters): Builder
    {
        $status = (string) ($filters['status'] ?? '');

        return StockTransfer::query()
            ->where(fn ($q) => $q->where('source_branch_id', $branchId)->orWhere('destination_branch_id', $branchId))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->latest('id');
    }

    private function lines(ReportContext $context, array $input): Builder
    {
        return StockTransferLine::query()->whereIn('stock_transfer_id', self::query($context->currentBranch()->id, $input)->reorder()->select('id'));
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
        $value = (string) $this->lines($context, $input)->toBase()->selectRaw('coalesce(sum(round(quantity_base * coalesce(unit_cost_base, 0), 2)), 0) v')->value('v');
        $counts = (clone $query)->reorder()->toBase()->selectRaw('count(*) n, coalesce(sum(source_branch_id = ?), 0) outgoing', [$branch->id])->first();

        $rows = (function () use ($query, $branch, $tz) {
            foreach ($query->with(['sourceBranch:id,name', 'destinationBranch:id,name', 'sourceLocation:id,name', 'destinationLocation:id,name',
                'lines.product:id,name,base_unit_id', 'lines.product.baseUnit:id,name'])->lazy(200) as $t) {
                $outgoing = $t->source_branch_id === $branch->id;
                foreach ($t->lines as $l) {
                    yield [$t->reference, $this->date($t->dispatched_at ?? $t->created_at, $tz), $outgoing ? __('Outgoing') : __('Incoming'),
                        $t->sourceBranch?->name.' / '.__((string) $t->sourceLocation?->name).' → '.$t->destinationBranch?->name.' / '.__((string) $t->destinationLocation?->name),
                        __($t->status->label()), $l->product?->name, $this->qty($l->quantity_base, $l->product?->baseUnit?->name),
                        $l->unit_cost_base === null ? '' : $this->money(Decimal::round(Decimal::mul((string) $l->quantity_base, (string) $l->unit_cost_base), Decimal::MONEY))];
                }
            }
        })();
        $status = StockTransferStatus::tryFrom((string) ($input['status'] ?? ''));

        return new ReportDocument(
            title: __('Stock transfers report'),
            scope: $branch->name,
            period: null,
            filters: $this->filters([__('Status') => $status ? __($status->label()) : null]),
            summary: [
                [__('Transfers'), number_format((int) $counts->n)],
                [__('Outgoing'), number_format((int) $counts->outgoing)],
                [__('Incoming'), number_format((int) $counts->n - (int) $counts->outgoing)],
                [__('Value at cost'), $this->money($value)],
            ],
            sections: [new ReportSection(null, [
                ReportColumn::text(__('Reference'), 1.1), ReportColumn::date(__('Date'), 0.8), ReportColumn::text(__('Direction'), 0.8),
                ReportColumn::text(__('From → To'), 2.4), ReportColumn::text(__('Status'), 0.9), ReportColumn::text(__('Product'), 2.0),
                ReportColumn::qty(__('Quantity'), 0.9), ReportColumn::money(__('Value at cost'), 1.0),
            ], $rows, [[__('Total'), '', '', '', '', '', '', $this->money($value)]], __('No transfers match these filters.'))],
            orientation: 'L',
            filename: 'stock-transfers',
        );
    }
}
