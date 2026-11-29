# Stock adjustments (direct posting) and Additional stock in

## Stock adjustments

**Workflow:** New adjustment → Save & Post → stock updated. There is no approval step.

- **Who:** `inventory.adjust`. By default that is the Company Owner, Branch Manager and Store Keeper, always within the branches they can access. It is checked in `StockAdjustmentService::post()`, not only in the UI. Roles were not changed or reseeded.
- **What is required:** a location in the current branch, a reason, an explanation, and the products with quantities in any of their units.
  - Damaged, expired and lost stock can only be decreased. Found stock can only be increased. A count correction asks whether to increase or decrease.
  - Batch-tracked products need a batch.
- **Review:** each line shows *Now / Change / After* before posting. The server recalculates everything when posting.
- **One transaction:** the adjustment and its lines are created, then each line is posted through `StockLedger`, which locks rows, refuses negative stock, applies weighted-average costing and writes an immutable movement.
  - Each line stores `balance_before`, `unit_cost_base` and `balance_after`.
  - The adjustment stores the acting user (`requested_by`), the time (`posted_at`), the reason and the notes, plus a `posted` document event.
- **Idempotency:** every opened form carries a key (`stock_adjustments.idempotency_key`, unique per company). A double click, a retried request or a concurrent duplicate returns the same posted adjustment.
- **Immutable:** posted adjustments cannot be changed or posted again.

### Historical records

Nothing is deleted or rewritten. The approval columns (`approved_by`, `rejected_by`, `rejection_reason` …) remain.

| Old status | Shown as | Behaviour |
|---|---|---|
| posted (via approval) | Posted, "Posted by" = the approver | unchanged |
| rejected | Rejected (old workflow) | unchanged, never changed stock |
| pending_approval | Not posted (old workflow) | **never posted automatically.** The page shows a notice; a user with `inventory.adjust` may explicitly **Post now** (uses today's stock and costs) or **Cancel adjustment** (a reason is required, and stock is untouched) |

`inventory.adjust.approve` still exists on roles but is no longer used.

## Additional stock in (Opening stock screen)

This already worked; it is now covered by regression tests (`tests/Feature/Inventory/AdditionalStockInTest.php`).

A product with posted opening stock can be selected again. The new quantity becomes **Additional stock in**: a `stock_in` movement added on top of the balance, at the entered cost, with weighted average applied. There is never a second opening balance, and the original opening document is unchanged.

**Example:** opening 50 @ 1,000, then +30 @ 1,200, then +20 @ 1,500 gives 100 pieces at an average of 1,160. The movement history shows `opening_stock`, `stock_in`, `stock_in`.

## Migration

`2026_12_02_000100_add_direct_posting_to_stock_adjustments` is additive:
- `stock_adjustments.idempotency_key`, with a unique index per company
- `stock_adjustment_lines.balance_before` and `balance_after`

All new columns are nullable. Existing rows are untouched, and `down()` is tested.
