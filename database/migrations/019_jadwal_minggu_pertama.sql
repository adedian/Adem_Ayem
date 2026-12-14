-- 019: Jatuh tempo angsuran = Minggu pertama setiap bulan (hari dan minggunya bisa diubah Superadmin di Pengaturan).
--
-- 1. Dua pengaturan baru (hanya ditambah; tidak ada data yang diubah atau dihapus). Nilai awal: minggu ke-1, hari 7 (Minggu).
-- 2. Trigger jadwal cicilan: selain mengisi due_date dari NULL, kini boleh MENGGESER due_date cicilan yang BELUM ada
--    pembayarannya sama sekali, pada pinjaman yang sudah DISETUJUI, dengan semua kolom lain tidak berubah. Cicilan yang sudah
--    ada pembayarannya tetap terkunci. [LOKAL: hosting gratis tidak mendukung TRIGGER; di sana penjagaan ada di kode.]
INSERT IGNORE INTO settings (setting_key, setting_value, value_type, description) VALUES
    ('due_week_of_month', '1', 'INT', 'Minggu jatuh tempo angsuran dalam bulan (1 = minggu pertama ... 4)'),
    ('due_weekday',       '7', 'INT', 'Hari jatuh tempo angsuran (1 = Senin ... 7 = Minggu)');

-- @@

DROP TRIGGER IF EXISTS trg_installments_bu;

-- @@

CREATE TRIGGER trg_installments_bu BEFORE UPDATE ON loan_installments FOR EACH ROW
BEGIN
    IF NOT (NEW.due_date IS NOT NULL
            AND OLD.loan_id = NEW.loan_id AND OLD.seq = NEW.seq AND OLD.due_month_id = NEW.due_month_id AND OLD.amount_due = NEW.amount_due
            AND (SELECT t.status FROM loans l JOIN transactions t ON t.id = l.transaction_id WHERE l.id = OLD.loan_id) = 'DISETUJUI'
            AND (OLD.due_date IS NULL OR NOT EXISTS (SELECT 1 FROM installment_payments ip WHERE ip.installment_id = OLD.id))) THEN
        IF (SELECT t.status FROM loans l JOIN transactions t ON t.id = l.transaction_id WHERE l.id = OLD.loan_id) <> 'DRAFT'
           OR (SELECT t.status FROM loans l JOIN transactions t ON t.id = l.transaction_id WHERE l.id = NEW.loan_id) <> 'DRAFT' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Jadwal cicilan hanya boleh diubah saat pinjaman DRAFT';
        END IF;
    END IF;
END
