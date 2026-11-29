<?php

namespace App\Reports;

use App\Models\User;

/**
 * A report that can be downloaded as PDF from /reports/{key}.pdf. The
 * controller re-checks permitted() on EVERY request, validates the query
 * string with rules(), refuses exports larger than config('reports.pdf.max_rows')
 * using rowCount(), then renders document().
 */
interface PdfReport
{
    public function permitted(User $user): bool;

    /** @return array<string, mixed> validation rules for the query-string filters */
    public function rules(): array;

    /** Rows the export would print (cheap COUNT), checked before anything is rendered. */
    public function rowCount(ReportContext $context, array $input): int;

    public function document(ReportContext $context, array $input): ReportDocument;
}
