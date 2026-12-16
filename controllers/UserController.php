<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Models\User;
use App\Services\Auth;
use App\Services\UserService;

final class UserController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $users  = User::all();
        $groups = self::GROUPS;
        foreach ($groups as $code => $g) {
            $groups[$code]['users'] = [];
        }
        foreach ($users as $u) {
            $groups[self::groupOf((string) $u['role_codes'])]['users'][] = $u;
        }

        $selected = $request->str('kelompok');
        if (!isset($groups[$selected])) {
            $selected = '';   // '' = semua kelompok
        }

        return $this->view($request, 'master/users', [
            'title'    => 'Data Pengguna',
            'total'    => count($users),
            'groups'   => $groups,
            'selected' => $selected,
            'labels'   => (array) Config::get('permissions.labels', []),
            'me'       => Auth::user()['id'],
        ]);
    }

    /** Kelompok pengguna di halaman Data Pengguna, berurutan sesuai tampilan. 'role' = peran yang diisi saat Tambah dari kelompok itu. */
    private const GROUPS = [
        'ketua-regu' => ['label' => 'Ketua Regu', 'hint' => 'Akun admin regu; tertaut ke anggota yang memimpin regu aktif.', 'role' => 'KETUA_REGU'],
        'anggota'    => ['label' => 'Anggota', 'hint' => 'Akun anggota koperasi; hanya melihat data miliknya.', 'role' => 'ANGGOTA'],
        'superadmin' => ['label' => 'Superadmin', 'hint' => 'Pengelola sistem dengan akses penuh.', 'role' => 'HEAD'],
        'bendahara'  => ['label' => 'Bendahara', 'hint' => 'Melihat semua data dan laporan, tanpa hak mengubah apa pun.', 'role' => 'BENDAHARA'],
    ];

    /** Satu pengguna masuk satu kelompok: Superadmin lebih dulu, lalu Ketua Regu, selebihnya Anggota. */
    private static function groupOf(string $roleCodes): string
    {
        $roles = explode(',', $roleCodes);
        if (in_array('HEAD', $roles, true)) {
            return 'superadmin';
        }
        if (in_array('BENDAHARA', $roles, true)) {
            return 'bendahara';
        }
        return in_array('KETUA_REGU', $roles, true) ? 'ketua-regu' : 'anggota';
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params = []): Response
    {
        $preset = self::GROUPS[$request->str('kelompok')]['role'] ?? null;   // "Tambah" dari satu kelompok mengisi perannya
        return $this->form($request, null, ['username' => '', 'name' => '', 'roles' => $preset === null ? [] : [$preset], 'member_no' => '']);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params = []): Response
    {
        $input = $this->read($request);
        $errors = $this->validateBasics($input, null);
        if ($errors === []) {
            try {
                $result = UserService::create($input['username'], $input['name'], $input['roles'], $input['member_no'] ?: null, null, $request, Auth::user());
                Session::set('_secret', ['username' => $input['username'], 'password' => $result['password'], 'action' => 'dibuat']);
                Session::flash('success', 'Akun berhasil dibuat.');
                return $this->redirect('/master/pengguna');
            } catch (\InvalidArgumentException $e) {
                $errors = ['_form' => $e->getMessage()];
            }
        }
        return $this->backWithErrors('/master/pengguna/baru', $errors, $input);
    }

    /** @param array<string,string> $params */
    public function edit(Request $request, array $params = []): Response
    {
        $u = User::findForAdmin((int) $params['id']);
        if ($u === null) {
            $this->abort(404);
        }
        return $this->form($request, $u, ['username' => $u['username'], 'name' => $u['name'], 'roles' => $u['roles'], 'member_no' => $u['member_no'] ?? '']);
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $id = (int) $params['id'];
        $account = User::findForAdmin($id);
        if ($account === null) {
            $this->abort(404);
        }
        $input  = $this->read($request);
        $errors = $this->validateBasics($input, (string) $account['username']);
        if ($errors === []) {
            try {
                UserService::update($request, Auth::user(), $id, $input['username'], $input['name'], $input['roles'], $input['member_no'] ?: null, $request->str('_version'));
                Session::flash('success', $input['username'] !== (string) $account['username']
                    ? 'Data pengguna disimpan. Nama pengguna kini ' . $input['username'] . '; sampaikan ke pemilik akun untuk masuk berikutnya.'
                    : 'Data pengguna disimpan.');
                return $this->redirect('/master/pengguna');
            } catch (\InvalidArgumentException $e) {
                $errors = ['_form' => $e->getMessage()];
            }
        }
        return $this->backWithErrors('/master/pengguna/' . $id . '/ubah', $errors, $input);
    }

    /** @param array<string,string> $params */
    public function setStatus(Request $request, array $params = []): Response
    {
        return $this->act(fn () => UserService::setActive($request, Auth::user(), (int) $params['id'], $request->str('active') === '1', $request->str('_version')),
            'Status akun diperbarui.');
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params = []): Response
    {
        $id = (int) $params['id'];
        $u  = User::findForAdmin($id);
        if ($u === null) {
            $this->abort(404);
        }
        return $this->act(fn () => UserService::delete($request, Auth::user(), $id, $request->str('_version')), 'Akun ' . $u['username'] . ' dihapus.');
    }

    /** @param array<string,string> $params */
    public function resetPassword(Request $request, array $params = []): Response
    {
        $id = (int) $params['id'];
        $u  = User::findForAdmin($id);
        if ($u === null) {
            $this->abort(404);
        }
        try {
            $password = UserService::resetPassword($request, Auth::user(), $id, $request->str('_version'));
        } catch (\InvalidArgumentException $e) {
            Session::flash('danger', $e->getMessage());
            return $this->redirect('/master/pengguna');
        }
        Session::set('_secret', ['username' => $u['username'], 'password' => $password, 'action' => 'diatur ulang']);
        Session::flash('success', 'Kata sandi dikembalikan ke kata sandi awal. Semua sesi akun itu dikeluarkan.');
        return $this->redirect('/master/pengguna');
    }

    /** @param array<string,string> $params */
    public function unlock(Request $request, array $params = []): Response
    {
        return $this->act(fn () => UserService::unlock($request, Auth::user(), (int) $params['id']), 'Kunci akun dibuka.');
    }

    private function act(callable $action, string $okMessage): Response
    {
        try {
            $action();
            Session::flash('success', $okMessage);
        } catch (\InvalidArgumentException $e) {
            Session::flash('danger', $e->getMessage());
        }
        return $this->redirect('/master/pengguna');
    }

    /** @return array{username:string,name:string,roles:array<int,string>,member_no:string} */
    private function read(Request $request): array
    {
        $roles = $request->post['roles'] ?? [];
        return [
            'username'  => strtolower(trim($request->str('username'))),
            'name'      => clean_text($request->input('name', '')),
            'roles'     => is_array($roles) ? array_values(array_filter(array_map('strval', $roles))) : [],
            'member_no' => trim($request->str('member_no')),
        ];
    }

    /**
     * @param array{username:string,name:string,roles:array<int,string>,member_no:string} $in
     * @return array<string,string>
     */
    private function validateBasics(array $in, ?string $currentUsername): array
    {
        $errors = [];
        if ($in['username'] !== $currentUsername && preg_match('/^[a-z0-9][a-z0-9._-]{2,29}$/', $in['username']) !== 1) {
            $errors['username'] = 'Nama pengguna 3-30 karakter: huruf kecil, angka, titik, garis bawah atau strip.';
        }
        if ($in['name'] === '' || mb_strlen($in['name']) > 100) {
            $errors['name'] = 'Nama wajib diisi (maksimal 100 karakter).';
        }
        if ($in['roles'] === []) {
            $errors['roles'] = 'Pilih minimal satu peran.';
        }
        return $errors;
    }

    /**
     * @param array<string,mixed>|null $user
     * @param array<string,mixed> $defaults
     */
    private function form(Request $request, ?array $user, array $defaults): Response
    {
        $old = Session::get('_old', []);
        return $this->view($request, 'master/user-form', [
            'title'   => $user === null ? 'Tambah Pengguna' : 'Ubah Pengguna',
            'account' => $user,
            'values'  => $old !== [] ? $old : $defaults,
            'labels'  => (array) Config::get('permissions.labels', []),
            'action'  => $user === null ? url('/master/pengguna') : url('/master/pengguna/' . (int) $user['id']),
            'version' => $user['updated_at'] ?? '',
            'isSelf'  => $user !== null && (int) $user['id'] === Auth::user()['id'],
        ]);
    }
}
