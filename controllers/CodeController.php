<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\CodeService;
use App\Services\RuleViolation;

/**
 * Master Kode: kode anggota, kode regu, dan kode ketua regu yang diatur sendiri. Izin per jenis diperiksa di sini
 * (anggota = member.manage, regu dan ketua = team_leader.manage); route hanya membuka halaman bagi yang punya salah satunya.
 */
final class CodeController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $kinds = CodeService::allowedKinds(Auth::user());
        if ($kinds === []) {
            $this->abort(403);
        }
        $kind = array_key_exists($request->queryStr('jenis'), $kinds) ? $request->queryStr('jenis') : (string) array_key_first($kinds);
        $q    = $kind === 'anggota' ? mb_substr(trim($request->queryStr('q')), 0, 60) : '';
        return $this->view($request, 'master/codes', [
            'title' => 'Kode Anggota, Regu & Ketua',
            'kinds' => $kinds,
            'kind'  => $kind,
            'q'     => $q,
            'rows'  => CodeService::rows($kind, $q),
        ]);
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $kind  = (string) ($params['kind'] ?? '');
        $kinds = CodeService::allowedKinds(Auth::user());
        if (!array_key_exists($kind, $kinds)) {
            $this->abort(404);
        }
        $id   = (int) $params['id'];
        $back = '/master/kode?jenis=' . rawurlencode($kind) . ($request->str('q') !== '' ? '&q=' . rawurlencode(mb_substr($request->str('q'), 0, 60)) : '');
        try {
            CodeService::save($request, Auth::user(), $kind, $id, $request->post['code'] ?? '');
            Session::flash('success', 'Kode disimpan. Perubahan langsung berlaku di semua data.');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect($back);
    }
}
