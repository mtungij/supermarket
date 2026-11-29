<?php

namespace App\Services\Pos\Offline;

use App\Enums\PaymentMethodType;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\PaymentMethod;
use App\Models\PosDevice;
use App\Models\PosOfflineCredential;
use App\Models\PosOfflineGrant;
use App\Models\PosOfflineSubmission;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\User;
use App\Services\Catalogue\PriceService;
use App\Services\Catalogue\UnitConversionService;
use App\Services\Pos\CartCalculator;
use App\Services\Pos\CheckoutService;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Server side of offline sales synchronisation.
 *
 * Every submitted sale goes through:
 *  1. register binding   - the payload's register/company/branch must be the
 *                          SIGNING register's (never trusted from the browser)
 *  2. idempotency        - (company, client_uuid) + payload hash: a repeat
 *                          returns the stored result; a reused uuid with a
 *                          different payload is refused
 *  3. integrity          - OfflineSalePayload re-adds every line with the
 *                          server's CartCalculator (tampering => rejected)
 *  4. authority at the sale time - grant (cashier, register, validity,
 *                          revocation), register history, cashier membership,
 *                          discount permission, clock
 *  5. catalogue at the sale time - product/unit still sellable, unit maths,
 *                          price and tax AS OF the sale time equal what was charged
 *  6. posting            - CheckoutService (the one POS posting engine) inside
 *                          the same DB transaction that holds the submission
 *                          row lock; the posted totals must equal the charged
 *                          totals or nothing is posted
 *
 * Any doubt becomes `needs_review` (kept with reasons for a manager); the
 * sale's amounts are never changed. Infrastructure failures are `retryable`.
 */
class OfflineSyncService
{
    public const MAX_BATCH = 25;

    /** Reasons a manager may approve with "post as charged" (stock is never bypassed). */
    public const APPROVABLE = ['price_changed', 'tax_changed', 'grant_expired', 'grant_revoked', 'grant_not_yet_valid', 'device_revoked',
        'cashier_deactivated', 'cashier_branch', 'permissions_changed', 'discount_not_permitted', 'clock_future', 'product_inactive', 'checksum_mismatch', 'manual_import',
        'pin_revoked', 'pin_unknown'];

    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly CartCalculator $calculator,
        private readonly OfflineDeviceService $devices,
        private readonly PriceService $prices,
        private readonly UnitConversionService $conversions,
    ) {}

    /**
     * @param  list<array{sale: array, checksum?: ?string}>  $items
     * @return list<array>
     */
    public function submit(Company $company, Branch $branch, PosDevice $device, User $submitter, array $items): array
    {
        return array_map(fn ($item) => $this->process($company, $branch, $device, $submitter, (array) ($item['sale'] ?? []), $item['checksum'] ?? null), $items);
    }

    public function process(Company $company, Branch $branch, PosDevice $device, User $submitter, array $sale, ?string $checksum = null, bool $import = false): array
    {
        $clientUuid = strtolower((string) ($sale['client_uuid'] ?? ''));
        $localRef = mb_substr((string) ($sale['local_ref'] ?? ''), 0, 40);
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $clientUuid)) {
            return $this->result(null, 'rejected', $clientUuid, $localRef, [$this->reason('malformed', __('The offline sale has no valid reference.'))]);
        }

        // 1. register binding: one register can never hand in another register's (or tenant's) sales
        if (($sale['device_uuid'] ?? null) !== $device->uuid) {
            return $this->result(null, 'rejected', $clientUuid, $localRef, [$this->reason('wrong_register', __('This sale belongs to another register.'))]);
        }
        if (($sale['company_uuid'] ?? null) !== $company->uuid || ($sale['branch_uuid'] ?? null) !== $branch->uuid) {
            return $this->result(null, 'rejected', $clientUuid, $localRef, [$this->reason('wrong_tenant', __('This sale belongs to another company or branch.'))]);
        }

        $hash = self::hash($sale);

        // 2. idempotency (cheap path without locks; repeated under the lock below)
        $existing = PosOfflineSubmission::forCompany($company)->where('client_uuid', $clientUuid)->first();
        if ($existing !== null) {
            if ($conflict = $this->identityConflict($existing, $device, $hash)) {
                return $this->result(null, 'rejected', $clientUuid, $localRef, [$conflict]);
            }
            if ($existing->status !== PosOfflineSubmission::PROCESSING) {
                return $this->resultFor($existing);
            }
        } elseif (Sale::forCompany($company)->where('client_uuid', $clientUuid)->exists()) {
            return $this->result(null, 'rejected', $clientUuid, $localRef, [$this->reason('uuid_reused', __('This reference is already used by another sale.'))]);
        }

        // 3-5. everything we can say about the sale BEFORE posting
        [$reasons, $context] = $this->inspect($company, $branch, $device, $sale, $hash, $checksum);
        if ($import) {
            $reasons[] = $this->reason('manual_import', __('Imported from an exported file by a manager.'), 'review');
        }

        try {
            return DB::transaction(function () use ($company, $branch, $device, $submitter, $sale, $hash, $clientUuid, $localRef, $reasons, $context) {
                $sub = $this->lockOrCreate($company, $branch, $device, $submitter, $sale, $hash, $context);
                if ($conflict = $this->identityConflict($sub, $device, $hash)) {
                    return $this->result(null, 'rejected', $clientUuid, $localRef, [$conflict]);
                }
                if ($sub->status !== PosOfflineSubmission::PROCESSING) {
                    return $this->resultFor($sub);                       // a concurrent request finished it first
                }
                $sub->forceFill(['attempts' => $sub->attempts + 1, 'last_attempt_at' => now()]);

                if ($reasons !== []) {
                    $rejected = collect($reasons)->contains('severity', 'reject');

                    return $this->resultFor($this->settle($sub, $rejected ? PosOfflineSubmission::REJECTED : PosOfflineSubmission::NEEDS_REVIEW, $reasons, $submitter));
                }

                return $this->resultFor($this->post($company, $branch, $device, $sub, $submitter, null));
            }, attempts: 3);
        } catch (Throwable $e) {
            // infrastructure trouble (deadlock after retries, lost DB, ...): nothing was committed; the till retries the same uuid
            Log::warning('Offline sale sync failed (retryable)', ['client_uuid' => $clientUuid, 'error' => $e->getMessage()]);

            return $this->result(null, 'retryable', $clientUuid, $localRef, [$this->reason('server_busy', __('The server could not record this sale right now. It will be retried.'))]) + ['retry_after' => 30];
        }
    }

    /**
     * Post a locked submission through CheckoutService (nested transaction =
     * savepoint). A business refusal (e.g. stock) rolls back only the posting
     * and becomes needs_review; the submission row itself is always kept.
     */
    public function post(Company $company, Branch $branch, PosDevice $device, PosOfflineSubmission $sub, User $actor, ?array $asCharged, ?string $event = null, ?string $notes = null): PosOfflineSubmission
    {
        $payload = OfflineSalePayload::fromArray($sub->payload, $this->calculator);
        $replay = new OfflineReplay($sub->transacted_at ?? now(), $sub->local_ref, $asCharged);
        $cashier = User::query()->find($sub->cashier_id);

        try {
            $sale = DB::transaction(function () use ($company, $branch, $device, $payload, $replay, $cashier, $sub) {
                $sale = $this->checkout->checkout($company, $branch, $device, $cashier, $payload->clientUuid(), $payload->checkoutLines(), $payload->checkoutPayments(), offline: $replay);
                // the customer paid what the till charged: anything else is never posted
                $charged = $sub->payload['totals'];
                foreach (['subtotal' => 'subtotal', 'discount' => 'discount_total', 'tax' => 'tax_total', 'total' => 'total'] as $k => $col) {
                    if (Decimal::cmp((string) $sale->{$col}, $charged[$k]) !== 0) {
                        throw BusinessRuleException::make('amount_mismatch', __(':field would be posted as :server but the customer was charged :charged.', ['field' => $k, 'server' => $sale->{$col}, 'charged' => $charged[$k]]));
                    }
                }
                if (Decimal::cmp((string) $sale->change_total, $sub->payload['payment']['change']) !== 0) {
                    throw BusinessRuleException::make('amount_mismatch', __('Change differs from the change given at the till.'));
                }

                return $sale;
            });
        } catch (BusinessRuleException $e) {
            $code = $e instanceof InsufficientStockException ? 'insufficient_stock' : (array_key_first($e->errors()) === 'amount_mismatch' ? 'amount_mismatch' : 'checkout_refused');
            // earlier findings (e.g. a price conflict a manager approved) stay on record next to the new one
            $kept = array_values(array_filter($sub->reasons ?? [], fn ($r) => ! in_array($r['code'], ['insufficient_stock', 'amount_mismatch', 'checkout_refused'], true)));

            return $this->settle($sub, PosOfflineSubmission::NEEDS_REVIEW, [...$kept, $this->reason($code, collect($e->errors())->flatten()->first(), 'review')], $actor);
        }

        $sub->forceFill(['status' => PosOfflineSubmission::SYNCED, 'sale_id' => $sale->id, 'reasons' => $sub->reasons])->save();
        $sub->recordEvent($event ?? 'synced', PosOfflineSubmission::PROCESSING, PosOfflineSubmission::SYNCED, $actor, $notes ?? $sale->sale_number);

        return $sub->setRelation('sale', $sale);
    }

    /**
     * Everything that can be decided before posting.
     *
     * @return array{0: list<array>, 1: array{cashier_id: ?int, grant_id: ?int, transacted_at: ?CarbonImmutable}}
     */
    public function inspect(Company $company, Branch $branch, PosDevice $device, array $sale, string $hash, ?string $checksum): array
    {
        $reasons = [];
        $context = ['cashier_id' => null, 'grant_id' => null, 'transacted_at' => null];

        try {
            OfflineSalePayload::fromArray($sale, $this->calculator);
        } catch (BusinessRuleException $e) {
            return [[$this->reason('tampered', collect($e->errors())->flatten()->first(), 'reject')], $context];
        }
        if ($checksum !== null && ! hash_equals($hash, strtolower($checksum))) {
            $reasons[] = $this->reason('checksum_mismatch', __('The record on the till changed after the sale was completed.'), 'review');
        }

        $at = CarbonImmutable::parse($sale['created_at'])->addSeconds((int) $sale['clock_offset_s'])->utc();
        $context['transacted_at'] = $at->greaterThan(now()) ? CarbonImmutable::now() : $at;
        if ($at->greaterThan(now()->addMinutes(5))) {
            $reasons[] = $this->reason('clock_future', __('The till clock says the sale happened in the future (:time).', ['time' => $at->toDateTimeString()]), 'review');
        }

        // authority: the grant that let this cashier sell offline on THIS register
        $grant = PosOfflineGrant::forCompany($company)->where('uuid', $sale['grant_uuid'])->where('pos_device_id', $device->id)->first();
        if ($grant === null || $grant->user_id !== (int) $sale['cashier_id']) {
            return [[$this->reason('grant_unknown', __('The offline permission on this sale was not issued for this cashier and register.'), 'reject')], $context];
        }
        $context['grant_id'] = $grant->id;
        $context['cashier_id'] = $grant->user_id;
        $t = $context['transacted_at'];
        if ($t->lessThan($grant->issued_at->copy()->subMinutes(5))) {
            $reasons[] = $this->reason('grant_not_yet_valid', __('Sold before the offline permission was issued.'), 'review');
        }
        if ($t->greaterThanOrEqualTo($grant->expires_at)) {
            $reasons[] = $this->reason('grant_expired', __('Sold after the offline permission expired (:time).', ['time' => $grant->expires_at->toDateTimeString()]), 'review');
        }
        if ($grant->revoked_at !== null && $t->greaterThanOrEqualTo($grant->revoked_at)) {
            $reasons[] = $this->reason('grant_revoked', __('Sold after the cashier locked the till, logged out or offline selling was turned off (:time).', ['time' => $grant->revoked_at->toDateTimeString()]), 'review');
        }
        // unlocked offline with a PIN: that credential must be this cashier's on this register and still valid at the sale time
        if (($sale['auth']['method'] ?? 'online') === 'pin') {
            $credential = PosOfflineCredential::forCompany($company)->where('uuid', (string) ($sale['auth']['credential_uuid'] ?? ''))->where('pos_device_id', $device->id)->first();
            if ($credential === null || $credential->user_id !== $grant->user_id || $credential->created_at->greaterThan($t->addMinutes(5))) {
                $reasons[] = $this->reason('pin_unknown', __('The till was unlocked with an offline PIN this server did not issue to this cashier on this register.'), 'review');
            } elseif ($credential->revoked_at !== null && $t->greaterThanOrEqualTo($credential->revoked_at)) {
                $reasons[] = $this->reason('pin_revoked', __('Sold after this cashier\'s offline PIN was withdrawn (:reason, :time).', ['reason' => $credential->revoke_reason, 'time' => $credential->revoked_at->toDateTimeString()]), 'review');
            }
        }
        [$allowed, $closedBy] = $this->devices->allowedAt($device, $t);
        if (! $allowed) {
            $reasons[] = $this->reason('device_revoked', __('Sold while offline selling was not allowed on this register (:event).', ['event' => $closedBy]), 'review');
        }

        // the cashier's membership now and at the sale time
        $membership = CompanyUser::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('user_id', $grant->user_id)->with('role.permissions')->first();
        if ($membership === null || (! $membership->is_active && ($membership->deactivated_at === null || $membership->deactivated_at->lessThanOrEqualTo($t)))) {
            $reasons[] = $this->reason('cashier_deactivated', __('The cashier was not an active staff member at the time of the sale.'), 'review');
        } elseif (! (clone $membership)->forceFill(['is_active' => true])->canAccessBranch($branch)) {
            // judged on the branch assignment: a cashier deactivated AFTER the sale was allowed to make it
            $reasons[] = $this->reason('cashier_branch', __('The cashier no longer has access to this branch.'), 'review');
        } else {
            $now = $membership->role?->permissions->pluck('slug')->all() ?? [];
            if (array_diff(['pos.access', 'sales.create'], $now) !== []) {
                $reasons[] = $this->reason('permissions_changed', __('The cashier no longer has permission to sell.'), 'review');
            }
        }
        if (collect($sale['lines'])->contains(fn ($l) => Decimal::isPositive($l['discount'])) && ! in_array('sales.discount', $grant->permissions ?? [], true)) {
            $reasons[] = $this->reason('discount_not_permitted', __('A discount was given but the offline permission did not allow discounts.'), 'review');
        }

        // catalogue as of the sale time
        $products = Product::forCompany($company)->whereIn('id', array_column($sale['lines'], 'product_id'))->with('baseUnit')->get()->keyBy('id');
        $units = ProductUnit::forCompany($company)->whereIn('id', array_column($sale['lines'], 'product_unit_id'))->get()->keyBy('id');
        foreach (array_values($sale['lines']) as $i => $l) {
            $p = $products[$l['product_id']] ?? null;
            $u = $units[$l['product_unit_id']] ?? null;
            $n = $i + 1;
            if ($p === null || $u === null || $u->product_id !== $p->id) {
                $reasons[] = $this->reason('product_missing', __('Line :n: the product or unit does not exist any more.', ['n' => $n]), 'review', ['line' => $i]);

                continue;
            }
            if (! $p->is_active || ! $u->is_active || ! $u->can_sell) {
                $reasons[] = $this->reason('product_inactive', __('Line :n: :product is no longer sold in this unit.', ['n' => $n, 'product' => $p->name]), 'review', ['line' => $i]);
            }
            try {
                $base = $this->conversions->toBase($p, $u, $l['quantity'], "lines.{$i}.quantity");
                if (Decimal::cmp($base, $l['quantity_base']) !== 0) {
                    throw BusinessRuleException::make('quantity', __('Unit factor changed.'));
                }
            } catch (BusinessRuleException $e) {
                $reasons[] = $this->reason('invalid_unit_conversion', __('Line :n: :error', ['n' => $n, 'error' => collect($e->errors())->flatten()->first()]), 'review', ['line' => $i]);
            }
            $server = $this->prices->resolve($p, $u, $branch, $t);
            if (Decimal::cmp($server->price, $l['unit_price']) !== 0) {
                $reasons[] = $this->reason('price_changed', __('Line :n: :product was charged :charged but the price at that time was :server.', ['n' => $n, 'product' => $p->name, 'charged' => Decimal::format($l['unit_price']), 'server' => Decimal::format($server->price)]),
                    'review', ['line' => $i, 'charged' => $l['unit_price'], 'server' => $server->price]);
            }
            if (Decimal::cmp($p->tax_class->rateFor($company), $l['tax_rate']) !== 0) {
                $reasons[] = $this->reason('tax_changed', __('Line :n: tax :charged% charged, :server% now.', ['n' => $n, 'charged' => $l['tax_rate'], 'server' => $p->tax_class->defaultRate()]),
                    'review', ['line' => $i, 'charged' => $l['tax_rate'], 'server' => $p->tax_class->rateFor($company)]);
            }
        }
        $method = PaymentMethod::forCompany($company)->find($sale['payment']['payment_method_id']);
        if ($method === null || ! $method->is_active || $method->type !== PaymentMethodType::Cash) {
            $reasons[] = $this->reason('payment_method', __('The cash payment method used offline is no longer active.'), 'review');
        }

        return [$reasons, $context];
    }

    private function lockOrCreate(Company $company, Branch $branch, PosDevice $device, User $submitter, array $sale, string $hash, array $context): PosOfflineSubmission
    {
        $find = fn () => PosOfflineSubmission::forCompany($company)->where('client_uuid', strtolower($sale['client_uuid']))->lockForUpdate()->first();
        if (($sub = $find()) !== null) {
            return $sub;
        }
        try {
            $sub = new PosOfflineSubmission;
            $sub->forceFill([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'pos_device_id' => $device->id,
                'client_uuid' => strtolower($sale['client_uuid']), 'local_ref' => mb_substr((string) $sale['local_ref'], 0, 40),
                'payload_hash' => $hash, 'payload' => $sale, 'total' => mb_substr((string) data_get($sale, 'totals.total', '0'), 0, 20),
                'cashier_id' => $context['cashier_id'], 'grant_id' => $context['grant_id'], 'transacted_at' => $context['transacted_at'],
                'submitted_by' => $submitter->id, 'status' => PosOfflineSubmission::PROCESSING,
            ])->save();
            $sub->recordEvent('received', null, PosOfflineSubmission::PROCESSING, $submitter, $sub->local_ref);

            return $sub;
        } catch (UniqueConstraintViolationException) {
            return $find();                                        // the concurrent request created it: wait for its lock
        }
    }

    private function settle(PosOfflineSubmission $sub, string $status, array $reasons, User $actor): PosOfflineSubmission
    {
        $from = $sub->status;
        $sub->forceFill(['status' => $status, 'reasons' => $reasons])->save();
        $sub->recordEvent($status, $from, $status, $actor, collect($reasons)->pluck('code')->join(', '));

        return $sub;
    }

    private function identityConflict(PosOfflineSubmission $sub, PosDevice $device, string $hash): ?array
    {
        if ($sub->pos_device_id !== $device->id) {
            return $this->reason('wrong_register', __('This sale belongs to another register.'));
        }
        if (! hash_equals($sub->payload_hash, $hash)) {
            return $this->reason('uuid_reused', __('This reference was already submitted with different content. The original is kept.'));
        }

        return null;
    }

    public static function hash(array $sale): string
    {
        // same bytes as the till's JSON.stringify(sale) for the same record
        return hash('sha256', json_encode($sale, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function reason(string $code, string $message, string $severity = 'reject', array $details = []): array
    {
        return ['code' => $code, 'message' => $message, 'severity' => $severity] + ($details ? ['details' => $details] : []);
    }

    /** API result for a stored submission (the durable acknowledgement). */
    public function resultFor(PosOfflineSubmission $sub): array
    {
        $status = match ($sub->status) {
            PosOfflineSubmission::SYNCED => 'synced',
            PosOfflineSubmission::NEEDS_REVIEW => 'needs_review',
            PosOfflineSubmission::PROCESSING => 'retryable',
            default => 'rejected',
        };
        $sale = $sub->status === PosOfflineSubmission::SYNCED ? ($sub->relationLoaded('sale') ? $sub->sale : Sale::forCompany($sub->company_id)->find($sub->sale_id)) : null;

        return $this->result($sub, $status, $sub->client_uuid, $sub->local_ref, $sub->reasons ?? [], $sale) + ($sub->resolution ? ['resolution' => $sub->resolution] : []);
    }

    private function result(?PosOfflineSubmission $sub, string $status, string $clientUuid, string $localRef, array $reasons, ?Sale $sale = null): array
    {
        return [
            'client_uuid' => $clientUuid,
            'local_ref' => $localRef,
            'status' => $status,
            'reasons' => array_map(fn ($r) => array_intersect_key($r, array_flip(['code', 'message', 'details'])), $reasons),
            'submission' => $sub?->uuid,
            'sale' => $sale ? [
                'id' => $sale->id, 'uuid' => $sale->uuid, 'sale_number' => $sale->sale_number,
                'sold_at' => $sale->sold_at->toIso8601String(), 'recorded_at' => $sale->created_at->toIso8601String(),
                'total' => (string) $sale->total, 'receipt_url' => route('sales.receipt', $sale),
            ] : null,
        ];
    }

    /** Status of already-submitted sales of this register (manager decisions reach the till this way). */
    public function statuses(Company $company, PosDevice $device, array $clientUuids): array
    {
        $subs = PosOfflineSubmission::forCompany($company)->where('pos_device_id', $device->id)
            ->whereIn('client_uuid', array_map('strtolower', array_slice($clientUuids, 0, 100)))->with('sale')->get()->keyBy('client_uuid');

        return array_map(fn ($u) => isset($subs[strtolower($u)]) ? $this->resultFor($subs[strtolower($u)])
            : ['client_uuid' => strtolower($u), 'status' => 'unknown', 'reasons' => [], 'sale' => null], array_slice($clientUuids, 0, 100));
    }
}
