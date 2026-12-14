<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\InternalNoteService;
use App\Services\RuleViolation;

/** Catatan Internal: khusus Superadmin. Route dikunci can:internal_note.manage; service memeriksa lagi di setiap akses. */
final class InternalNoteController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $q      = clean_text($request->query['q'] ?? '');
        $result = InternalNoteService::listFor(Auth::user(), (int) ($request->query['page'] ?? 1), $q);
        return $this->view($request, 'catatan-internal/index', ['title' => 'Catatan Internal', 'rows' => $result['rows'], 'pager' => $result['pager'], 'q' => $q]);
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $row = InternalNoteService::find(Auth::user(), (int) $params['id']);
        if ($row === null) {
            $this->abort(404);
        }
        return $this->view($request, 'catatan-internal/show', ['title' => 'Catatan Internal', 'n' => $row]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params = []): Response
    {
        return $this->form($request, null, ['title' => '', 'body' => '']);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params = []): Response
    {
        [$errors, $data] = InternalNoteService::parse($request->post);
        if ($errors === []) {
            try {
                $id = InternalNoteService::create($request, Auth::user(), $data);
                Session::flash('success', 'Catatan disimpan.');
                return $this->redirect('/catatan-internal/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/catatan-internal/baru', $errors, $request->post);
    }

    /** @param array<string,string> $params */
    public function edit(Request $request, array $params = []): Response
    {
        $row = InternalNoteService::find(Auth::user(), (int) $params['id']);
        if ($row === null) {
            $this->abort(404);
        }
        return $this->form($request, $row, ['title' => $row['title'], 'body' => $row['body']]);
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $id = (int) $params['id'];
        if (InternalNoteService::find(Auth::user(), $id) === null) {
            $this->abort(404);
        }
        [$errors, $data] = InternalNoteService::parse($request->post);
        if ($errors === []) {
            try {
                InternalNoteService::update($request, Auth::user(), $id, $data, $request->str('_version'));
                Session::flash('success', 'Catatan disimpan.');
                return $this->redirect('/catatan-internal/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/catatan-internal/' . $id . '/ubah', $errors, $request->post);
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params = []): Response
    {
        $id = (int) $params['id'];
        if (InternalNoteService::find(Auth::user(), $id) === null) {
            $this->abort(404);
        }
        try {
            InternalNoteService::delete($request, Auth::user(), $id);
            Session::flash('success', 'Catatan dihapus.');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect('/catatan-internal');
    }

    /** @param array<string,mixed>|null $row @param array<string,string> $defaults */
    private function form(Request $request, ?array $row, array $defaults): Response
    {
        $old = Session::get('_old', []);
        return $this->view($request, 'catatan-internal/form', [
            'title'   => $row === null ? 'Catatan Internal Baru' : 'Ubah Catatan Internal',
            'n'       => $row,
            'values'  => $old !== [] ? $old : $defaults,
            'action'  => $row === null ? url('/catatan-internal') : url('/catatan-internal/' . (int) $row['id']),
            'version' => $row['updated_at'] ?? '',
        ]);
    }
}
