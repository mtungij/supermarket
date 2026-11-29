<?php

namespace App\Reports\Pdf;

use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;

/**
 * Draws any ReportDocument as an A4 PDF with TCPDF's direct cell API (no
 * HTML layout engine: memory grows with the output, not with a DOM, so tens
 * of thousands of rows fit in a 128 MB worker). Every page carries the
 * company, report title, generation time in the company timezone and
 * "Page x of y"; the table header repeats on every page.
 *
 * The document is built in memory and returned as a string: nothing is
 * written to public storage. TCPDF's own scratch directory (only used for
 * images, which reports do not contain) is pinned to a private path.
 */
class PdfRenderer
{
    private const BODY = 9.0;

    private const ROW = 6.4;

    private const LINE = 4.1;          // one wrapped text line at BODY size (mm)

    /** Long text wraps instead of being cut; only pathological cells beyond this are shortened. */
    private const MAX_LINES = 8;

    private ShopPilotPdf $pdf;

    /** @var list<array{col: ReportColumn, w: float}> */
    private array $layout = [];

    private ?ReportSection $section = null;

    /** Current ink: true = red, false = body colour, null = something else (forces the next change). */
    private ?bool $red = null;

    /** Tone of the row being drawn ('loss' | 'profit' | null). */
    private ?string $tone = null;

    public function render(ReportDocument $doc, ReportContext $context): string
    {
        self::configure();

        $tz = $context->timezone();
        $pdf = $this->pdf = new ShopPilotPdf($doc->orientation === 'L' ? 'L' : 'P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->meta = [
            'company' => $context->company->name,
            'title' => $doc->title,
            'scope' => $doc->scope,
            'generated' => __('Printed :time by :user', [
                'time' => now()->setTimezone($tz)->format('d/m/Y H:i'), 'user' => $context->user->name,
            ]),
        ];
        $pdf->SetCreator('ShopPilot');
        $pdf->SetAuthor($context->company->name);
        $pdf->SetTitle($doc->title.' - '.$doc->scope);
        $pdf->SetMargins(14, 20, 14);
        $pdf->SetHeaderMargin(7);
        $pdf->SetFooterMargin(9);
        $pdf->SetAutoPageBreak(false, 15);    // breaks are placed by ensure() so the table header can repeat
        $pdf->setFontSubsetting(true);
        $pdf->SetFont(ShopPilotPdf::FONT, '', self::BODY);
        $pdf->AddPage();

        $this->cover($doc, $context);
        $last = array_key_last($doc->sections);
        foreach ($doc->sections as $i => $section) {
            // the closing note stays on the same page as the last totals row (no page with only a note)
            $this->section($section, $i === $last ? $this->notesHeight($doc->notes) : 0.0);
        }
        if ($doc->notes !== []) {
            $this->notes($doc->notes, 4);
        }

        return $pdf->Output('', 'S');
    }

    public static function configure(): void
    {
        if (! defined('K_TCPDF_EXTERNAL_CONFIG')) {
            $dir = storage_path('framework/cache/pdf/');
            if (! is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            define('K_TCPDF_EXTERNAL_CONFIG', true);
            define('K_PATH_CACHE', $dir);
            define('K_TCPDF_CALLS_IN_HTML', false);
            define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
        }
    }

    /** Title, then company / branch / date / currency, any filters, and at most a few headline figures. */
    private function cover(ReportDocument $doc, ReportContext $context): void
    {
        $pdf = $this->pdf;
        $width = $this->printable();

        $pdf->SetFont(ShopPilotPdf::FONT, 'B', 16);
        $this->ink(4, 120, 87);
        $pdf->MultiCell($width, 8, mb_strtoupper($doc->title), 0, 'L', false, 1);
        $pdf->Ln(0.5);
        $pdf->SetFont(ShopPilotPdf::FONT, 'B', 11);
        $this->ink(15, 23, 42);
        $pdf->MultiCell($width, 5.5, $context->company->name, 0, 'L', false, 1);
        $pdf->SetFont(ShopPilotPdf::FONT, '', 9.5);
        $this->ink(51, 65, 85);
        $parts = [__('Branch: :branch', ['branch' => $doc->scope])];
        if ($doc->period) {
            $parts[] = $doc->period;
        }
        $parts[] = __('Currency: :currency', ['currency' => $context->currency()]);
        $pdf->MultiCell($width, 5, implode('   ·   ', $parts), 0, 'L', false, 1);
        if ($doc->filters !== []) {
            $filters = [];
            foreach ($doc->filters as $label => $value) {
                $filters[] = $label.': '.$value;
            }
            $pdf->MultiCell($width, 5, __('Filters').': '.implode('   ·   ', $filters), 0, 'L', false, 1);
        }
        $pdf->Ln(3);

        if ($doc->summary !== []) {
            $perRow = min(4, count($doc->summary));
            $gap = 3.0;
            $boxW = ($width - $gap * ($perRow - 1)) / $perRow;
            foreach (array_chunk($doc->summary, $perRow) as $chunk) {
                $pdf->SetFont(ShopPilotPdf::FONT, '', 8.5);
                $labelH = max(array_map(fn ($s) => min(3, $pdf->getNumLines($s[0], $boxW - 6)), $chunk)) * 3.8;
                $boxH = 4 + $labelH + 8;
                $this->ensure($boxH + $gap, false);
                $y = $pdf->GetY();
                foreach ($chunk as $i => [$label, $value]) {
                    $x = $pdf->getMargins()['left'] + $i * ($boxW + $gap);
                    $pdf->SetFillColor(240, 253, 244);
                    $pdf->SetDrawColor(187, 247, 208);
                    $pdf->RoundedRect($x, $y, $boxW, $boxH, 2, '1111', 'DF');
                    $pdf->SetFont(ShopPilotPdf::FONT, '', 8.5);
                    $this->ink(71, 85, 105);
                    $pdf->MultiCell($boxW - 6, 3.8, $label, 0, 'L', false, 1, $x + 3, $y + 2.5, true, 0, false, true, $labelH, 'T');
                    $pdf->SetXY($x + 3, $y + 3 + $labelH);
                    $pdf->SetFont(ShopPilotPdf::FONT, 'B', 13);
                    $this->color($value, 'money');
                    $pdf->Cell($boxW - 6, 6.5, $value, 0, 0, 'L', false, '', 1);
                }
                $this->ink(15, 23, 42);
                $pdf->SetY($y + $boxH + $gap);
            }
            $pdf->Ln(2);
        }
    }

    private function section(ReportSection $section, float $keepWith = 0.0): void
    {
        $pdf = $this->pdf;
        $this->section = $section;
        $this->layout = $this->widths($section->columns);

        if ($section->title) {
            $this->ensure(8 + self::ROW * 3, false);
            $pdf->SetFont(ShopPilotPdf::FONT, 'B', 11);
            $pdf->Cell($this->printable(), 8, $section->title, 0, 1, 'L');
        } else {
            $this->ensure(self::ROW * 3, false);
        }
        $this->tableHeader();

        $pdf->SetFont(ShopPilotPdf::FONT, '', self::BODY);
        $n = 0;
        foreach ($section->rows as $row) {
            $this->row($row, $n++ % 2 === 1, false);
        }
        if ($n === 0) {
            $this->ink(100, 116, 139);
            $pdf->Cell($this->printable(), 10, $section->emptyText ?? __('No records match these filters.'), 'B', 1, 'C');
            $this->ink(15, 23, 42);
        }
        if ($section->totals !== [] || $keepWith > 0) {
            $this->ensure(self::ROW * count($section->totals) + $keepWith + 6, true);
        }
        foreach ($section->totals as $i => $total) {
            $pdf->SetFont(ShopPilotPdf::FONT, 'B', self::BODY);
            $this->row($total, false, $i === 0, true);
        }
        $pdf->SetFont(ShopPilotPdf::FONT, '', self::BODY);
        if ($section->notes !== []) {
            $this->notes($section->notes, 1.5);
        }
        $pdf->Ln(6);
        $this->section = null;
    }

    private function tableHeader(): void
    {
        $pdf = $this->pdf;
        $pdf->SetFont(ShopPilotPdf::FONT, 'B', 8.5);
        $pdf->SetFillColor(4, 120, 87);
        $this->ink(255, 255, 255);
        $h = 0.0;
        foreach ($this->layout as $c) {
            $h = max($h, $pdf->getNumLines($c['col']->label, $c['w']) * 3.9 + 3);
        }
        $y = $pdf->GetY();
        $x = $pdf->getMargins()['left'];
        foreach ($this->layout as $c) {
            $pdf->MultiCell($c['w'], $h, $c['col']->label, 0, $c['col']->numeric() ? 'R' : 'L', true, 0, $x, $y, true, 0, false, true, $h, 'M');
            $x += $c['w'];
        }
        $pdf->SetY($y + $h);
        $this->ink(15, 23, 42);
        $pdf->SetFont(ShopPilotPdf::FONT, '', self::BODY);
    }

    /**
     * @param  list<string|null>  $cells
     * @param  bool  $span  total rows: a label flows over the empty cells to its right
     */
    private function row(array $cells, bool $zebra, bool $totalLine, bool $span = false): void
    {
        $pdf = $this->pdf;
        $this->tone = $cells['_tone'] ?? null;
        unset($cells['_tone']);
        $lines = 1;
        $texts = [];
        $layout = $this->layout;
        $count = count($layout);
        $widths = array_column($layout, 'w');
        for ($i = 0; $i < $count; $i++) {
            if ($widths[$i] === 0.0) {
                continue;                                  // already covered by a label to the left
            }
            if ($span && trim((string) ($cells[$i] ?? '')) !== '' && ! $layout[$i]['col']->numeric()) {
                for ($j = $i + 1; $j < $count && trim((string) ($cells[$j] ?? '')) === ''; $j++) {
                    $widths[$i] += $layout[$j]['w'];
                    $widths[$j] = 0.0;
                }
            }
        }
        foreach ($layout as $i => $c) {
            $c['w'] = $widths[$i] ?: $c['w'];
            $text = trim((string) ($cells[$i] ?? ''));
            if ($widths[$i] === 0.0) {
                $texts[$i] = '';

                continue;
            }
            if ($c['col']->wrap && $text !== '') {
                // fast path: one width measurement settles the common single-line case
                $n = (! str_contains($text, "\n") && $pdf->GetStringWidth($text) <= $c['w'] - 2.2) ? 1 : $pdf->getNumLines($text, $c['w']);
                if ($n > self::MAX_LINES) {
                    $text = mb_substr($text, 0, max(1, (int) floor(mb_strlen($text) * self::MAX_LINES / $n) - 1)).'…';
                    $n = self::MAX_LINES;
                }
                $lines = max($lines, $n);
            }
            $texts[$i] = $text;
        }
        $h = $lines === 1 ? self::ROW : $lines * self::LINE + 2.2;
        $this->ensure($h, true);

        $y = $pdf->GetY();
        $x = $pdf->getMargins()['left'];
        if ($this->tone === 'loss') {
            $pdf->SetFillColor(254, 242, 242);              // subtle red: this line would sell below cost
            $zebra = true;
        } else {
            $pdf->SetFillColor(248, 250, 252);
        }
        if ($totalLine) {
            $pdf->SetDrawColor(15, 23, 42);
            $pdf->Line($x, $y, $x + $this->printable(), $y);
        }
        foreach ($layout as $i => $c) {
            $col = $c['col'];
            $w = $widths[$i];
            if ($w === 0.0) {
                continue;                                  // covered by a spanning label
            }
            $this->color($texts[$i], $col->type);
            $align = $col->numeric() ? 'R' : 'L';
            if ($lines > 1) {
                // tall row: every cell is placed explicitly (MultiCell moves the cursor)
                if ($col->wrap) {
                    $pdf->MultiCell($w, $h, $texts[$i], 0, $align, $zebra, 0, $x, $y, true, 0, false, true, $h, 'M');
                } else {
                    $pdf->SetXY($x, $y);
                    $pdf->Cell($w, $h, $texts[$i], 0, 0, $align, $zebra, '', $col->numeric() ? 1 : 0, false, 'T', 'C');
                }
            } else {
                $pdf->Cell($w, $h, $texts[$i], 0, 0, $align, $zebra, '', $col->numeric() ? 1 : 0, false, 'T', 'C');   // cursor moves right
            }
            $x += $w;
        }
        $this->tone = null;
        $this->color('', 'text');
        $pdf->SetY($y + $h);
    }

    /** @param list<string> $notes */
    private function notesHeight(array $notes): float
    {
        if ($notes === []) {
            return 0.0;
        }
        $pdf = $this->pdf;
        $font = [$pdf->getFontStyle(), $pdf->getFontSizePt()];
        $pdf->SetFont(ShopPilotPdf::FONT, 'I', 8.5);
        $h = 4.0;
        foreach ($notes as $note) {
            $h += $pdf->getNumLines($note, $this->printable()) * 4 + 1;
        }
        $pdf->SetFont(ShopPilotPdf::FONT, $font[0], $font[1]);

        return $h;
    }

    /** @param list<string> $notes */
    private function notes(array $notes, float $before): void
    {
        $pdf = $this->pdf;
        $pdf->Ln($before);
        $pdf->SetFont(ShopPilotPdf::FONT, 'I', 8.5);
        $this->ink(71, 85, 105);
        foreach ($notes as $note) {
            $h = $pdf->getNumLines($note, $this->printable()) * 4;
            $this->ensure($h + 1, false);
            $pdf->MultiCell($this->printable(), 4, $note, 0, 'L', false, 1);
            $pdf->Ln(1);
        }
        $this->ink(15, 23, 42);
        $pdf->SetFont(ShopPilotPdf::FONT, '', self::BODY);
    }

    /** New page when $h does not fit; inside a table the column header is repeated. */
    private function ensure(float $h, bool $inTable): void
    {
        $pdf = $this->pdf;
        if ($pdf->GetY() + $h <= $pdf->getPageHeight() - $pdf->getBreakMargin()) {
            return;
        }
        $font = [$pdf->getFontStyle(), $pdf->getFontSizePt()];
        $pdf->AddPage();
        if ($inTable && $this->section !== null) {
            $this->tableHeader();
        }
        $pdf->SetFont(ShopPilotPdf::FONT, $font[0], $font[1]);
    }

    /**
     * Column widths from the relative weights, then every column raised to its
     * minimum (dates) with the room taken from the widest text column.
     *
     * @param  list<ReportColumn>  $columns
     */
    private function widths(array $columns): array
    {
        $total = array_sum(array_map(fn (ReportColumn $c) => $c->width, $columns)) ?: 1;
        $layout = array_map(fn (ReportColumn $c) => ['col' => $c, 'w' => $this->printable() * $c->width / $total], $columns);
        foreach ($layout as $i => $c) {
            $short = $c['col']->minWidth - $c['w'];
            if ($short <= 0) {
                continue;
            }
            $donor = null;
            foreach ($layout as $j => $d) {
                if ($j !== $i && $d['col']->type === 'text' && ($donor === null || $d['w'] > $layout[$donor]['w'])) {
                    $donor = $j;
                }
            }
            if ($donor !== null && $layout[$donor]['w'] - $short >= 20) {
                $layout[$donor]['w'] -= $short;
                $layout[$i]['w'] += $short;
            }
        }

        return $layout;
    }

    private function printable(): float
    {
        $m = $this->pdf->getMargins();

        return $this->pdf->getPageWidth() - $m['left'] - $m['right'];
    }

    private function ink(int $r, int $g, int $b): void
    {
        $this->pdf->SetTextColor($r, $g, $b);
        $this->red = null;
    }

    /** Negative amounts / margins in red, so losses stand out (colour operators only on change). */
    private function color(string $text, string $type): void
    {
        if ($type === 'status' && $text !== '' && $this->tone !== null) {
            $this->tone === 'loss' ? $this->pdf->SetTextColor(185, 28, 28) : $this->pdf->SetTextColor(4, 120, 87);
            $this->red = null;

            return;
        }
        $negative = $type !== 'text' && $type !== 'date' && $type !== 'status' && $text !== '' && ($text[0] === '-' || str_starts_with($text, '−'));
        if ($negative !== $this->red) {
            $this->red = $negative;
            $negative ? $this->pdf->SetTextColor(185, 28, 28) : $this->pdf->SetTextColor(15, 23, 42);
        }
    }
}
