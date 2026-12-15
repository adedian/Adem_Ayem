# Simpan Pinjam Adem_Ayem

Aplikasi web simpan pinjam untuk program THR Dana Gemilang (PKK RT 01 / RW 04). PHP native + PDO + MySQL/MariaDB, tanpa framework.

Alur utama: **Transaksi → Validasi → Saldo → Rekap → Laporan.**
Saldo tidak pernah disimpan sebagai angka: selalu dihitung dari transaksi berstatus
*DISETUJUI*. Transaksi menunggu atau ditolak tidak memengaruhi saldo, dan transaksi yang
sudah disetujui tidak diedit atau dihapus, hanya dikoreksi dengan transaksi pembalik.
Selama masih *menunggu validasi*, Superadmin (validator) boleh memperbaikinya lewat tombol **Ubah** di kartu Validasi
(simpanan, pinjaman, angsuran; bukan pembalik): statusnya tetap menunggu, perubahan tercatat di audit dan riwayat status,
dan persetujuan memakai isi terbaru (versi lama ditolak). Butuh migrasi `022` (`php database/tools/migrate.php`).

## Persyaratan
- PHP 8.0+ (`pdo_mysql`, `mbstring`), MySQL 5.7+/MariaDB 10.4+
- Apache dengan `mod_rewrite` (XAMPP cukup) — semua permintaan diarahkan ke `public/`

## Pemasangan
1. Letakkan folder di `htdocs` (mis. `htdocs/Adem_Ayem`).
2. Buat berkas `.env` di akar proyek (tidak ikut repositori) berisi `APP_ENV`, `APP_DEBUG`, `APP_BASE_PATH`,
   `APP_URL`, `APP_FORCE_HTTPS`, `TRUSTED_PROXIES`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`,
   `DB_ADMIN_USER`, `DB_ADMIN_PASS`. Akun aplikasi sebaiknya berhak terbatas:
   `php database/tools/create_app_user.php`.
3. Pasang skema: `php database/tools/migrate.php`.
4. Buat akun pertama: `php database/tools/create_user.php`.
5. Periksa kesiapan: `php database/tools/preflight.php` (semua **GAGAL** harus beres sebelum
   dibuka untuk pengguna).

Impor data awal dari Excel (`database/tools/import_excel.php`) membutuhkan berkas sumber
milik koperasi dan tidak ikut repositori.

## Peran
| Peran | Ringkas |
|---|---|
| Superadmin (kode `HEAD`) | Mengelola master data, pengguna, pengaturan; menyetujui atau menolak SEMUA transaksi; melihat semua; laporan dan audit |
| Admin (kode `KETUA_REGU`) | Mencatat simpanan, pinjaman, angsuran, dan koreksi untuk regunya |
| Anggota | Hanya melihat data dan laporan dirinya (tidak bisa mengubah apa pun). Dashboard ringkas: saldo tabungan, sisa pinjaman, bunga diperoleh. Dari menu Laporan bisa mencetak **Kartu Rincian Pinjaman** dan **Kartu Rincian Tabungan dan Bunga** miliknya sendiri |

Tidak ada peran Pemeriksa: Superadmin menyetujui semua transaksi, termasuk yang ia catat sendiri sebagai Admin. Matriks izin: `config/permissions.php`.

## Master data dan tambah cepat
Menu **Master Data** (grup Sistem, di bawah Profil) satu pintu ke Data Ketua Regu, Data Anggota, Data Pengguna, Periode dan Bulan, Komponen Bunga, dan **Pilihan Master** (Superadmin): daftar
*Kategori Biaya*, *Blok / Alamat*, dan *Lokasi Pertemuan*. Nilainya tetap disimpan sebagai teks di data asalnya, jadi laporan dan data lama tidak berubah;
pilihan yang sudah dipakai tidak bisa diganti nama atau dihapus (cukup dinonaktifkan).

Di formulir, dropdown Keperluan biaya, Blok / alamat, dan Regu punya **tambah cepat**: ketik nama yang belum ada di kotak
pencarian lalu pilih "+ Tambah ..." (atau Enter bila tidak ada yang cocok). Pilihan baru langsung tersimpan dan terpilih tanpa meninggalkan
formulir. Izinnya mengikuti jenisnya (biaya: `expense.manage`, blok: `member.manage`, regu: `team_leader.manage`) dan setiap penambahan tercatat di audit.
Setelah memperbarui kode, jalankan `php database/tools/migrate.php`; bila akun database aplikasi berhak terbatas, jalankan ulang
`php database/tools/create_app_user.php --apply` agar tabel `master_options` ikut diberi hak.

**Periode dan Bulan** (Master Data, Superadmin, izin `option.manage`): satu periode berisi 12 bulan berturut-turut yang dibuat sekaligus; periode tidak boleh
tumpang tindih dan tidak diubah atau dihapus dari sini (transaksi bergantung padanya). Dropdown **Bulan** di formulir simpanan, pinjaman, angsuran, dan biaya
juga punya tambah cepat untuk Superadmin: ketik mis. "Maret 2026" (atau `2026-03`); bila bulan itu belum masuk periode mana pun, periode 12 bulan yang dimulai
dari bulan itu dibuat otomatis. Bulan yang belum berjalan dan bulan di periode yang sudah ditutup ditolak. Pembuatan periode tercatat di audit (`PERIOD_CREATED`).

## Formulir cetak
Dari **Laporan Per Anggota** (kartu anggota, atau tombol "Cetak semua formulir" untuk satu regu/semua anggota):
**Rekap Pinjaman** dan **Tabungan Hari Raya**, A4 tegak, mengikuti formulir Excel koperasi. Bagi hasil di formulir
tabungan adalah *perkiraan* yang angkanya sama persis dengan Excel koperasi (`services/ProfitShare.php`: tiap pinjaman
dianggap dibayar sesuai jadwal; penyesuaian bendahara dicatat lewat `php database/tools/plan_adjust.php`); belum
dikurangi sisa pinjaman. Nyalakan "Background graphics" di kotak cetak peramban agar warna kepala tabel ikut.

**Unduhan** (Superadmin) berformat **Excel (.xlsx)**, bukan CSV: formulir per anggota atau semua anggota
(satu lembar per jenis formulir, tata letak dan warna seperti template), serta enam laporan rekap dan audit log dengan
gaya yang sama. Angka tersimpan sebagai angka dan teks tidak pernah dibaca sebagai rumus. Penulisnya `services/Xlsx.php`
(hanya butuh ekstensi `zip` PHP, sudah aktif di XAMPP).

## Struktur
```
config/       rute, menu, izin, pengaturan        core/         inti (router, DB, sesi, CSRF, HTTPS)
controllers/  penanganan permintaan               middleware/   auth, izin, CSRF
models/       akses data dan cakupan              services/     aturan bisnis (validasi, pembalik, laporan, cadangan)
views/        tampilan                            public/       satu-satunya folder yang dapat diakses web
database/     migrasi + alat CLI                  storage/      sesi, log, cache, cadangan (tidak dilacak)
tests/        suite tes mandiri
```

## Tes
```
php tests/all.php          # semua suite berurutan (±5 menit)
php tests/all.php --fast   # tanpa simulasi, konkurensi, operasional (±3,5 menit)
php tests/all.php --perf   # tambah uji kinerja 33.600 transaksi
```
Tes memakai database terpisah `*_test` (dikosongkan setiap kali); **jangan pernah** mengarahkannya
ke database sungguhan. Butuh `.env.testing`.

## Cadangan
`php database/tools/backup.php` (tambahkan `--prove` untuk membuktikan cadangan bisa dipulihkan),
`php database/tools/restore.php --file=...` (ke database baru). Jadwalkan dan simpan salinan di luar komputer.

Jadwal pertemuan tiap bulan (tanggal dan lokasi) diatur di Master Data > Periode dan Bulan > Atur pertemuan. Detail dan daftar halaman realtime: `docs/24-master-data-realtime.md`.
