-- 015: pilihan master (kategori biaya, blok / alamat) agar dropdown bisa dikelola dan ditambah cepat.
--
-- Nilai pilihan tetap disimpan sebagai TEKS di tabel asalnya (expenses.category, members.address_block), jadi laporan,
-- impor Excel, dan data lama tidak berubah. Tabel ini hanya daftar pilihannya. Pilihan yang sudah dipakai tidak bisa
-- diganti nama atau dihapus (cukup dinonaktifkan), supaya riwayat tidak bergeser.

CREATE TABLE master_options (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind       VARCHAR(20) NOT NULL COMMENT 'BIAYA = kategori biaya, BLOK = blok / alamat anggota',
    name       VARCHAR(60) NOT NULL,
    is_active  TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_master_option (kind, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- @@

-- Isi awal dari data yang sudah ada, supaya pilihan lama langsung muncul di dropdown.
INSERT INTO master_options (kind, name)
SELECT 'BIAYA', MIN(TRIM(category)) FROM expenses WHERE TRIM(category) <> '' GROUP BY TRIM(category);

-- @@

INSERT INTO master_options (kind, name)
SELECT 'BLOK', MIN(TRIM(address_block)) FROM members WHERE address_block IS NOT NULL AND TRIM(address_block) <> '' AND deleted_at IS NULL GROUP BY TRIM(address_block);
