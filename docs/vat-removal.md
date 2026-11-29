# Removing VAT from new business operations: audit and changes

Status: implemented locally, **not deployed**. One additive migration (per-company setting). No historical row is changed.

## 1. Audit: where VAT entered the system

VAT on a new transaction comes from one place: the product's tax class rate, `TaxClass::defaultRate()`. That is 18% for *standard*, from `config('inventory.tax_rates.standard')`, and 0% for zero-rated and exempt. These readers take their rate from it:

| Reader | Use |
|---|---|
| `CheckoutService` (online POS) | rate per sale line → `CartCalculator::line()` |
| `Pos\Terminal` | cart preview |
| `OfflineCatalogue` | `tax_rate` per product in the till snapshot → `resources/js/pos/offline/calc.js` (same formula) |
| `OfflineSyncService` | compares the rate the till charged with the current rate (`tax_changed` → manager review) |
| `PurchaseOrderForm` | default *Tax %* on a new order line |
| `StockValuation` | removes VAT from expected sales when prices include VAT |

The company setting `prices_include_tax` (default true; both dev companies use true) decides how the rate is applied:

| Prices… | Line total | VAT | Net (revenue) |
|---|---|---|---|
| include VAT | gross − discount | round2(total × r ÷ (100 + r)) | total − VAT |
| exclude VAT | (gross − discount) + VAT | round2(taxable × r ÷ 100) | gross − discount |

**Effect of a 0% rate.** VAT becomes 0 and net equals total in both modes.
- **Companies whose prices include VAT** (the default and current setup): what customers pay **does not change**. Only the internal split changes: the full amount is revenue, so recorded gross profit rises by the former VAT share.
- **Companies whose prices exclude VAT:** customers now pay the shelf price, where 18% used to be added on top. Shelf prices are not changed automatically, so such a company should check its prices before the switch.

**Snapshots.** Every historical document stores its own figures:
- `sales.tax_total`, `sales.net_total`, `sales.prices_include_tax`
- `sale_items.tax_rate` and `tax_amount`
- `purchase_order_lines.tax_rate` and `tax_amount`
- `goods_receipt_lines.tax_amount`
- returns copy the original line

Nothing recalculates a posted document. Receipts, invoices and reports read these stored values.

## 2. What changed

1. **Per-company setting:** `companies.vat_enabled`, changed under **Company settings → Enable VAT** by a user with `settings.manage` (Company Owner).
   - `TaxClass::rateFor($company)` returns the class rate when the company has VAT, and `0.00` when it does not. Checkout, the POS, the offline catalogue and sync, purchase defaults and the stock valuation all read it, each for its own company.
   - **New companies:** VAT off by default.
   - **Existing companies:** the migration switches VAT **on** for every company that exists when it runs, so behaviour is unchanged until an administrator decides.
   - **Changes are audited:** who and when, kept in `settings.vat_history` (last 50) and the log.
   - **Tills:** the offline catalogue version includes the company's rate, so they refresh after a change.
   - **CheckoutService:** reads `rateFor($company)` instead of the class's fixed rate. The cart calculator, the offline calculation and the offline sync rules are unchanged.
2. **Screens show VAT only when there is VAT:**
   - POS: line "VAT x%" and the VAT total
   - offline till: VAT total row
   - sale detail and Sales page hints
   - Sales reports (web and PDF): VAT row, "excl./incl. VAT" labels
   - purchase order form: *Tax %* inputs, shown while VAT is on or when an older order already has a tax rate
   - purchase order view and print: tax column and total
   - goods receipt: "incl. tax"
   - product form: *Tax type*
   - product page: *Tax* row
   - Stock & Profit report (web and PDF): "(excl. VAT)" label and VAT note

   Historical documents that carry VAT still show it (a receipt from a VAT-era sale prints "VAT (included) 9,152.54").
3. **Product page wording:** Buying Price, Selling Price, Average Buying Cost, Expected Profit.
4. **Stock & Profit report:** with VAT off, Total Buy Price = Quantity × Unit Buy Price, Total Sell Price = Quantity × Unit Sell Price, and Expected Profit = Sell − Buy (e.g. 3 × 54,000 = 162,000; 3 × 60,000 = 180,000; profit 18,000).

Not removed: the `tax_class` column, tax rates in config, and every tax column on documents. These are needed to reproduce historical documents and to switch VAT back on.

## 3. Behaviour around the switch

- **Old offline sales:** a sale made on a till with the old 18% catalogue and synced after the switch is not altered. The existing `tax_changed` check sends it to **Offline sales review** for a manager. The customer total is identical for VAT-inclusive prices.
- **Old purchase orders:** an order created with 18% keeps it when received later. That is the agreed supplier price, and the order form keeps showing its tax input.
- **Mixed periods:** reports over a period mixing VAT-era and new sales show the VAT actually recorded and label it as such. Totals are exact sums of the stored documents.

## 4. Legal and accounting implications (to confirm with the business's accountant)

- **VAT-registered businesses** in Tanzania must charge VAT on taxable supplies and issue fiscal (EFD/VFD) receipts under TRA rules. ShopPilot receipts are not fiscal receipts either way. A registered business should keep `VAT_ENABLED=true` (or use its EFD for every sale). Turning VAT off does not change a business's legal obligation.
- With VAT off, **revenue and gross profit are reported on the full selling price**. For a business that is in fact VAT-registered, this would overstate revenue and profit by the VAT due.
- **Historical figures** (VAT collected, net revenue) remain available and unchanged for returns, reconciliation and audit.
- **Each company decides for itself.** A VAT-registered business keeps VAT enabled; one that is not registered can switch it off.

## 5. Deployment

Migration `2026_12_03_000100_add_vat_enabled_to_companies` is additive.
- It adds `companies.vat_enabled` (default false) and sets it to **true for all existing companies**: no company stops charging VAT on deployment.
- `down()` drops the column. It is tested.

```bash
php artisan migrate --force
php artisan optimize:clear && php artisan optimize
```

Before an administrator switches VAT off:
- confirm with the accountant
- if the company's prices exclude VAT, customers will pay 18% less
- sync tills first: an offline sale charged under the old setting goes to Offline sales review (the page warns when tills hold pending sales)
