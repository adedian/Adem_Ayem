<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Models\Team;
use App\Services\Auth;
use App\Services\NoteService;
use App\Services\Scope;

/**
 * Catatan Pinjaman & Simpanan (Superadmin: semua regu; Admin/Ketua Regu: regunya). Hanya baca: catatannya dibuat otomatis
 * oleh NoteService dari alur transaksi, tidak ada formulir tambah/ubah di sini sehingga tidak bisa menyimpang dari transaksinya.
 */
final class NoteController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $user    = Auth::user();
        $filters = [
            'type'   => $request->queryStr('jenis'),
            'status' => $request->queryStr('status'),
            'team'   => (int) ($request->query['regu'] ?? 0),
            'q'      => clean_text($request->query['q'] ?? ''),
            'from'   => $request->queryStr('dari'),
            'to'     => $request->queryStr('sampai'),
        ];
        $result = NoteService::search($user, $filters, (int) ($request->query['page'] ?? 1));

        // Pilihan regu ikut dibatasi cakupan: ketua regu tidak melihat nama regu lain.
        $teams = Team::activeOptions();
        if (Scope::level($user, 'transaction') !== Scope::ALL) {
            $teams = array_values(array_filter($teams, static fn (array $t): bool => (int) $t['id'] === (int) ($user['team_id'] ?? 0)));
        }

        return $this->view($request, 'transaksi/notes', [
            'title'   => 'Catatan Pinjaman & Simpanan',
            'rows'    => $result['rows'],
            'pager'   => $result['pager'],
            'totals'  => $result['totals'],
            'filters' => $filters,
            'teams'   => $teams,
            'allTeams' => Scope::level($user, 'transaction') === Scope::ALL,
        ]);
    }
}
