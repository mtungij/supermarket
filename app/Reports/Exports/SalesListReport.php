<?php

namespace App\Reports\Exports;

use App\Models\PaymentMethod;
use App\Models\User;
use App\Reports\ReportContext;
use App\Services\Pos\MySalesReport;
use App\Services\Pos\SalesQueries;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * Shared by the two exports of the Sales page (/sales): the same visibility
 * as the page (SalesQueries::visibleTo: a cashier only ever gets their own
 * sales) and the same period / branch / cashier filters.
 */
abstract class SalesListReport extends BaseReport
{
    public function __construct(protected readonly SalesQueries $queries, protected readonly MySalesReport $report) {}

    public function permitted(User $user): bool
    {
        return $user->can('sales.view') || $user->can('sales.create');
    }

    public function rules(): array
    {
        return [
            'period' => ['nullable', Rule::in(MySalesReport::PERIODS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch' => ['nullable', 'uuid'],
            'cashier' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:64'],
            'customer' => ['nullable', 'string', 'max:100'],
            'method' => ['nullable', 'uuid'],
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string} UTC bounds + period label */
    protected function range(ReportContext $context, array $input): array
    {
        $tz = $context->timezone();
        $period = $input['period'] ?? 'today';
        try {
            [$from, $to] = $this->report->range($period, $tz, $input['from'] ?? null, $input['to'] ?? null);
        } catch (\InvalidArgumentException) {
            [$from, $to] = $this->report->range($period = 'today', $tz);
        }
        $label = $period === 'all' ? __('Period: :period', ['period' => __('All dates')]) : $this->period($from->setTimezone($tz)->toDateString(), $to->setTimezone($tz)->toDateString());

        return [$from, $to, $label];
    }

    protected function scoped(ReportContext $context, array $input): Builder
    {
        return $this->queries->filtered($context->user, ['branch' => $input['branch'] ?? null, 'cashier' => $input['cashier'] ?? null]);
    }

    protected function scope(ReportContext $context, array $input): string
    {
        $label = $context->branchLabel($input['branch'] ?? null);

        return $context->user->can('sales.view') ? $label : $label.' · '.__('My sales').' ('.$context->user->name.')';
    }

    /** @return array<string, string> */
    protected function appliedFilters(ReportContext $context, array $input): array
    {
        $cashier = ($input['cashier'] ?? null) && $context->user->can('sales.view')
            ? (string) User::query()->whereKey((int) $input['cashier'])->whereIn('id', $this->queries->visibleTo($context->user)->select('cashier_id'))->value('name') : null;

        return $this->filters([
            __('Cashier') => $cashier,
            __('Sale number') => $input['search'] ?? null,
            __('Customer') => $input['customer'] ?? null,
            __('Payment method') => ($input['method'] ?? null) ? PaymentMethod::query()->where('uuid', $input['method'])->value('name') : null,
        ]);
    }
}
