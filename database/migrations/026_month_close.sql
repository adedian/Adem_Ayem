-- 026: tutup bulan setoran.
-- Satu bulan setoran ditutup pada tanggal tertentu (mis. Desember 2026 ditutup 15 Des 2026). Sesudah itu bulannya tidak bisa
-- dicatat lagi oleh Ketua Regu, dan bulan berikutnya (Januari 2027) berjalan mulai sehari setelah tanggal tutup (16 Des 2026)
-- sampai ia ditutup. Menutup satu bulan juga menutup semua bulan sebelumnya.
-- Hanya MENAMBAH tiga kolom (semuanya kosong = belum ditutup); tidak ada data lama yang diubah, jadi perilaku sebelum
-- ada penutupan pertama sama persis dengan sebelumnya (bulan berjalan = bulan kalender).
ALTER TABLE period_months
    ADD COLUMN closed_on DATE NULL
        COMMENT 'Tanggal tutup setoran bulan ini (hari terakhir bulan setoran); bulan berikutnya mulai keesokan harinya'
        AFTER location,
    ADD COLUMN closed_by INT UNSIGNED NULL COMMENT 'Pengguna yang menutup bulan' AFTER closed_on,
    ADD COLUMN closed_at DATETIME NULL COMMENT 'Waktu penutupan dicatat' AFTER closed_by;
