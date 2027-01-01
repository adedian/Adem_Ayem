<?php
declare(strict_types=1);

/**
 * Matriks peran -> izin. Satu pengguna boleh memiliki beberapa peran
 * (Purwati = HEAD + KETUA_REGU); izinnya digabung.
 *
 * Kode peran di database: HEAD, KETUA_REGU, ANGGOTA, dan BENDAHARA; yang tampil ke pengguna adalah labelnya:
 *   HEAD       = Superadmin   mengelola data, mencatat transaksi untuk anggota regu MANA PUN, menyetujui/menolak SEMUA transaksi,
 *                             melihat semua laporan dan audit
 *   KETUA_REGU = Admin        mencatat transaksi regunya dan melihat data regunya
 *   BENDAHARA  = Bendahara    melihat SEMUA data dan laporan seperti Superadmin, tetapi TIDAK bisa mengubah apa pun (baca saja):
 *                             tidak mencatat, memvalidasi, menghapus, mengatur, atau mengelola akun. Tidak melihat Catatan Internal Superadmin.
 *   ANGGOTA    = Anggota      hanya MELIHAT data dirinya sendiri (tidak bisa mengubah apa pun)
 * Tidak ada peran Pemeriksa: Superadmin menyetujui semuanya, termasuk transaksi yang ia catat sendiri.
 *
 * Akhiran izin menunjukkan cakupan DATA yang boleh dibaca:
 *   transaction.revise_approved = mengubah transaksi yang SUDAH divalidasi (hanya Superadmin; wajib beralasan, jejak lengkap)
 *   report.view.shu = laporan Jasa Pinjaman dan Kas SHU (angka seluruh koperasi, hanya dibaca; Superadmin dan Ketua Regu)
 *   *.view (team_leader, user, option, settings, expense, payout, validation, deletion, cash_position) = melihat halaman daftar/detail master dan
 *   pembukuan TANPA hak mengubah (pasangan baca-saja dari izin *.manage); dipakai Bendahara.
 *   .all  = seluruh koperasi   .team = hanya regu sendiri   .self = hanya diri sendiri
 * Cakupan ditegakkan di query model (Phase 4-5), bukan hanya di menu.
 */
return [
    'labels' => [
        'HEAD'       => 'Superadmin',
        'KETUA_REGU' => 'Admin',
        'ANGGOTA'    => 'Anggota',
        'BENDAHARA'  => 'Bendahara',
    ],

    'roles' => [
        'HEAD' => [
            'dashboard.view', 'profile.view',
            'team_leader.manage', 'member.view.all', 'member.view.self', 'member.manage', 'user.manage',
            'transaction.view.all', 'transaction.create', 'transaction.validate', 'transaction.delete', 'transaction.revise_approved',
            'report.view.global', 'report.view.shu', 'report.export',
            'settings.manage', 'audit.view', 'profit.snapshot', 'payout.manage', 'expense.manage', 'option.manage', 'internal_note.manage',
            'announcement.view', 'announcement.manage.all', 'due.notify',
            'cash_position.manage',
        ],
        'KETUA_REGU' => [
            'dashboard.view', 'profile.view',
            'member.view.team', 'member.view.self',
            'transaction.view.team', 'transaction.create',
            'report.view.team', 'report.view.shu',
            'announcement.view', 'announcement.manage.team',
        ],
        // Bendahara: semua yang boleh DILIHAT Superadmin, tanpa satu pun izin mengubah (create/manage/validate/delete/revise/snapshot).
        'BENDAHARA' => [
            'dashboard.view', 'profile.view',
            'team_leader.view', 'member.view.all', 'member.view.self', 'user.view', 'option.view', 'settings.view',
            'transaction.view.all',
            'report.view.global', 'report.view.shu', 'report.export',
            'audit.view', 'expense.view', 'payout.view', 'validation.view', 'deletion.view',
            'announcement.view', 'cash_position.view',
        ],
        'ANGGOTA' => [
            'dashboard.view', 'profile.view',
            'member.view.self',
            'transaction.view.self',
            'report.view.self',
            'announcement.view',
        ],
    ],
];
