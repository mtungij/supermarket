<?php

namespace App\Services\Inventory;

use App\Enums\AdjustmentDirection;
use App\Enums\AdjustmentReason;
use App\Enums\StockAdjustmentStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\InvalidDocumentStateException;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentLine;
use App\Models\StockBatch;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\Catalogue\UnitConversionService;
use App\Services\Support\Authorizer;
use App\Services\Support\DocumentNumberGenerator;
use App\Services\Support\SubscriptionGuard;
use App\Support\Decimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Stock adjustments post DIRECTLY: create -> Save & Post -> stock updated, in
 * ONE database transaction. There is no approval step any more.
 *
 * Who: inventory.adjust (Owner, Branch Manager, Store Keeper by default),
 * always within the user's branches; checked here, not only in the UI.
 * Every adjustment needs a reason and an explanation; the acting user, time,
 * reason and each line's balance before / quantity / balance after are kept.
 * Posted adjustments are immutable.
 *
 * Safety:
 *  - idempotency: one form submission carries one key (UNIQUE per company), so a
 *    double click or a retried request returns the SAME adjustment, never two
 *  - StockLedger locks the branch cost row and the balance row, refuses negative
 *    stock (unless the company allows it) and writes one immutable movement per line
 *  - concurrent adjustments serialise on those row locks
 *
 * Costing: "out" lines leave at the branch weighted-average cost; "in" lines
 * (found goods, positive count corrections) enter at the current average
 * cost, falling back to the product's latest purchase cost.
 *
 * History: adjustments created under the old approval workflow keep their
 * status and audit trail (approved_by / rejected_by ...). Old ones still
 * "pending_approval" never changed stock and are never posted automatically:
 * an authorised user may post them explicitly (postPending) or cancel them.
 */
class StockAdjustmentService
{
    public function __construct(
        private readonly DocumentNumberGenerator $numbers,
        private readonly UnitConversionService $conversions,
        private readonly StockLedger $ledger,
        private readonly SubscriptionGuard $subscription,
        private readonly Authorizer $authorizer,
    ) {}

    /**
     * Create and post an adjustment (Save & Post).
     *
     * @param  list<array{product_id: int, product_unit_id: int, quantity: string, direction?: ?string, batch_id?: ?int, notes?: ?string}>  $lines
     * @param  ?string  $idempotencyKey  one per form submission; a repeat returns the already-posted adjustment
     */
    public function post(StockLocation $location, AdjustmentReason $reason, string $notes, array $lines, User $actor, ?string $idempotencyKey = null): StockAdjustment
    {
        $this->authorizer->permission($actor, 'inventory.adjust');
        $this->authorizer->branch($actor, $location->branch_id);
        $company = Company::query()->findOrFail($location->company_id);
        $this->subscription->ensureWritable($company, 'notes');

        if (trim($notes) === '') {
            throw BusinessRuleException::make('notes', __('Explain why this adjustment is needed.'));
        }
        if (! $location->is_active) {
            throw BusinessRuleException::make('location_id', __('Select an active location.'));
        }
        if ($lines === []) {
            throw BusinessRuleException::make('lines', __('Add at least one product.'));
        }
        $key = $idempotencyKey !== null && $idempotencyKey !== '' ? mb_substr($idempotencyKey, 0, 64) : null;
        if ($key !== null && ($done = $this->byKey($company->id, $key)) !== null) {
            return $done;                                                    // retry / double click: already posted
        }

        try {
            return DB::transaction(function () use ($company, $location, $reason, $notes, $lines, $actor, $key) {
                $adjustment = new StockAdjustment;
                $adjustment->forceFill([
                    'company_id' => $company->id,
                    'branch_id' => $location->branch_id,
                    'location_id' => $location->id,
                    'reference' => $this->numbers->next($company, DocumentNumberGenerator::ADJUSTMENT),
                    'idempotency_key' => $key,
                    'reason' => $reason,
                    'status' => StockAdjustmentStatus::Draft,
                    'notes' => trim($notes),
                    'requested_by' => $actor->id,
                    'submitted_at' => now(),
                ])->save();

                foreach (array_values($lines) as $i => $line) {
                    $this->addLine($adjustment, $reason, $line, "lines.{$i}");
                }

                $this->postLines($adjustment, $company, $actor);
                $adjustment->recordEvent('posted', null, StockAdjustmentStatus::Posted->value, $actor, trim($notes));

                return $adjustment;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            // the same submission won a concurrent race: hand back that adjustment
            if ($key !== null && ($done = $this->byKey($company->id, $key)) !== null) {
                return $done;
            }
            throw $e;
        }
    }

    /**
     * An adjustment left "pending approval" by the old workflow: post it now,
     * explicitly, with today's stock and costs (it never changed stock before).
     */
    public function postPending(StockAdjustment $adjustment, User $actor): StockAdjustment
    {
        $this->authorizer->permission($actor, 'inventory.adjust');

        return DB::transaction(function () use ($adjustment, $actor) {
            $adjustment = $this->lockPending($adjustment);
            $this->authorizer->branch($actor, $adjustment->branch_id);
            $company = Company::query()->findOrFail($adjustment->company_id);
            $this->subscription->ensureWritable($company, 'status');

            $this->postLines($adjustment, $company, $actor);
            $adjustment->recordEvent('posted', StockAdjustmentStatus::PendingApproval->value, StockAdjustmentStatus::Posted->value, $actor,
                __('Posted from the old approval workflow'));

            return $adjustment;
        }, attempts: 3);
    }

    /** An old-workflow pending adjustment that should never be posted: closed, stock untouched. */
    public function cancelPending(StockAdjustment $adjustment, User $actor, string $reason): StockAdjustment
    {
        $this->authorizer->permission($actor, 'inventory.adjust');
        if (trim($reason) === '') {
            throw BusinessRuleException::make('cancellation', __('Give a reason for cancelling.'));
        }

        return DB::transaction(function () use ($adjustment, $actor, $reason) {
            $adjustment = $this->lockPending($adjustment);
            $this->authorizer->branch($actor, $adjustment->branch_id);

            $adjustment->forceFill(['status' => StockAdjustmentStatus::Cancelled, 'rejection_reason' => trim($reason)])->save();
            $adjustment->recordEvent('cancelled', StockAdjustmentStatus::PendingApproval->value, StockAdjustmentStatus::Cancelled->value, $actor, trim($reason));

            return $adjustment;
        });
    }

    /** Post every line through the ledger (inside the caller's transaction) and mark the adjustment posted. */
    private function postLines(StockAdjustment $adjustment, Company $company, User $actor): void
    {
        $location = StockLocation::forCompany($company)->where('branch_id', $adjustment->branch_id)->findOrFail($adjustment->location_id);
        if (! $location->is_active) {
            throw BusinessRuleException::make('location_id', __('Select an active location.'));
        }
        $lines = StockAdjustmentLine::forCompany($company)->where('stock_adjustment_id', $adjustment->id)
            ->orderBy('product_id')->orderBy('id')->get();             // fixed lock order: no deadlocks between adjustments

        foreach ($lines as $line) {
            $product = Product::forCompany($company)->findOrFail($line->product_id);
            $inbound = $line->direction === AdjustmentDirection::In;

            $unitCost = null;
            if ($inbound) {
                $average = $this->ledger->averageCost($company->id, $location->branch_id, $product->id);
                $unitCost = Decimal::isPositive($average) ? $average : (string) $product->purchase_cost;
            }

            $movement = $this->ledger->post(new StockPosting(
                type: $inbound ? StockMovementType::AdjustmentIn : StockMovementType::AdjustmentOut,
                location: $location,
                product: $product,
                quantityBase: (string) $line->quantity_base,
                source: $line,
                reference: $adjustment->reference,
                batch: $line->batch_id ? StockBatch::forCompany($company)->find($line->batch_id) : null,
                unitCost: $unitCost,
                productUnit: ProductUnit::forCompany($company)->find($line->product_unit_id),
                enteredQuantity: (string) $line->quantity,
                conversionFactor: (string) $line->conversion_factor,
                user: $actor,
            ));

            $line->forceFill([
                'unit_cost_base' => $movement->unit_cost,
                'balance_after' => $movement->balance_after,
                'balance_before' => Decimal::round(Decimal::sub((string) $movement->balance_after, (string) $movement->quantity), Decimal::QTY),
            ])->save();
        }

        $adjustment->forceFill(['status' => StockAdjustmentStatus::Posted, 'posted_at' => now()])->save();
    }

    private function byKey(int $companyId, string $key): ?StockAdjustment
    {
        return StockAdjustment::forCompany($companyId)->where('idempotency_key', $key)->where('status', StockAdjustmentStatus::Posted->value)->first();
    }

    private function lockPending(StockAdjustment $adjustment): StockAdjustment
    {
        $adjustment = StockAdjustment::forCompany($adjustment->company_id)->lockForUpdate()->findOrFail($adjustment->id);

        if ($adjustment->status !== StockAdjustmentStatus::PendingApproval) {
            throw InvalidDocumentStateException::make('status', __('Adjustment :ref is already :status.', [
                'ref' => $adjustment->reference, 'status' => __($adjustment->status->label()),
            ]));
        }

        return $adjustment;
    }

    private function addLine(StockAdjustment $adjustment, AdjustmentReason $reason, array $line, string $field): void
    {
        $product = Product::forCompany($adjustment->company_id)->find($line['product_id'] ?? 0)
            ?? throw BusinessRuleException::make("{$field}.product_id", __('Select a valid product.'));

        $unit = ProductUnit::forCompany($adjustment->company_id)->where('product_id', $product->id)->where('is_active', true)
            ->find($line['product_unit_id'] ?? 0)
            ?? throw BusinessRuleException::make("{$field}.product_unit_id", __('Select a valid unit for :product.', ['product' => $product->name]));

        $allowed = $reason->allowedDirections();
        $direction = AdjustmentDirection::tryFrom((string) ($line['direction'] ?? '')) ?? (count($allowed) === 1 ? $allowed[0] : null);

        if ($direction === null || ! in_array($direction, $allowed, true)) {
            throw BusinessRuleException::make("{$field}.direction", __(':reason adjustments cannot :direction stock.', [
                'reason' => __($reason->label()), 'direction' => $direction === AdjustmentDirection::In ? __('increase') : __('decrease'),
            ]));
        }

        $batch = null;
        if ($product->requiresBatch()) {
            $batch = StockBatch::forCompany($adjustment->company_id)->where('product_id', $product->id)->find($line['batch_id'] ?? 0)
                ?? throw BusinessRuleException::make("{$field}.batch_id", __(':product is batch/expiry tracked: select a batch.', ['product' => $product->name]));
        }

        $quantityBase = $this->conversions->toBase($product, $unit, (string) $line['quantity'], "{$field}.quantity");

        $record = new StockAdjustmentLine;
        $record->forceFill([
            'company_id' => $adjustment->company_id,
            'stock_adjustment_id' => $adjustment->id,
            'product_id' => $product->id,
            'product_unit_id' => $unit->id,
            'batch_id' => $batch?->id,
            'direction' => $direction,
            'conversion_factor' => $unit->factor,
            'quantity' => Decimal::normalize((string) $line['quantity'], Decimal::QTY),
            'quantity_base' => $quantityBase,
            'notes' => $line['notes'] ?? null,
        ])->save();
    }
}
