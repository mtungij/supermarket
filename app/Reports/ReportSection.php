<?php

namespace App\Reports;

/**
 * A titled table: columns, rows (any iterable; generators keep memory flat
 * for large exports) and total rows printed in bold under the table.
 */
final class ReportSection
{
    /**
     * @param  list<ReportColumn>  $columns
     * @param  iterable<list<string|null>>  $rows  a row may carry '_tone' => 'loss' | 'profit' (highlight + status colour)
     * @param  list<list<string|null>>  $totals
     * @param  list<string>  $notes  printed under the table
     */
    public function __construct(
        public readonly ?string $title,
        public readonly array $columns,
        public readonly iterable $rows,
        public readonly array $totals = [],
        public readonly ?string $emptyText = null,
        public readonly array $notes = [],
    ) {}
}
