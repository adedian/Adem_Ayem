-- 029: Rincian Kas tersedia menjadi uang tunai dan uang di rekening, diisi Superadmin. Ini CATATAN posisi uang, bukan transaksi:
-- tidak memengaruhi kas, tabungan, pinjaman, atau pembukuan. Setiap pengisian menambah satu baris (riwayat tidak ditimpa);
-- yang tampil di dashboard adalah baris terbaru. book_cash = Kas tersedia menurut pembukuan pada saat diisi, supaya bisa
-- ditunjukkan selisihnya dan seberapa jauh kas sudah bergerak sesudahnya. Hanya MENAMBAH tabel.
CREATE TABLE cash_positions (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cash_amount BIGINT NOT NULL COMMENT 'Uang tunai (Rp)',
    bank_amount BIGINT NOT NULL COMMENT 'Uang di rekening (Rp)',
    book_cash   BIGINT NOT NULL COMMENT 'Kas tersedia menurut pembukuan saat diisi',
    note        VARCHAR(255) NULL,
    created_by  INT UNSIGNED NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT fk_cash_positions_creator FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
