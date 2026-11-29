<?php

namespace Tests\Concerns;

/**
 * Minimal text extraction for the PDFs ShopPilot renders (TCPDF, Unicode
 * font): content streams are Flate-compressed and every text run is a
 * UTF-16BE string inside a TJ operator. Good enough to assert what a page
 * says; not a general PDF parser.
 */
trait ReadsPdf
{
    /** @return list<string> every stream's bytes, decompressed, located by its declared /Length (binary-safe) */
    protected function pdfStreams(string $pdf): array
    {
        preg_match_all('/\/Length (\d+)[^>]*>>\s*stream\r?\n/', $pdf, $m, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m[0] as $i => [$header, $offset]) {
            $raw = substr($pdf, $offset + strlen($header), (int) $m[1][$i][0]);
            $out[] = @gzuncompress($raw) ?: $raw;
        }

        return $out;
    }

    /** @return list<string> text runs in drawing order */
    protected function pdfTexts(string $pdf): array
    {
        $this->assertStringStartsWith('%PDF-', $pdf);
        $runs = [];
        foreach ($this->pdfStreams($pdf) as $data) {
            if (! str_contains($data, 'TJ')) {
                continue;
            }
            preg_match_all('/\[\(((?:\\\\.|[^\\\\])*?)\)\]\s*TJ/s', $data, $m);
            foreach ($m[1] as $escaped) {
                $bytes = preg_replace_callback('/\\\\(.)/s', fn ($c) => match ($c[1]) {
                    'r' => "\r", 'n' => "\n", 't' => "\t", default => $c[1]
                }, $escaped);
                $runs[] = mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
            }
        }

        return $runs;
    }

    /** @return list<array{x: float, y: float, text: string}> text runs with their start position (pt) */
    protected function pdfRuns(string $pdf): array
    {
        $runs = [];
        foreach ($this->pdfStreams($pdf) as $data) {
            preg_match_all('/BT\s+(-?[\d.]+)\s+(-?[\d.]+)\s+Td\s+\[\(((?:\\\\.|[^\\\\])*?)\)\]\s*TJ/s', $data, $m, PREG_SET_ORDER);
            foreach ($m as [, $x, $y, $escaped]) {
                $bytes = preg_replace_callback('/\\\\(.)/s', fn ($c) => match ($c[1]) {
                    'r' => "\r", 'n' => "\n", 't' => "\t", default => $c[1]
                }, $escaped);
                $runs[] = ['x' => (float) $x, 'y' => (float) $y, 'text' => mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE')];
            }
        }

        return $runs;
    }

    /** All text runs joined by single spaces (wrapped cells read as one phrase). */
    protected function pdfText(string $pdf): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', $this->pdfTexts($pdf))));
    }

    /** Every content stream, decompressed (for raw checks). */
    protected function pdfRaw(string $pdf): string
    {
        return implode("\n", $this->pdfStreams($pdf));
    }

    /** @return array{0: float, 1: float} width, height of the first page in points */
    protected function pdfPageSize(string $pdf): array
    {
        preg_match('/\/MediaBox\s*\[\s*0+(?:\.0+)?\s+0+(?:\.0+)?\s+([\d.]+)\s+([\d.]+)\s*\]/', $pdf, $m);

        return [round((float) $m[1], 3), round((float) $m[2], 3)];
    }

    protected function pdfPages(string $pdf): int
    {
        return preg_match_all('/\/Type\s*\/Page[^s]/', $pdf);
    }
}
