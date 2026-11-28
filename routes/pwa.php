<?php

use App\Http\Controllers\PwaController;
use Illuminate\Support\Facades\Route;

/*
| Session-less PWA files (no 'web' middleware: no cookies, no CSRF token,
| no tenant data). Loaded from bootstrap/app.php.
*/
Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');
Route::get('/pos-sw.js', [PwaController::class, 'serviceWorker'])->name('pwa.sw');
Route::get('/pos/offline', [PwaController::class, 'shell'])->name('pos.offline.shell');
