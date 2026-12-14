-- 020: Biaya dengan banyak uraian (seperti Laporan Kas). Satu biaya = SATU transaksi BIAYA (header: tanggal, nomor bukti, kategori,
-- keperluan, total) + beberapa baris uraian. transactions.amount tetap satu angka = jumlah seluruh uraian, jadi kas, Kas SHU, dan
-- laporan hanya menghitung biaya itu satu kali. Hanya MENAMBAH tabel; biaya lama tidak diubah (tanpa uraian ditampilkan sebagai satu baris).
CREATE TABLE expense_items (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_id BIGINT UNSIGNED NOT NULL,
    line_no        SMALLINT UNSIGNED NOT NULL,
    description    VARCHAR(160) NOT NULL,
    qty            DECIMAL(12,2) NULL COMMENT 'Jumlah barang (opsional, hanya keterangan)',
    unit           VARCHAR(20) NULL COMMENT 'Satuan (opsional)',
    amount         BIGINT UNSIGNED NOT NULL COMMENT 'Nominal baris (rupiah bulat); jumlah semua baris = transactions.amount',
    PRIMARY KEY (id),
    UNIQUE KEY uq_expense_item_line (transaction_id, line_no),
    CONSTRAINT fk_expense_items_exp FOREIGN KEY (transaction_id) REFERENCES expenses (transaction_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- @@

-- [LOKAL] Uraian hanya boleh diubah selama biayanya DRAFT (sama seperti tabel expenses).
CREATE TRIGGER trg_expense_items_bi BEFORE INSERT ON expense_items FOR EACH ROW
BEGIN
    IF (SELECT status FROM transactions WHERE id = NEW.transaction_id) <> 'DRAFT' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Rincian transaksi hanya boleh diubah saat DRAFT';
    END IF;
END

-- @@

CREATE TRIGGER trg_expense_items_bu BEFORE UPDATE ON expense_items FOR EACH ROW
BEGIN
    IF (SELECT status FROM transactions WHERE id = OLD.transaction_id) <> 'DRAFT'
       OR (SELECT status FROM transactions WHERE id = NEW.transaction_id) <> 'DRAFT' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Rincian transaksi hanya boleh diubah saat DRAFT';
    END IF;
END

-- @@

CREATE TRIGGER trg_expense_items_bd BEFORE DELETE ON expense_items FOR EACH ROW
BEGIN
    IF (SELECT status FROM transactions WHERE id = OLD.transaction_id) <> 'DRAFT' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Rincian transaksi hanya boleh diubah saat DRAFT';
    END IF;
END
