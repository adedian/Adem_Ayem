<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\MasterHub;

/**
 * Halaman Master Data: satu pintu ke semua master (regu, anggota, pengguna, periode dan bulan, komponen bunga, pilihan master).
 * Izin tiap master tetap dijaga di route masing-masing; di sini hanya kartu yang boleh dibuka yang ditampilkan.
 */
final class MasterController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        return $this->view($request, 'master/index', [
            'title' => 'Master Data',
            'stats' => MasterHub::stats($user),
            'cards' => MasterHub::cards($user),
        ]);
    }
}
