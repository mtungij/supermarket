# Stock valuation and PDF report exports

Status: implemented on top of `ffbf6bf`. Not deployed. **No migrations.**

## 1. Stock on hand: projected gross profit

Code: `App\Services\Inventory\StockValuation`. The screen (`/inventory/stock`), its grand totals and the PDF all use this one service. It only reads data: it never writes stock, costs or prices.

### Quantities (base units)

| Term | Definition |
|---|---|
| On hand | `inventory_costs.quantity` for the branch. The definition is unchanged. It equals the sum of the branch's location balances (StockLedger invariant). |
| Not sellable: quarantine | Balances in *Damaged / Quarantine* locations or in inactive locations |
| Not sellable: expired | Balances of lots with `expires_on` earlier than today, in other locations. This is the same "expired" test as the POS (`PosCatalog`). |
| Sellable | Everything else. On hand = sellable + expired + quarantine, so nothing is counted twice. Stock in the main store counts as sellable, because it is sold after moving to the floor. |

Stock in transit to another branch has already left the source branch's balances. The page still shows it separately, as "in transit out".

### Money (per product, bcmath, rounded to 2 dp per product)

| Figure | Formula |
|---|---|
| Total buy price (buying value) | round2(sellable × weighted average cost). Costs exclude VAT: GRN landed cost and opening-stock cost. |
| Selling price | Current effective price per **base unit**, resolved with `PriceService::resolve()` precedence: branch price, then company price, then the product's default price. If the base unit is not sold, the smallest sellable pack's price ÷ its factor (e.g. a carton of 24 at 24,000 gives 1,000 per piece). |
| Expected sales value | gross = round2(sellable × price per base). If prices include VAT (the company setting): VAT = round2(gross × rate ÷ (100 + rate)) and the value is gross − VAT, the same formula as checkout. If prices exclude VAT: the value is gross. Exempt and zero-rated products have rate 0. |
| Expected (projected) gross profit | expected sales value − total buy price |
| Margin % | profit ÷ expected sales value × 100, to 1 dp. Only shown when the sales value is above 0. Negative margins are shown in red on screen and in the PDF. |
| Grand totals | Sums of the rounded per-product values, so the printed table adds up. They cover **every product matching the filters**, not just one page, and the page says so. |

### Unknowns are never shown as zero

- **Cost missing:** the product has sellable stock but its average cost is 0 or less. The total buy price, profit and margin all show "No cost / Unknown". This includes confirmed zero-cost opening stock, because "free" cannot be told apart from "not recorded" and must not show up as a 100% margin.
- **Price missing:** no sellable unit, or the effective price is 0 or less (the POS refuses to sell these too). The expected sales value, profit and margin are unknown.
- **Effect on totals:** these products are left out of the matching totals. The page and the PDF give their counts and state what the profit total covers (*based on N products*).
- **Zero stock:** a product with nothing sellable is valued at 0.00, not unknown.

The page and the PDF label this as **projected** gross profit: an estimate if today's sellable stock were sold at current prices. It is not realised profit and not net profit.

**Visibility.** Average cost and value were already shown to everyone with `inventory.view`. The projection derives from those same figures, so it follows the same permission. Realised COGS and profit on the Sales reports still require `reports.financial`.

### Performance

Measured on the 50,000-product fixture with a 128 MB PHP worker.

- **Page rows:** priced in bulk with a fixed number of queries for the 25 visible products.
- **Totals:** computed in id-ordered chunks of 2,000 products using index range scans.
  - Cold: about 4 s for 50,000 products (about 0.1 s per 1,000), using about 70 MB.
  - Cached: until this branch's stock changes (a new ledger movement), or prices, products, units, locations or the tax setup change. The cache also expires daily and after at most 10 minutes. The version check costs a few index-only lookups.
- **First paint:** the table renders immediately. The totals load right after (`wire:init`) when they are not already cached. The page response takes about 0.9–1.0 s on 50,000 products.

## 2. PDF reports

| Page | Button | Report key | Permission (re-checked per request) | Scope |
|---|---|---|---|---|
| Inventory → Stock on hand | Download PDF | `stock` | inventory.view | current branch, page filters |
| ↳ Low stock alerts tab | Download PDF | `stock-low` | inventory.view | current branch, every product (screen shows 200) |
| ↳ Expiry alerts tab | Download PDF | `stock-expiry` | inventory.view | current branch, every lot (screen shows 200) |
| Sales → Sales reports | Download PDF | `sales-summary` | reports.view (COGS/profit only with reports.financial) | selected/accessible branches, period; **every** product (screen shows top 20) |
| Sales → Products sold tab | Download PDF | `sales-products` | sales.view or sales.create | `SalesQueries::visibleTo` (cashier = own sales) |
| Sales → Transactions tab | Download PDF | `sales-transactions` | sales.view or sales.create | same |
| Purchasing → Purchases | Download PDF | `purchases` | purchases.view | accessible branches |
| Purchasing → Goods received | Download PDF | `goods-receipts` | purchases.view | accessible branches |
| Inventory → Opening stock | Download PDF | `opening-stock` | inventory.view | accessible branches |
| Inventory → Stock movements | Download PDF | `movements` | inventory.view | current branch |
| Inventory → Stock transfers | Download PDF | `transfers` | inventory.view | current branch (in and out), one row per line |
| Inventory → Stock adjustments | Download PDF | `adjustments` | inventory.view | current branch, one row per line |

**Not added:**
- *Expenses*: the module does not exist (only a menu permission).
- Directories (customers, suppliers, products), POS devices and the offline review queue: not tabular business reports.

### Design rules (all PDFs)

PDFs are business documents for owners and managers. Calculation details live in this document, not in the PDFs.

- **Header:** the report title (in capitals), the company's **registered name** (from the tenant, never `APP_NAME`), then branch, date or period and currency on one line, plus any applied filters.
- **Summary cards:** at most four headline figures in one row.
- **Type and layout:**
  - 9 pt body text, 8.5 pt column headers.
  - A4 **portrait** by default. Landscape only for the wide audit ledgers (movements, transfers, adjustments) and the optional detailed stock report.
  - Every text column wraps. Nothing is cut with "…". Amounts are right-aligned with thousands separators, and negative amounts are red.
- **Tables:** a bold totals row with a rule above it. The header repeats on every page.
- **Footer:** "Printed dd/mm/yyyy hh:mm by user" (company timezone) and "Page x of y".
- **Notes:** at most one short business note.

**Stock & profit report** (`stock`)
- **Cards:** Total buying value, Expected sales value, Expected profit, Profit margin.
- **Table:** Product, Quantity (sellable), Unit cost, Buying value, Selling price, Expected sales, Expected profit, with a totals row.
- **Report option:** `details=1` adds SKU and Category columns and switches to landscape. On the page this is the "PDF with SKU & category" button.
- **Unavailable stock:** expired and quarantined stock is printed only in a separate *Stock not available for sale* section, and only when some exists.
- **Note:** "Expected profit is calculated using current selling prices before operating expenses."

The figures are unchanged from §1: the PDF prints `StockValuation`'s totals exactly, and a test asserts this.

### Framework

- **`App\Reports\PdfReport`:** each report implements `permitted()`, `rules()`, `rowCount()` and `document()`. The same query method feeds the Livewire page and the PDF.
- **`ReportDocument` / `ReportSection` / `ReportColumn`:** the content.
- **`App\Reports\Pdf\PdfRenderer`:** the one A4 layout above, drawn with TCPDF's cell API.
- **`GET /reports/{key}.pdf`:** handled by `ReportPdfController`, with the registry in `config/reports.php`.
- **Language:** labels follow the user's language (`lang/sw.json`).

### Security

- **Company:** taken from the server-side tenant context. The query string never carries a company id. Branch and category filters are uuids matched inside the tenant and the accessible branches: a foreign uuid matches nothing (and is never treated as "all"). The tests cover a rival company's owner sending company A's uuids, plus every report.
- **Permission:** checked on every request. A deactivated membership is refused by the tenant middleware.
- **Cashiers:** they only ever get their own sales, and a cashier filter for someone else is ignored.
- **Input:** filters are validated (dates `Y-m-d`, enums, uuids, lengths).
- **No files:** the PDF is built in memory and sent as a `private, no-store` attachment with `nosniff`. Nothing goes to public storage. TCPDF's scratch directory is pinned to `storage/framework/cache/pdf/` (0700); reports contain no images, so it stays unused.
- **Rate limit:** 10 PDFs per minute per user (`REPORTS_PDF_PER_MINUTE`).
- **Size limit:** row count is checked with COUNT before rendering. Above `REPORTS_PDF_MAX_ROWS` (default 10,000) the user is sent back to the report page with a message to narrow the filters. The redirect is never to another site.

### Memory and time (PHP 8.4, `memory_limit=128M`)

| Export | Rows | Peak memory | Time | File |
|---|---|---|---|---|
| Stock on hand (test suite, own process) | 6,001 | 31 MB above the framework baseline; whole process < 128 MB | 8 s | 183 pages, 1.1 MB |
| Stock on hand, Perf Mart `search=PERF-00` | 9,999 | 73 MB total | 14 s | 304 pages, 2.0 MB |
| Stock on hand, 50,000 rows | 50,000 | **exhausts 128 MB** | — | refused by the row limit |

- dompdf (HTML) was rejected: it exhausted 128 MB at 1,000 rows.
- TCPDF 6.11.4 holds about 4–5 KB per row. Raise `REPORTS_PDF_MAX_ROWS` only on workers with more memory.

## 3. Files

- **New:**
  - `app/Services/Inventory/StockValuation.php`
  - `app/Reports/*` (framework, renderer, 12 reports)
  - `app/Http/Controllers/Reports/ReportPdfController.php`
  - `config/reports.php`
  - `resources/views/components/ui/pdf-button.blade.php`
  - tests: `tests/Feature/Inventory/StockValuationTest.php`, `tests/Feature/Reports/PdfReportsTest.php`, `tests/Unit/PdfRendererTest.php`, `tests/Concerns/ReadsPdf.php`
- **Changed:**
  - `InventoryQueries`: shared `stockQuery`, full low-stock and expiry lists, `inTransitOutValue`
  - `SalesReport`: `range`, `byProduct`
  - `SalesQueries`: `filtered`, `transactions`
  - the 9 list or report Livewire components, which now use the shared queries and pass their filters to the button
  - their views
  - `routes/web.php`, `AppServiceProvider` (rate limiter)
  - `resources/css/app.css` (hide alignment-only cells in stacked tables)
  - icon set (download)
  - `lang/sw.json`
  - `composer.json` / `composer.lock` (`tecnickcom/tcpdf ^6.11`, LGPL-3.0)
- **Unchanged:** CheckoutService, the offline POS, StockLedger, prices and all stored data.

## 4. Deployment (manual)

```bash
php artisan down --retry=60
git pull                                   # reviewed release
composer install --no-dev --optimize-autoloader   # adds tecnickcom/tcpdf
npm ci && npm run build
# no migrations in this release
php artisan optimize:clear && php artisan optimize   # picks up config/reports.php
php artisan up
```

**Optional `.env` settings:**
- `REPORTS_PDF_MAX_ROWS=10000`
- `REPORTS_PDF_PER_MINUTE=10`

**Keep:**
- `POS_OFFLINE_ENABLED=false` on production
- a shared `CACHE_STORE` (database or redis), which the valuation totals use

**After deploying, check:**
1. Open Stock on hand: the cards fill in and the totals row says "All N matching products (all pages)".
2. Download the Stock on hand PDF with a category filter and confirm the filter appears in the header.
3. As a cashier, open `/reports/stock.pdf` and confirm it returns 403.

**Rollback:** deploy the previous release. No data or schema change needs undoing.
