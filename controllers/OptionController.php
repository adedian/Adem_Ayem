<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Gate;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\MasterOptionService;
use App\Services\RuleViolation;

/**
 * Master data pilihan dropdown (kategori biaya, blok / alamat). Halaman kelola hanya untuk izin option.manage (Superadmin);
 * tambah cepat dari formulir (JSON) memeriksa izin per jenis di MasterOptionService.
 */
final class OptionController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $kind = $this->kindOf($request->queryStr('jenis'));
        return $this->view($request, 'master/options', [
            'title' => 'Pilihan Master',
            'kinds' => MasterOptionService::KINDS,
            'kind'  => $kind,
            'rows'  => MasterOptionService::all($kind),
        ]);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params = []): Response
    {
        $kind = $this->kindOf($request->str('kind'));
        try {
            $r = MasterOptionService::add($request, Auth::user(), $kind, $request->str('name'));
            Session::flash($r['created'] ? 'success' : 'warning', $r['created'] ? '"' . $r['name'] . '" ditambahkan.' : '"' . $r['name'] . '" sudah ada dalam daftar.');
            return $this->redirect($this->back($kind));
        } catch (RuleViolation $e) {
            return $this->backWithErrors($this->back($kind), $e->errors, ['name' => $request->str('name')]);
        }
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $row = MasterOptionService::find((int) $params['id']);
        if ($row === null) {
            $this->abort(404);
        }
        try {
            MasterOptionService::rename($request, Auth::user(), (int) $row['id'], $request->str('name'));
            Session::flash('success', 'Nama pilihan disimpan.');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect($this->back((string) $row['kind']));
    }

    /** @param array<string,string> $params */
    public function setStatus(Request $request, array $params = []): Response
    {
        $row = MasterOptionService::find((int) $params['id']);
        if ($row === null) {
            $this->abort(404);
        }
        $active = $request->str('active') === '1';
        try {
            MasterOptionService::setActive($request, Auth::user(), (int) $row['id'], $active);
            Session::flash('success', '"' . $row['name'] . '" ' . ($active ? 'diaktifkan.' : 'dinonaktifkan; tidak muncul lagi di dropdown, data lama tetap utuh.'));
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect($this->back((string) $row['kind']));
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params = []): Response
    {
        $row = MasterOptionService::find((int) $params['id']);
        if ($row === null) {
            $this->abort(404);
        }
        try {
            MasterOptionService::delete($request, Auth::user(), (int) $row['id']);
            Session::flash('success', '"' . $row['name'] . '" dihapus.');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect($this->back((string) $row['kind']));
    }

    /**
     * Tambah cepat dari dropdown formulir. Mengembalikan nilai dan label pilihan untuk langsung dipilih.
     * @param array<string,string> $params
     */
    public function quick(Request $request, array $params = []): Response
    {
        $kind = $request->str('kind');
        if (MasterOptionService::kind($kind) === null) {
            return Response::json(['error' => 'Jenis pilihan tidak dikenal.'], 422)->withHeader('Cache-Control', 'no-store');
        }
        try {
            $r = MasterOptionService::add($request, Auth::user(), $kind, $request->str('name'), true);
        } catch (RuleViolation $e) {
            return Response::json(['error' => implode(' ', $e->errors)], 422)->withHeader('Cache-Control', 'no-store');
        }
        return Response::json(['value' => $r['name'], 'label' => $r['name'], 'created' => $r['created']])->withHeader('Cache-Control', 'no-store');
    }

    private function kindOf(string $raw): string
    {
        return MasterOptionService::kind($raw) !== null ? $raw : (string) array_key_first(MasterOptionService::KINDS);
    }

    private function back(string $kind): string
    {
        return '/master/pilihan?jenis=' . rawurlencode($kind);
    }
}
