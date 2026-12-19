<?php
declare(strict_types=1);

/**
 * Struktur menu. Satu sumber untuk semua peran: item tampil bila pengguna punya SALAH SATU izin di 'can'.
 * 'phase'     = fase pengembangan yang mengaktifkan halamannya.
 * 'available' = false membuat item tampil nonaktif (belum dibangun). Ubah ke true saat halaman jadi.
 * 'badge'     = (opsional) kunci penanda jumlah di menu; angkanya dihitung LiveFeed::badges() dan diperbarui langsung.
 * 'hide_drawer_for_member' = item tidak tampil di sidebar/laci untuk Anggota (tetap di bilah bawah ponsel); 'hide_for_member' (pada 'children') = kartu tidak tampil untuk Anggota.
 * Menyembunyikan menu BUKAN pengamanan; route tetap dilindungi middleware 'can:'.
 */
return [
    ['label' => 'Dashboard', 'items' => [
        ['label' => 'Dashboard', 'path' => '/', 'icon' => 'grid', 'can' => ['dashboard.view'], 'phase' => 11, 'available' => true],
    ]],

    ['label' => 'Transaksi', 'items' => [
        ['label' => 'Simpanan', 'path' => '/transaksi/simpanan', 'icon' => 'download', 'can' => ['transaction.view.all', 'transaction.view.team', 'transaction.view.self'], 'phase' => 6, 'available' => true],
        ['label' => 'Pinjaman', 'path' => '/transaksi/pinjaman', 'icon' => 'upload', 'can' => ['transaction.view.all', 'transaction.view.team', 'transaction.view.self'], 'phase' => 7, 'available' => true],
        ['label' => 'Angsuran', 'path' => '/transaksi/angsuran', 'icon' => 'card', 'can' => ['transaction.view.all', 'transaction.view.team', 'transaction.view.self'], 'phase' => 8, 'available' => true],
        ['label' => 'Jadwal Cicilan', 'path' => '/jadwal-cicilan', 'icon' => 'calendar', 'can' => ['transaction.view.all', 'transaction.view.team', 'transaction.view.self'], 'phase' => 24, 'available' => true],
        ['label' => 'Biaya', 'path' => '/biaya', 'icon' => 'upload', 'can' => ['expense.manage', 'expense.view'], 'phase' => 20, 'available' => true],
        ['label' => 'Riwayat Transaksi', 'path' => '/transaksi/riwayat', 'icon' => 'clock', 'can' => ['transaction.view.all', 'transaction.view.team', 'transaction.view.self'], 'phase' => 6, 'available' => true],
        ['label' => 'Catatan Pinjaman & Simpanan', 'path' => '/transaksi/catatan', 'icon' => 'file', 'can' => ['transaction.view.all', 'transaction.view.team'], 'phase' => 23, 'available' => true],
        ['label' => 'Riwayat Penghapusan', 'path' => '/transaksi/dihapus', 'icon' => 'shield', 'can' => ['transaction.delete', 'deletion.view'], 'phase' => 23, 'available' => true],
    ]],

    ['label' => 'Informasi', 'items' => [
        ['label' => 'Pusat Informasi', 'path' => '/informasi', 'icon' => 'info', 'can' => ['announcement.view'], 'phase' => 23, 'available' => true],
        ['label' => 'Catatan Internal', 'path' => '/catatan-internal', 'icon' => 'shield', 'can' => ['internal_note.manage'], 'phase' => 25, 'available' => true],
    ]],

    ['label' => 'Validasi', 'items' => [
        ['label' => 'Menunggu Validasi', 'path' => '/validasi', 'icon' => 'check', 'can' => ['transaction.validate', 'validation.view'], 'phase' => 9, 'available' => true, 'badge' => 'validasi'],
        ['label' => 'Riwayat Validasi', 'path' => '/validasi/riwayat', 'icon' => 'clock', 'can' => ['transaction.validate', 'validation.view'], 'phase' => 9, 'available' => true],
    ]],

    // Satu pintu ke semua laporan (pola yang sama dengan Master Data: 'children' = kartu di halaman induk).
    ['label' => 'Laporan', 'items' => [
        ['label' => 'Laporan', 'path' => '/laporan', 'icon' => 'file',
            'can' => ['report.view.global', 'report.view.team', 'report.view.self'], 'phase' => 12, 'available' => true, 'hide_drawer_for_member' => true,
            'children' => [
                ['label' => 'Rekap Simpanan', 'desc' => 'Setoran dan saldo simpanan per anggota per bulan', 'path' => '/laporan/simpanan', 'icon' => 'layers', 'can' => ['report.view.global', 'report.view.team', 'report.view.self'], 'hide_for_member' => true],
                ['label' => 'Rekap Pinjaman', 'desc' => 'Pinjaman cair per anggota per bulan, sisa, dan tunggakan', 'path' => '/laporan/pinjaman', 'icon' => 'layers', 'can' => ['report.view.global', 'report.view.team', 'report.view.self'], 'hide_for_member' => true],
                ['label' => 'Rekap Angsuran', 'desc' => 'Pembayaran angsuran per anggota per bulan', 'path' => '/laporan/angsuran', 'icon' => 'layers', 'can' => ['report.view.global', 'report.view.team', 'report.view.self'], 'hide_for_member' => true],
                ['label' => 'Rekap Saldo', 'desc' => 'Saldo tabungan akhir bulan dan porsinya', 'path' => '/laporan/saldo', 'icon' => 'chart', 'can' => ['report.view.global', 'report.view.team', 'report.view.self'], 'hide_for_member' => true],
                ['label' => 'Pembagian Bunga', 'desc' => 'Bagi hasil per anggota dan snapshot penetapan', 'path' => '/laporan/bagihasil', 'icon' => 'chart', 'can' => ['report.view.global', 'report.view.team']],
                ['label' => 'Pencairan Akhir', 'desc' => 'Rekap pembagian akhir tabungan dan bunga', 'path' => '/pencairan', 'icon' => 'card', 'can' => ['payout.manage', 'payout.view']],
                ['label' => 'Jasa Pinjaman dan Kas SHU', 'desc' => 'Jasa pinjaman, biaya, dan saldo kas SHU', 'path' => '/laporan/shu', 'icon' => 'chart', 'can' => ['report.view.shu']],
                ['label' => 'Laporan Transaksi', 'desc' => 'Semua transaksi dengan saringan tanggal dan jenis', 'path' => '/laporan/transaksi', 'icon' => 'file', 'can' => ['report.view.global', 'report.view.team']],
                ['label' => 'Laporan Per Ketua Regu', 'desc' => 'Ringkasan tiap regu: setoran, pinjaman, tunggakan', 'path' => '/laporan/regu', 'icon' => 'users', 'can' => ['report.view.global']],
                ['label' => 'Kartu Rincian Pinjaman', 'desc' => 'Cetak kartu pinjaman, bunga, angsuran, dan sisa pinjaman Anda', 'path' => '/laporan/kartu/pinjaman', 'icon' => 'file', 'can' => ['report.view.self']],
                ['label' => 'Kartu Rincian Tabungan dan Bunga', 'desc' => 'Cetak kartu tabungan Anda beserta bunga yang diperoleh', 'path' => '/laporan/kartu/tabungan', 'icon' => 'file', 'can' => ['report.view.self']],
                ['label' => 'Laporan Per Anggota', 'desc' => 'Kartu dan lembar tabungan atau pinjaman tiap anggota', 'path' => '/laporan/anggota', 'icon' => 'user', 'can' => ['report.view.global', 'report.view.team']],
            ]],
    ]],

    ['label' => 'Sistem', 'items' => [
        ['label' => 'Profil', 'path' => '/profil', 'icon' => 'user', 'can' => ['profile.view'], 'phase' => 4, 'available' => true],
        // Satu pintu ke semua master. 'children' = kartu di halaman Master Data (juga dipakai Navigation untuk menyalakan menu
        // dan tombol Kembali); 'query' ditambahkan ke tautan kartu saja. Izin kartu dicek sendiri-sendiri.
        ['label' => 'Master Data', 'path' => '/master', 'icon' => 'layers',
            'can' => ['team_leader.manage', 'team_leader.view', 'member.view.all', 'member.view.team', 'user.manage', 'user.view', 'option.manage', 'option.view', 'settings.manage', 'settings.view'],
            'phase' => 22, 'available' => true,
            'children' => [
                ['label' => 'Data Ketua Regu', 'desc' => 'Regu, ketua, dan anggotanya', 'path' => '/master/ketua-regu', 'icon' => 'users', 'can' => ['team_leader.manage', 'team_leader.view']],
                ['label' => 'Data Anggota', 'desc' => 'Anggota koperasi, blok, dan tanggal mulai aktif', 'path' => '/master/anggota', 'icon' => 'user', 'can' => ['member.view.all', 'member.view.team']],
                ['label' => 'Kode Anggota, Regu & Ketua', 'desc' => 'Ganti kode depan anggota, regu, dan ketua regu; langsung berlaku di semua data', 'path' => '/master/kode', 'icon' => 'sliders', 'can' => ['member.manage', 'team_leader.manage']],
                ['label' => 'Data Pengguna', 'desc' => 'Akun masuk, peran, dan kata sandi', 'path' => '/master/pengguna', 'icon' => 'key', 'can' => ['user.manage', 'user.view']],
                ['label' => 'Periode dan Bulan', 'desc' => 'Periode 12 bulan, bulan setoran, dan jadwal pertemuan', 'path' => '/master/periode', 'icon' => 'clock', 'can' => ['option.manage', 'option.view']],
                ['label' => 'Komponen Bunga', 'desc' => 'Persentase pembagian bunga per versi', 'path' => '/sistem/pembagian-bunga', 'icon' => 'chart', 'can' => ['settings.manage', 'settings.view']],
                ['label' => 'Kategori Biaya', 'desc' => 'Pilihan keperluan biaya di menu Biaya', 'path' => '/master/pilihan', 'query' => 'jenis=BIAYA', 'icon' => 'card', 'can' => ['option.manage', 'option.view']],
                ['label' => 'Blok / Alamat', 'desc' => 'Pilihan blok di data anggota', 'path' => '/master/pilihan', 'query' => 'jenis=BLOK', 'icon' => 'layers', 'can' => ['option.manage', 'option.view']],
                ['label' => 'Lokasi Pertemuan', 'desc' => 'Tempat pertemuan bulanan koperasi', 'path' => '/master/pilihan', 'query' => 'jenis=LOKASI', 'icon' => 'file', 'can' => ['option.manage', 'option.view']],
            ]],
        ['label' => 'Pengaturan', 'path' => '/sistem/pengaturan', 'icon' => 'sliders', 'can' => ['settings.manage', 'settings.view'], 'phase' => 5, 'available' => true],
        ['label' => 'Audit Log', 'path' => '/sistem/audit', 'icon' => 'shield', 'can' => ['audit.view'], 'phase' => 13, 'available' => true],
    ]],
];
