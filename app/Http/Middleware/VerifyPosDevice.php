<?php

namespace App\Http\Middleware;

use App\Services\Pos\Offline\OfflineDeviceException;
use App\Services\Pos\Offline\OfflineDeviceService;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signed offline-POS device requests. Runs AFTER auth + tenant, so the
 * device must belong to the signed-in user's company and current branch.
 * Every response carries X-Server-Time so the browser can correct its clock.
 */
class VerifyPosDevice
{
    public function __construct(private readonly OfflineDeviceService $devices, private readonly TenantContext $context) {}

    /** $mode = 'sync': a disabled/revoked register may still hand in sales it already made. */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        try {
            $device = $this->devices->verify($request, $this->context->company(), $this->context->branch(), $mode === 'sync');
        } catch (OfflineDeviceException $e) {
            return $e->render();
        }

        $request->attributes->set('pos_device', $device);

        $response = $next($request);
        $response->headers->set('X-Server-Time', (string) time());
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
