<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\AnnouncementService;
use App\Services\Auth;
use App\Services\RuleViolation;

/** Pusat Informasi. Siapa boleh melihat/mengubah ditegakkan di AnnouncementService (SQL), bukan di tampilan. */
final class AnnouncementController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $user   = Auth::user();
        $q      = clean_text($request->query['q'] ?? '');
        $result = AnnouncementService::listFor($user, (int) ($request->query['page'] ?? 1), $q);
        return $this->view($request, 'informasi/index', [
            'title'     => 'Pusat Informasi',
            'rows'      => $result['rows'],
            'pager'     => $result['pager'],
            'q'         => $q,
            'canCreate' => AnnouncementService::canCreate($user),
            'targets'   => AnnouncementService::TARGET_LABELS,
        ]);
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $row  = AnnouncementService::findVisible($user, (int) $params['id']);
        if ($row === null) {
            $this->abort(404);
        }
        return $this->view($request, 'informasi/show', [
            'title'   => 'Pengumuman',
            'a'       => $row,
            'canEdit' => AnnouncementService::canEdit($user, $row),
            'targets' => AnnouncementService::TARGET_LABELS,
        ]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params = []): Response
    {
        $this->requireCreator(Auth::user());
        return $this->form($request, null, ['title' => '', 'body' => '', 'target_type' => AnnouncementService::manageAll(Auth::user()) ? 'SEMUA' : 'REGU', 'status' => 'TERBIT', 'target_ids' => []]);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $this->requireCreator($user);
        [$errors, $data] = AnnouncementService::parse($request->post);
        if ($errors === []) {
            try {
                $id = AnnouncementService::create($request, $user, $data);
                Session::flash('success', $data['status'] === 'TERBIT' ? 'Pengumuman diterbitkan.' : 'Pengumuman disimpan sebagai draft.');
                return $this->redirect('/informasi/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/informasi/baru', $errors, $request->post);
    }

    /** @param array<string,string> $params */
    public function edit(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $row  = AnnouncementService::findVisible($user, (int) $params['id']);
        if ($row === null || !AnnouncementService::canEdit($user, $row)) {
            $this->abort(404);
        }
        return $this->form($request, $row, ['title' => $row['title'], 'body' => $row['body'], 'target_type' => $row['target_type'], 'status' => $row['status'], 'target_ids' => $row['target_ids']]);
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $row  = AnnouncementService::findVisible($user, $id);
        if ($row === null || !AnnouncementService::canEdit($user, $row)) {
            $this->abort(404);
        }
        [$errors, $data] = AnnouncementService::parse($request->post);
        if ($errors === []) {
            try {
                AnnouncementService::update($request, $user, $id, $data, $request->str('_version'));
                Session::flash('success', 'Pengumuman disimpan.');
                return $this->redirect('/informasi/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/informasi/' . $id . '/ubah', $errors, $request->post);
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $row  = AnnouncementService::findVisible($user, $id);
        if ($row === null || !AnnouncementService::canEdit($user, $row)) {
            $this->abort(404);
        }
        try {
            AnnouncementService::delete($request, $user, $id);
            Session::flash('success', 'Pengumuman dihapus.');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect('/informasi');
    }

    /** @param array<string,mixed>|null $user */
    private function requireCreator(?array $user): void
    {
        if (!AnnouncementService::canCreate($user)) {
            $this->abort(403);
        }
    }

    /**
     * @param array<string,mixed>|null $row null = pengumuman baru
     * @param array<string,mixed> $defaults
     */
    private function form(Request $request, ?array $row, array $defaults): Response
    {
        $user = Auth::user();
        $old  = Session::get('_old', []);
        return $this->view($request, 'informasi/form', [
            'title'    => $row === null ? 'Pengumuman Baru' : 'Ubah Pengumuman',
            'a'        => $row,
            'values'   => $old !== [] ? $old : $defaults,
            'action'   => $row === null ? url('/informasi') : url('/informasi/' . (int) $row['id']),
            'version'  => $row['updated_at'] ?? '',
            'targets'  => AnnouncementService::manageAll($user) ? AnnouncementService::TARGET_LABELS
                : ['REGU' => AnnouncementService::TARGET_LABELS['REGU'], 'ANGGOTA' => AnnouncementService::TARGET_LABELS['ANGGOTA']],
            'teams'    => AnnouncementService::teamChoices($user),
            'members'  => AnnouncementService::memberChoices($user),
        ]);
    }
}
