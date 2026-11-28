<?php

/*
|--------------------------------------------------------------------------
| Point of Sale configuration (foundation only)
|--------------------------------------------------------------------------
|
| Registered devices, receipt formats and the offline POS foundation
| (device provisioning + offline grants, docs/offline-pos-design.md).
|
| Sales are linked to company, branch, cashier (user), POS device and the
| transaction timestamp. There are NO cashier shifts in this product.
|
*/

return [

    'receipt_paper_widths' => [58, 80],

    'default_receipt_paper_width' => 80,

    // Characters per line for monospace thermal printers.
    'receipt_line_chars' => [
        58 => 32,
        80 => 48,
    ],

    /*
    | Offline POS (see docs/offline-pos-design.md).
    | grant_hours: how long a cashier may keep selling offline after the
    |   last ONLINE sign-in on a provisioned register. Ends early on logout,
    |   device revocation or cashier deactivation (checked again at sync).
    | signature_window: seconds a signed device request stays valid (the
    |   browser corrects for its own clock offset from X-Server-Time).
    */
    'offline' => [
        'grant_hours' => (int) env('POS_OFFLINE_GRANT_HOURS', 12),
        // production switch: OFF by default in production; POS_OFFLINE_COMPANIES limits a pilot to listed company uuids.
        // Switching off never blocks syncing sales already on tills (OfflineFeature).
        'enabled' => (bool) env('POS_OFFLINE_ENABLED', env('APP_ENV', 'production') !== 'production'),
        'companies' => array_values(array_filter(array_map('trim', explode(',', (string) env('POS_OFFLINE_COMPANIES', ''))))),
        'signature_window' => 300,
    ],

];
