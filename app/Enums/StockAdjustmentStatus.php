<?php

namespace App\Enums;

/**
 * Current workflow: an adjustment is created and posted in one step (draft only
 * exists inside that transaction) -> posted.
 * pending_approval / rejected come from the former approval workflow and are kept
 * for history; an old pending one can be posted or cancelled explicitly.
 */
enum StockAdjustmentStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Posted = 'posted';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PendingApproval => 'Not posted (old workflow)',
            self::Rejected => 'Rejected (old workflow)',
            default => ucfirst(str_replace('_', ' ', $this->value)),
        };
    }

    /** Statuses worth filtering by on the history list. */
    public static function filterable(): array
    {
        return [self::Posted, self::PendingApproval, self::Rejected, self::Cancelled];
    }
}
