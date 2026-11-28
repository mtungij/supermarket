<?php

namespace App\Services\Pos\Offline;

use Carbon\CarbonInterface;

/**
 * How CheckoutService replays a sale that already happened at an offline till.
 *
 * - soldAt: the till's (clock-corrected) sale time; prices are resolved AS OF
 *   that moment, so a price changed after the sale is not a conflict.
 * - Cashier authority comes from the offline grant, which OfflineSyncService
 *   has verified for the sale time, so CheckoutService skips its "current
 *   signed-in user" permission/branch checks. Subscription, tenant, device,
 *   selling location, stock (FEFO, no negative stock) and cash rules still apply.
 * - asCharged: ONLY after a manager approved it in the review queue: lines
 *   are posted at the price and tax rate the customer was actually charged
 *   (list of ['unit_price' => ..., 'tax_rate' => ...] per line). Stock
 *   protection is never bypassed.
 */
final readonly class OfflineReplay
{
    public function __construct(
        public CarbonInterface $soldAt,
        public string $localRef,
        public ?array $asCharged = null,
    ) {}
}
