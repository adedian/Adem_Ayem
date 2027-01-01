<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;

/**
 * Pendukung PWA: manifest dan halaman offline. Keduanya PUBLIK dan tidak berisi data apa pun (tanpa pengguna,
 * tanpa saldo), karena browser dan service worker mengambilnya tanpa login. Sengaja TIDAK memakai
 * BaseController::view(): ia mengambil pesan sekali-tampil (flash) sesi, padahal service worker mengambil
 * halaman offline di latar belakang dan akan "memakan" pesan milik pengguna.
 */
final class PwaController
{
    private const THEME      = '#0066AE';   // --brand-600 (Primary BCA)
    private const BACKGROUND = '#F5F8FC';   // --bg

    /** @param array<string,string> $params */
    public function manifest(Request $request, array $params = []): Response
    {
        $manifest = [
            'id'               => url('/'),
            'name'             => (string) config('app.name'),
            'short_name'       => (string) config('app.short'),
            'description'      => 'Catatan tabungan, pinjaman, dan angsuran koperasi PKK ' . config('app.short') . '.',
            'lang'             => 'id',
            'dir'              => 'ltr',
            'start_url'        => url('/'),
            'scope'            => url('/'),
            'display'          => 'standalone',
            'background_color' => self::BACKGROUND,
            'theme_color'      => self::THEME,
            'categories'       => ['finance', 'business'],
            'icons'            => [
                ['src' => asset('img/pwa-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset('img/pwa-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset('img/pwa-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ];
        return Response::json($manifest)
            ->withHeader('Content-Type', 'application/manifest+json; charset=utf-8')
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** Versi tampilan yang sedang berlaku di server. Hanya penanda acak pendek, tanpa data dan tanpa sesi. */
    public function version(Request $request, array $params = []): Response
    {
        return Response::json(['build' => app_build()])->withHeader('Cache-Control', 'no-store, max-age=0');
    }

    /** Halaman yang ditampilkan service worker saat perangkat tidak punya koneksi. */
    public function offline(Request $request, array $params = []): Response
    {
        $html = View::render('offline', [
            'title' => 'Tidak ada koneksi',
            'flash' => [],
            'user'  => null,
        ], 'guest');
        return Response::html($html);
    }
}
