<?php

namespace App\Reports;

/**
 * One table column of a PDF report. `width` is a relative weight (scaled
 * to the printable width). Cells arrive already formatted as strings; the
 * type only drives alignment and the red colour of negative numbers.
 */
final class ReportColumn
{
    public function __construct(
        public readonly string $label,
        public readonly float $width = 1.0,
        public readonly string $type = 'text',   // text | money | qty | int | percent | date | status
        public readonly bool $wrap = true,       // text wraps onto more lines instead of being cut
        public readonly float $minWidth = 0.0,   // mm: never narrower (e.g. a date must not break mid-number)
    ) {}

    public static function text(string $label, float $width = 1.0, bool $wrap = true): self
    {
        return new self($label, $width, 'text', $wrap);
    }

    public static function money(string $label, float $width = 1.0): self
    {
        return new self($label, $width, 'money', false);
    }

    public static function qty(string $label, float $width = 0.8): self
    {
        return new self($label, $width, 'qty', false);
    }

    public static function int(string $label, float $width = 0.6): self
    {
        return new self($label, $width, 'int', false);
    }

    public static function percent(string $label, float $width = 0.6): self
    {
        return new self($label, $width, 'percent', false);
    }

    /** A short state word (Profit / Loss ...) coloured by the row's tone. */
    public static function status(string $label, float $width = 0.9): self
    {
        return new self($label, $width, 'status');
    }

    public static function date(string $label, float $width = 0.9): self
    {
        return new self($label, $width, 'date', true, 22.0);      // "dd/mm/yyyy" at 9 pt, plus padding
    }

    public function numeric(): bool
    {
        return in_array($this->type, ['money', 'qty', 'int', 'percent'], true);
    }
}
