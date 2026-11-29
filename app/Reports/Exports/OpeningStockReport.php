<?php

namespace App\Reports\Exports;

use App\Enums\OpeningStockStatus;
use App\Models\OpeningStock;
use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/** Opening stock documents (stock owned before using ShopPilot) over the accessible branches. */
class OpeningStockReport extends BaseReport
{
    public function permitted(User $user): bool
    {
        return $user->can('inventory.view');
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(OpeningStockStatus::class)],
            'branch' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** Branch-scoped base (cards) of the Opening stock page. */
    public static function scope(ReportContext|array $branchIds, ?string $branch = null): Builder
    {
        return OpeningStock::query()->whereIn('branch_id', $branchIds instanceof ReportContext ? $branchIds->branchIds($branch) : $branchIds);
    }

    /** THE list query of the Opening stock page (also used by OpeningStockIndex). */
    public static function query(Builder $scope, array $filters): Builder
    {
        $status = (string) ($filters['status'] ?? '');
        $search = strtoupper(trim((string) ($filters['search'] ?? '')));

        return (clone $scope)
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where('reference', 'like', '%'.addcslashes($search, '%_').'%'))
            ->latest('id');
    }

    public function rowCount(ReportContext $context, array $input): int
    {
        return self::query(self::scope($context, $input['branch'] ?? null), $input)->count();
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        $query = self::query(self::scope($context, $input['branch'] ?? null), $input);
        $byStatus = (clone $query)->reorder()->toBase()->groupBy('status')->selectRaw('status, count(*) n, coalesce(sum(total_value),0) value, coalesce(sum(line_count),0) line_total')->get()->keyBy('status');
        $posted = $byStatus[OpeningStockStatus::Posted->value] ?? (object) ['n' => 0, 'value' => '0', 'line_total' => 0];

        $rows = (function () use ($query) {
            foreach ($query->with(['branch:id,name', 'location:id,name', 'creator:id,name', 'poster:id,name'])->lazy(500) as $d) {
                yield [$d->reference.($d->source === 'import' ? ' · '.__('import') : ''), trim(($d->branch?->name ?? '').' · '.__((string) $d->location?->name), ' ·'),
                    $d->opening_date?->format('d/m/Y'), number_format((int) $d->line_count), __($d->status->label()),
                    trim(($d->creator?->name ?? '—').($d->poster ? ' / '.$d->poster->name : '')), $this->money($d->total_value)];
            }
        })();
        $n = (int) $byStatus->sum('n');

        return new ReportDocument(
            title: __('Opening stock report'),
            scope: $context->branchLabel($input['branch'] ?? null),
            period: null,
            filters: $this->filters([
                __('Status') => ($s = OpeningStockStatus::tryFrom((string) ($input['status'] ?? ''))) ? __($s->label()) : null,
                __('Reference') => $input['search'] ?? null,
            ]),
            summary: [
                [__('Documents'), number_format($n)],
                [__('Posted'), number_format((int) $posted->n)],
                [__('Posted value'), $this->money($posted->value)],
                [__('Drafts'), number_format((int) ($byStatus[OpeningStockStatus::Draft->value]->n ?? 0))],
            ],
            sections: [new ReportSection(null, [
                ReportColumn::text(__('Reference'), 1.3), ReportColumn::text(__('Branch / location'), 1.5), ReportColumn::date(__('Date'), 1.0),
                ReportColumn::int(__('Products'), 0.8), ReportColumn::text(__('Status'), 0.9), ReportColumn::text(__('Created / posted by'), 1.4), ReportColumn::money(__('Value'), 1.25),
            ], $rows, [[__('Total (:n documents)', ['n' => number_format($n)]), '', '', number_format((int) $byStatus->sum('line_total')), '', '', $this->money($byStatus->reduce(fn ($c, $g) => bcadd($c, (string) $g->value, 2), '0'))]],
                __('No opening stock documents match these filters.'))],
            orientation: 'P',
            filename: 'opening-stock',
        );
    }
}
