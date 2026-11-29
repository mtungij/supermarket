<?php

use App\Reports\Exports;

return [
    'pdf' => [
        // Largest table one PDF may print (checked with a COUNT before rendering).
        // Measured on the 50 000-product fixture (Stock on hand, 12 columns, PHP 8.4):
        //   10 000 rows: 73 MB peak / 15 s / 2.0 MB file; 50 000 rows: exhausts 128 MB.
        // Keep the default for memory_limit = 128M; raise it only with more memory.
        'max_rows' => (int) env('REPORTS_PDF_MAX_ROWS', 10000),
        'per_minute' => (int) env('REPORTS_PDF_PER_MINUTE', 10),
        'time_limit' => 180,

        // key in /reports/{key}.pdf => report class (App\Reports\PdfReport)
        'reports' => [
            'stock' => Exports\StockOnHandReport::class,
            'stock-low' => Exports\LowStockReport::class,
            'stock-expiry' => Exports\ExpiryReport::class,
            'sales-summary' => Exports\SalesSummaryReport::class,
            'sales-products' => Exports\SalesProductsReport::class,
            'sales-transactions' => Exports\SalesTransactionsReport::class,
            'purchases' => Exports\PurchasesReport::class,
            'goods-receipts' => Exports\GoodsReceiptsReport::class,
            'opening-stock' => Exports\OpeningStockReport::class,
            'movements' => Exports\StockMovementsReport::class,
            'transfers' => Exports\StockTransfersReport::class,
            'adjustments' => Exports\StockAdjustmentsReport::class,
        ],
    ],
];
