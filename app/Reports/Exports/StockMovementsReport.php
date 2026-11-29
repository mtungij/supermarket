<?php

namespace App\Reports\Exports;

use App\Enums\StockMovementType;
use App\Models\StockMovement;
use App\Models\User;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** The immutable stock ledger of the current branch (read-only). */
class StockMovementsReport extends BaseReport
{
    public function permitted(User $user): bool
    {
        return $user->can('inventory.view');
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:64'],
            'type' => ['nullable', Rule::enum(StockMovementType::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** THE Stock movements page query (also used by MovementIndex). */
    public static function query(int $branchId, array $filters, string $tz): Builder
    {
        $term = addcslashes(trim((string) ($filters['search'] ?? '')), '%_');
        $type = (string) ($filters['type'] ?? '');
        $from = (string) ($filters['from'] ?? '');
        $to = (string) ($filters['to'] ?? '');

        return StockMovement::query()->where('branch_id', $branchId)
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('reference', 'like', '%'.strtoupper($term).'%')
                ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', strtoupper($term).'%'))))
            ->when($type !== '' && StockMovementType::tryFrom($type), fn ($q) => $q->where('type', $type))
            ->when($from !== '', fn ($q) => $q->where('occurred_at', '>=', Carbon::parse($from, $tz)->startOfDay()->utc()))
            ->when($to !== '', fn ($q) => $q->where('occurred_at', '<=', Carbon::parse($to, $tz)->endOfDay()->utc()))
            ->latest('occurred_at')->latest('id');
    }

    public function rowCount(ReportContext $context, array $input): int
    {
        return self::query($context->currentBranch()->id, $input, $context->timezone())->count();
    }

    public function document(ReportContext $context, array $input): ReportDocument
    {
        $tz = $context->timezone();
        $branch = $context->currentBranch();
        $query = self::query($branch->id, $input, $tz);
        $t = (clone $query)->reorder()->toBase()->selectRaw('count(*) n,
            coalesce(sum(case when quantity > 0 then total_cost end), 0) value_in,
            coalesce(sum(case when quantity < 0 then total_cost end), 0) value_out')->first();

        $rows = (function () use ($query, $tz) {
            foreach ($query->with(['product:id,name,sku,base_unit_id', 'product.baseUnit:id,name', 'location:id,name', 'batch:id,batch_number', 'performer:id,name'])->lazy(1000) as $m) {
                yield [
                    $this->date($m->occurred_at, $tz, 'd/m/Y H:i'),
                    $m->product?->name,
                    __($m->type->label()),
                    trim(__((string) $m->location?->name).($m->batch ? ' · '.$m->batch->batch_number : '')),
                    (Decimal::isPositive((string) $m->quantity) ? '+' : '').$this->qty($m->quantity, $m->product?->baseUnit?->name),
                    $this->money($m->unit_cost),
                    $this->money($m->total_cost),
                    $this->qty($m->balance_after),
                    trim($m->reference.($m->performer ? ' · '.$m->performer->name : '')),
                ];
            }
        })();
        $type = StockMovementType::tryFrom((string) ($input['type'] ?? ''));

        return new ReportDocument(
            title: __('Stock movements report'),
            scope: $branch->name,
            period: $this->period($input['from'] ?? null, $input['to'] ?? null),
            filters: $this->filters([__('Search') => $input['search'] ?? null, __('Type') => $type ? __($type->label()) : null]),
            summary: [
                [__('Movements'), number_format((int) $t->n)],
                [__('Stock in (at cost)'), $this->money($t->value_in)],
                [__('Stock out (at cost)'), $this->money($t->value_out)],
                [__('Net value change'), $this->money(bcadd((string) $t->value_in, (string) $t->value_out, 2))],
            ],
            sections: [new ReportSection(null, [
                ReportColumn::date(__('Date'), 1.3), ReportColumn::text(__('Product'), 1.9), ReportColumn::text(__('Type'), 1.0),
                ReportColumn::text(__('Location / batch'), 1.35), ReportColumn::qty(__('Quantity'), 1.0), ReportColumn::money(__('Unit cost'), 0.9),
                ReportColumn::money(__('Value'), 1.0), ReportColumn::qty(__('Balance after'), 0.8), ReportColumn::text(__('Reference / user'), 1.9),
            ], $rows, [[__('Total (:n movements)', ['n' => number_format((int) $t->n)]), '', '', '', '', '', $this->money(bcadd((string) $t->value_in, (string) $t->value_out, 2)), '', '']],
                __('No movements match these filters.'))],
            orientation: 'L',
            filename: 'stock-movements',
        );
    }
}
