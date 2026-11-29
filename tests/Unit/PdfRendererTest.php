<?php

namespace Tests\Unit;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use App\Reports\Pdf\PdfRenderer;
use App\Reports\ReportColumn;
use App\Reports\ReportContext;
use App\Reports\ReportDocument;
use App\Reports\ReportSection;
use Illuminate\Database\Eloquent\Collection;
use Tests\Concerns\ReadsPdf;
use Tests\TestCase;

/** Layout rules of the shared PDF renderer (no database). */
class PdfRendererTest extends TestCase
{
    use ReadsPdf;

    private function render(array $rows, array $totals, array $columns, int $repeat = 1, array $notes = ['Note']): string
    {
        $company = new Company(['name' => 'Duka Test', 'currency' => 'TZS', 'timezone' => 'Africa/Dar_es_Salaam']);
        $user = new User(['name' => 'Tester']);
        $context = new ReportContext($company, null, $user, new CompanyUser, new Collection);
        $section = new ReportSection('Section', $columns, array_merge(...array_fill(0, $repeat, $rows)), $totals);

        return app(PdfRenderer::class)->render(new ReportDocument('Layout test', 'Main', 'Period: today', ['Category' => 'Drinks'],
            [['Total', '1,000.00']], [$section], $notes, 'L', 'layout'), $context);
    }

    public function test_total_labels_span_empty_cells_and_numbers_stay_in_their_columns(): void
    {
        $columns = [ReportColumn::text('Product', 2), ReportColumn::text('SKU', 1), ReportColumn::qty('Qty', 1), ReportColumn::int('Sales', 1), ReportColumn::money('Total', 1), ReportColumn::money('Profit', 1)];
        $pdf = $this->render([['Soap', 'SKU-1', '5', '2', '7,777.00', '-1,234.00']], [['Total: a long label that needs room', '', '5', '', '7,777.00', '-1,234.00']], $columns);

        $runs = collect($this->pdfRuns($pdf));
        foreach (['7,777.00', '-1,234.00', '5'] as $value) {
            $xs = $runs->where('text', $value)->pluck('x');
            $this->assertCount(2, $xs, $value);
            // same column: only bold-vs-regular glyph width differs (a column shift would be 40+ pt)
            $this->assertLessThan(5, $xs->max() - $xs->min(), "{$value}: body and total rows line up");
        }
        $this->assertTrue($runs->contains('text', 'Total: a long label that needs room'), 'The label is not cut.');
        $this->assertStringContainsString('0.725490 0.109804 0.109804 rg', $this->pdfRaw($pdf), 'Negative amounts are red.');
    }

    public function test_header_repeats_on_every_page_with_page_numbers(): void
    {
        $columns = [ReportColumn::text('Product', 2, true), ReportColumn::money('Total', 1)];
        $pdf = $this->render([['A product with a rather long name that wraps onto a second line in a narrow column', '1.00'], ['Short', '2.00']], [], $columns, 60, []);

        $pages = $this->pdfPages($pdf);
        $this->assertGreaterThan(1, $pages);
        $runs = collect($this->pdfRuns($pdf));
        $this->assertSame($pages, $runs->where('text', 'Product')->count(), 'Column header on every page.');
        $this->assertSame($pages, $runs->filter(fn ($r) => str_starts_with($r['text'], 'Page '))->count());
        $this->assertStringContainsString('Printed', $this->pdfText($pdf));
        $this->assertStringContainsString('Filters: Category: Drinks', $this->pdfText($pdf));
    }
}
