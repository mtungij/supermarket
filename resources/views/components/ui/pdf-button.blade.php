@props(['report', 'params' => [], 'label' => null])
{{-- Download the page as PDF with its CURRENT filters; the server re-checks permission and tenant scope. --}}
<a href="{{ route('reports.pdf', ['report' => $report] + array_filter($params, fn ($v) => $v !== null && $v !== '')) }}"
   {{ $attributes->merge(['class' => 'btn btn-secondary']) }} data-pdf-download="{{ $report }}" rel="nofollow">
    <x-icon name="download" /> {{ $label ?? __('Download PDF') }}
</a>
