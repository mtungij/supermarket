<?php

namespace App\Reports;

/**
 * Everything one PDF shows, independent of how it is drawn: the renderer
 * adds the company, branch, generation time (company timezone) and page
 * numbers to every page.
 */
final class ReportDocument
{
    /**
     * @param  array<string, string>  $filters  label => applied value (only what narrows the report)
     * @param  list<array{0: string, 1: string}>  $summary  headline figures [label, value]
     * @param  list<ReportSection>  $sections
     * @param  list<string>  $notes  definitions / caveats printed after the tables
     */
    public function __construct(
        public readonly string $title,
        public readonly string $scope,
        public readonly ?string $period,
        public readonly array $filters,
        public readonly array $summary,
        public readonly array $sections,
        public readonly array $notes = [],
        public readonly string $orientation = 'P',
        public readonly string $filename = 'report',
    ) {}
}
