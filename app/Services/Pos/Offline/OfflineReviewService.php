<?php

namespace App\Services\Pos\Offline;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PosDevice;
use App\Models\PosOfflineSubmission;
use App\Models\User;
use App\Services\Support\Authorizer;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Manager decisions on offline sales the server could not post by itself.
 * Every action needs `sales.void` + access to the sale's branch, runs under
 * the submission's row lock and is recorded as a document event. The
 * original payload (what was charged, by whom, where) is never changed.
 *
 *  - retry:            run every server check again (e.g. after stock was counted in)
 *  - postAsCharged:    approve authority / price / tax conflicts and post at the
 *                      amounts the customer actually paid. Price or tax
 *                      differences also need `products.prices.manage`.
 *                      Stock is NEVER bypassed: short stock still blocks posting.
 *  - close:            the sale will not be recorded as a sale; the manager
 *                      records what happened to the cash already taken:
 *                        refunded       -> money returned to the customer (goods back)
 *                        cash_retained  -> cash kept and handed in as unposted
 *                                          offline cash (shows as a variance to explain)
 *  - import:           sales from a till's exported file (e.g. a register that
 *                      was set up on another browser) always enter the queue.
 */
class OfflineReviewService
{
    public const OUTCOMES = ['refunded', 'cash_retained'];

    private const NEEDS_PRICE_RIGHT = ['price_changed', 'tax_changed'];

    public function __construct(private readonly OfflineSyncService $sync, private readonly Authorizer $authorizer) {}

    private function authorize(User $manager, PosOfflineSubmission $sub): void
    {
        $this->authorizer->permission($manager, 'sales.void');
        $this->authorizer->branch($manager, $sub->branch_id);
    }

    /** @return array{0: PosOfflineSubmission, 1: Company, 2: Branch, 3: PosDevice} */
    private function lock(PosOfflineSubmission $sub, array $statuses): array
    {
        $locked = PosOfflineSubmission::forCompany($sub->company_id)->lockForUpdate()->findOrFail($sub->id);
        if (! in_array($locked->status, $statuses, true)) {
            throw BusinessRuleException::make('submission', __('This offline sale was already handled (:status).', ['status' => $locked->status]));
        }

        return [$locked, Company::query()->findOrFail($locked->company_id), Branch::query()->findOrFail($locked->branch_id), PosDevice::withTrashed()->findOrFail($locked->pos_device_id)];
    }

    public function retry(PosOfflineSubmission $sub, User $manager): PosOfflineSubmission
    {
        $this->authorize($manager, $sub);

        return DB::transaction(function () use ($sub, $manager) {
            [$sub, $company, $branch, $device] = $this->lock($sub, [PosOfflineSubmission::NEEDS_REVIEW]);
            [$reasons] = $this->sync->inspect($company, $branch, $device, $sub->payload, $sub->payload_hash, null);
            // what only the original submission could know stays on record
            $kept = array_values(array_filter($sub->reasons ?? [], fn ($r) => in_array($r['code'], ['checksum_mismatch', 'manual_import'], true)));
            $reasons = array_merge($reasons, $kept);
            if ($reasons !== []) {
                $sub->forceFill(['reasons' => $reasons])->save();
                $sub->recordEvent('retried', PosOfflineSubmission::NEEDS_REVIEW, PosOfflineSubmission::NEEDS_REVIEW, $manager, collect($reasons)->pluck('code')->join(', '));

                return $sub;
            }
            $sub->status = PosOfflineSubmission::PROCESSING;

            return $this->sync->post($company, $branch, $device, $sub, $manager, null, 'retried_posted');
        });
    }

    public function postAsCharged(PosOfflineSubmission $sub, User $manager, string $notes): PosOfflineSubmission
    {
        $this->authorize($manager, $sub);
        $notes = trim($notes);
        if (mb_strlen($notes) < 5) {
            throw BusinessRuleException::make('notes', __('Explain why this sale is approved (at least 5 characters).'));
        }

        return DB::transaction(function () use ($sub, $manager, $notes) {
            [$sub, $company, $branch, $device] = $this->lock($sub, [PosOfflineSubmission::NEEDS_REVIEW]);
            $codes = collect($sub->reasons ?? [])->pluck('code');
            $blocking = $codes->reject(fn ($c) => in_array($c, [...OfflineSyncService::APPROVABLE, 'insufficient_stock', 'amount_mismatch', 'checkout_refused'], true));
            if ($blocking->isNotEmpty()) {
                throw BusinessRuleException::make('submission', __('This sale cannot be posted as charged (:reasons). Close it with a cash outcome instead.', ['reasons' => $blocking->join(', ')]));
            }
            if ($codes->intersect(self::NEEDS_PRICE_RIGHT)->isNotEmpty()) {
                $this->authorizer->permission($manager, 'products.prices.manage');
            }
            $asCharged = array_map(fn ($l) => ['unit_price' => $l['unit_price'], 'tax_rate' => $l['tax_rate']], $sub->payload['lines']);
            $sub->status = PosOfflineSubmission::PROCESSING;
            $sub->forceFill(['resolution' => 'posted_as_charged', 'resolution_notes' => $notes, 'resolved_by' => $manager->id, 'resolved_at' => now()]);

            $result = $this->sync->post($company, $branch, $device, $sub, $manager, $asCharged, 'posted_as_charged', $notes);
            if ($result->status !== PosOfflineSubmission::SYNCED) {
                $result->forceFill(['resolution' => null, 'resolution_notes' => null, 'resolved_by' => null, 'resolved_at' => null])->save();
            }

            return $result;
        });
    }

    public function close(PosOfflineSubmission $sub, User $manager, string $outcome, string $notes, string $confirmedAmount): PosOfflineSubmission
    {
        $this->authorize($manager, $sub);
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw BusinessRuleException::make('outcome', __('Choose what happened to the cash.'));
        }
        if (mb_strlen(trim($notes)) < 5) {
            throw BusinessRuleException::make('notes', __('Explain what happened (at least 5 characters).'));
        }

        return DB::transaction(function () use ($sub, $manager, $outcome, $notes, $confirmedAmount) {
            [$sub] = $this->lock($sub, [PosOfflineSubmission::NEEDS_REVIEW, PosOfflineSubmission::REJECTED]);
            // deliberate: the manager types the cash amount on the receipt to confirm which sale they are closing
            if (str_replace(',', '', trim($confirmedAmount)) !== $sub->total && str_replace(',', '', trim($confirmedAmount)).'.00' !== $sub->total) {
                throw BusinessRuleException::make('confirmAmount', __('Type the receipt total (:total) to confirm.', ['total' => $sub->total]));
            }
            $from = $sub->status;
            $sub->forceFill(['status' => PosOfflineSubmission::CLOSED, 'resolution' => $outcome, 'resolution_notes' => trim($notes), 'resolved_by' => $manager->id, 'resolved_at' => now()])->save();
            $sub->recordEvent('closed_'.$outcome, $from, PosOfflineSubmission::CLOSED, $manager, trim($notes));

            return $sub;
        });
    }

    /**
     * Sales from a till's exported file (Pending sales -> Export). They come
     * without a device signature, so they always need a manager's review.
     *
     * @return list<array> per-sale results
     */
    public function import(Company $company, User $manager, array $file): array
    {
        $this->authorizer->permission($manager, 'sales.void');
        $results = [];
        foreach (array_slice((array) ($file['sales'] ?? []), 0, 500) as $record) {
            $sale = (array) ($record['sale'] ?? []);
            $device = PosDevice::forCompany($company)->withTrashed()->where('uuid', (string) ($sale['device_uuid'] ?? ''))->first();
            $branch = $device ? Branch::forCompany($company)->find($device->branch_id) : null;
            if ($device === null || $branch === null || ! app(TenantContext::class)->membership()->canAccessBranch($branch)) {
                $results[] = ['client_uuid' => $sale['client_uuid'] ?? null, 'local_ref' => $sale['local_ref'] ?? null, 'status' => 'rejected',
                    'reasons' => [['code' => 'wrong_register', 'message' => __('This sale is not from a register of a branch you manage.')]], 'sale' => null];

                continue;
            }
            $results[] = $this->sync->process($company, $branch, $device, $manager, $sale, $record['checksum'] ?? null, import: true);
        }

        return $results;
    }
}
