<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\SettingsService;

final class SettingController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $groups = [];
        foreach (SettingsService::DEFINITIONS as $key => $def) {
            $groups[$def['group']][$key] = $def;
        }
        $old = Session::get('_old', []);
        return $this->view($request, 'settings', [
            'title'  => 'Pengaturan',
            'groups' => $groups,
            'values' => $old !== [] ? ($old['s'] ?? []) : SettingsService::values(),
            'fromOld' => $old !== [],
            'duePlan' => \App\Services\DueSchedule::plan(\App\Core\Database::pdo()),
        ]);
    }

    /** Terapkan aturan jatuh tempo yang berlaku ke cicilan yang belum dibayar (tanpa mengubah pengaturan). @param array<string,string> $params */
    public function reapplyDue(Request $request, array $params = []): Response
    {
        $r = \App\Core\Database::transaction(fn (\PDO $pdo): array => \App\Services\DueSchedule::reapply($pdo, $request, Auth::user()));
        Session::flash('success', $r['installments'] === 0
            ? 'Semua cicilan yang belum dibayar sudah sesuai aturan jatuh tempo; tidak ada yang digeser.'
            : 'Jatuh tempo ' . $r['installments'] . ' cicilan yang belum dibayar (' . $r['loans'] . ' pinjaman) digeser ke aturan baru; yang sudah ada pembayarannya tidak diubah.');
        return $this->redirect('/sistem/pengaturan');
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $input = is_array($request->post['s'] ?? null) ? $request->post['s'] : [];
        [$errors, $clean] = SettingsService::validate($input);
        if ($errors !== []) {
            return $this->backWithErrors('/sistem/pengaturan', $errors, ['s' => $input]);
        }
        SettingsService::$lastReapply = null;
        $changed = SettingsService::save($request, Auth::user(), $clean);
        $msg = $changed === [] ? 'Tidak ada perubahan.' : count($changed) . ' pengaturan disimpan.';
        if (SettingsService::$lastReapply !== null) {
            $r = SettingsService::$lastReapply;
            $msg .= ' Jatuh tempo ' . $r['installments'] . ' cicilan yang belum dibayar (' . $r['loans'] . ' pinjaman) digeser ke aturan baru; yang sudah ada pembayarannya tidak diubah.';
        }
        Session::flash('success', $msg);
        return $this->redirect('/sistem/pengaturan');
    }
}
