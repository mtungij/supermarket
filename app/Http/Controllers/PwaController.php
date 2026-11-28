<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\View\View;

/**
 * Public, session-less PWA files: manifest, service worker and the offline
 * POS shell. None of them contains tenant data, user data or a CSRF token,
 * so they are safe to cache on a shared device.
 */
class PwaController extends Controller
{
    public function manifest(): JsonResponse
    {
        return response()->json([
            'name' => config('app.name').' POS',
            'short_name' => 'ShopPilot POS',
            'description' => 'Point of sale that keeps selling when the internet drops.',
            'id' => '/pos',
            'start_url' => '/pos',
            'scope' => '/pos',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#f8fafc',
            'theme_color' => '#059669',
            'icons' => [
                ['src' => '/images/pwa/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/images/pwa/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/images/pwa/maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600']);
    }

    public function serviceWorker(): Response
    {
        [$version, $precache] = $this->precache();
        $js = str_replace(['__VERSION__', '__PRECACHE__'], [$version, json_encode($precache, JSON_UNESCAPED_SLASHES)],
            File::get(resource_path('pwa/service-worker.js')));

        return response($js, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',                        // browsers re-check the worker on every visit
        ]);
    }

    public function shell(): View
    {
        return view('pos.offline-shell');
    }

    /**
     * The shell, the PWA icons and every built asset (hashed names) - the
     * only things the worker stores.
     *
     * @return array{0: string, 1: list<string>}
     */
    public function precache(): array
    {
        $manifest = public_path('build/manifest.json');
        $files = [];
        if (File::exists($manifest)) {
            foreach (json_decode(File::get($manifest), true) ?: [] as $chunk) {
                foreach (array_merge([$chunk['file'] ?? null], $chunk['css'] ?? [], $chunk['assets'] ?? []) as $f) {
                    if (is_string($f) && preg_match('/\.(js|css|woff2?)$/', $f)) {
                        $files['/build/'.$f] = true;
                    }
                }
            }
        }
        $urls = array_merge(['/pos/offline', '/manifest.webmanifest', '/images/pwa/icon-192.png', '/images/pwa/icon-512.png'], array_keys($files));
        $version = substr(sha1(implode('|', $urls).File::lastModified(resource_path('pwa/service-worker.js')).File::lastModified(resource_path('views/pos/offline-shell.blade.php'))), 0, 12);

        return [$version, $urls];
    }
}
