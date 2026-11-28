<?php

namespace App\Models;

use App\Enums\PosDeviceStatus;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasDocumentEvents;
use Database\Factories\PosDeviceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A registered POS terminal / register. branch_id is not fillable; it is
 * set by App\Services\PosDeviceService after verifying the branch belongs
 * to the device's company.
 */
#[Fillable(['name', 'receipt_paper_width'])]
class PosDevice extends Model
{
    /** @use HasFactory<PosDeviceFactory> */
    use BelongsToCompany, HasDocumentEvents, HasFactory, HasUuids, SoftDeletes;

    /** The offline HMAC secret never leaves the server after provisioning. */
    protected $hidden = ['offline_secret'];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'stock_location_id' => 'integer',
            'status' => PosDeviceStatus::class,
            'receipt_paper_width' => 'integer',
            'last_seen_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'offline_enabled' => 'boolean',
            'offline_secret' => 'encrypted',
            'offline_provisioned_at' => 'datetime',
            'offline_provisioned_by' => 'integer',
            'offline_pending_count' => 'integer',
            'offline_pending_value' => 'decimal:2',
            'offline_review_count' => 'integer',
            'offline_oldest_pending_at' => 'datetime',
            'offline_reported_at' => 'datetime',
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

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Selling location override (NULL = the branch's default selling location). */
    public function stockLocation(): BelongsTo
    {
        return $this->ownedBelongsTo(StockLocation::class, 'stock_location_id');
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    public function offlineCredentials(): HasMany
    {
        return $this->hasMany(PosOfflineCredential::class);
    }

    public function offlineGrants(): HasMany
    {
        return $this->hasMany(PosOfflineGrant::class);
    }

    public function canSellOffline(): bool
    {
        return $this->offline_enabled && $this->offline_secret !== null && $this->status === PosDeviceStatus::Active && ! $this->trashed();
    }
}
