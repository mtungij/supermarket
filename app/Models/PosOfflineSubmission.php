<?php

namespace App\Models;

use App\Casts\ExactJson;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasDocumentEvents;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Server record of one submitted offline sale (see the migration). Written
 * only by OfflineSyncService; every state change is a document event.
 */
class PosOfflineSubmission extends Model
{
    use BelongsToCompany, HasDocumentEvents, HasUuids;

    public const PROCESSING = 'processing';

    public const SYNCED = 'synced';

    public const NEEDS_REVIEW = 'needs_review';

    public const REJECTED = 'rejected';

    public const CLOSED = 'closed';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer', 'branch_id' => 'integer', 'pos_device_id' => 'integer', 'cashier_id' => 'integer',
            'grant_id' => 'integer', 'sale_id' => 'integer', 'attempts' => 'integer',
            'payload' => ExactJson::class, 'reasons' => 'array',
            'transacted_at' => 'datetime', 'last_attempt_at' => 'datetime', 'resolved_at' => 'datetime',
        ];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class, 'pos_device_id')->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function grant(): BelongsTo
    {
        return $this->belongsTo(PosOfflineGrant::class, 'grant_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** The stored record is still the one received (its hash is re-computed from the stored text). */
    public function payloadIntact(): bool
    {
        return hash_equals($this->payload_hash, hash('sha256', (string) $this->getRawOriginal('payload')));
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::NEEDS_REVIEW, self::REJECTED], true);
    }
}
