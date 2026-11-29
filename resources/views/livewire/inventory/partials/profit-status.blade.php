{{-- Profit / Loss / Break-even badge for the Stock & Profit report (status from StockValuation). --}}
@php($label = \App\Reports\Exports\StockOnHandReport::statusLabel($status))
@switch($status)
    @case('profit')<x-ui.badge color="green">{{ $label }}</x-ui.badge>@break
    @case('loss')<x-ui.badge color="red">{{ $label }}</x-ui.badge>@break
    @case('break_even')<x-ui.badge color="slate">{{ $label }}</x-ui.badge>@break
    @case('cost_missing')
    @case('price_missing')<x-ui.badge color="amber">{{ $label }}</x-ui.badge>@break
    @default<span class="text-slate-400">—</span>
@endswitch
