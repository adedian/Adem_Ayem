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
 * Master Kode: mengganti KODE DEPAN anggota, regu, dan ketua regu (nomor di belakang tidak bisa diubah). Izin per jenis diperiksa
 * di layanan (anggota = member.manage, regu dan ketua = team_leader.manage); route hanya membuka halaman bagi yang punya salah satunya.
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
        $prefixes = [];
        foreach ($kinds as $k => $cfg) {
            $prefixes[$k] = ['value' => CodeService::prefix($k), 'max' => CodeService::maxPrefixLen($k)];
        }
        return $this->view($request, 'master/codes', [
            'title'    => 'Kode Anggota, Regu & Ketua',
            'kinds'    => $kinds,
            'kind'     => $kind,
            'q'        => $q,
            'rows'     => CodeService::rows($kind, $q),
            'prefixes' => $prefixes,
        ]);
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $input = [];
        foreach (array_keys(CodeService::allowedKinds(Auth::user())) as $kind) {
            if (isset($request->post['prefix'][$kind])) {
                $input[$kind] = $request->post['prefix'][$kind];
            }
        }
        $back = '/master/kode?jenis=' . rawurlencode($request->str('jenis'));
        try {
            $res = CodeService::changePrefixes($request, Auth::user(), $input);
            $parts = [];
            foreach ($res as $kind => $r) {
                $parts[] = CodeService::KINDS[$kind]['label'] . ': ' . $r['changed'] . ' kode diperbarui' . ($r['skipped'] > 0 ? ' (' . $r['skipped'] . ' kode tidak berpola dibiarkan)' : '');
            }
            Session::flash('success', 'Kode depan disimpan. ' . implode('; ', $parts) . '. Daftar di bawah dan seluruh data langsung mengikuti.');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect($back);
    }
}
