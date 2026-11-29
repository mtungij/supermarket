<?php

namespace App\Reports\Exports;

use App\Reports\PdfReport;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** Formatting helpers shared by the PDF reports (cells are pre-formatted strings). */
abstract class BaseReport implements PdfReport
{
    protected function money(string|int|null $value): string
    {
        return Decimal::format((string) ($value ?? '0'));
    }

    protected function qty(string|int|null $value, ?string $unit = null): string
    {
        $q = Decimal::trim(Decimal::round((string) ($value ?? '0'), Decimal::QTY));

        return $unit ? $q.' '.__($unit) : $q;
    }

    protected function percent(?string $value): string
    {
        return $value === null ? '—' : Decimal::trim($value).'%';
    }

    protected function date(CarbonInterface|string|null $value, string $tz, string $format = 'd/m/Y'): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return Carbon::parse($value)->setTimezone($tz)->format($format);
    }

    /** "Period: …" line for a [from, to] pair of Y-m-d strings (either may be empty). */
    protected function period(?string $from, ?string $to): string
    {
        $f = $from ? Carbon::parse($from)->format('d/m/Y') : null;
        $t = $to ? Carbon::parse($to)->format('d/m/Y') : null;

        return __('Period: :period', ['period' => match (true) {
            $f && $t => $f === $t ? $f : $f.' – '.$t,
            (bool) $f => __('from :date', ['date' => $f]),
            (bool) $t => __('up to :date', ['date' => $t]),
            default => __('All dates'),
        }]);
    }

    /** @param array<string, ?string> $pairs label => value; empty values are dropped */
    protected function filters(array $pairs): array
    {
        return array_filter($pairs, fn ($v) => $v !== null && $v !== '');
    }

    /** Escape a LIKE term. */
    protected function like(?string $term): string
    {
        return addcslashes(trim((string) $term), '%_\\');
    }
}
