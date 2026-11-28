<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Server record of "cashier X may sell offline on register Y until T".
 * Created only by OfflineGrantService; never filled from request input.
 */
class PosOfflineGrant extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'pos_device_id' => 'integer',
            'user_id' => 'integer',
            'permissions' => 'array',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class, 'pos_device_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isValidAt(\DateTimeInterface $at): bool
    {
        return $this->revoked_at === null && $this->issued_at <= $at && $this->expires_at > $at;
    }
}
