<?php

namespace App\Services\Support;

use App\Models\Company;

/**
 * Formerly put a company without a usable subscription into read-only mode
 * (no sales, products, stock or purchase documents).
 *
 * Disabled by business decision (2026-12-14): an expired or missing
 * subscription no longer blocks any work. The subscription itself is still
 * tracked and shown (Company -> Subscription, dashboard), and plan size limits
 * still apply through SubscriptionLimiter. The calls stay in place so the
 * rule can be restored here in one place if ever wanted.
 */
class SubscriptionGuard
{
    public function ensureWritable(Company $company, string $field = 'subscription'): void
    {
        // intentionally no restriction
    }
}
