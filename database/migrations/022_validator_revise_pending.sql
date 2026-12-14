-- 022: Superadmin (validator) boleh MENGUBAH transaksi yang masih MENUNGGU_VALIDASI lewat tombol "Ubah" di kartu Validasi.
--
-- Rincian transaksi (dan jadwal/alokasinya) hanya boleh berubah saat induknya DRAFT. Agar penjaga itu tidak dilonggarkan
-- di banyak trigger sekaligus, layanan mengubah transaksi dengan urutan yang SELURUHNYA terjadi dalam satu transaksi database:
-- MENUNGGU_VALIDASI -> DRAFT, ubah rincian (kode DRAFT yang sama), DRAFT -> MENUNGGU_VALIDASI. Transaksi lain tidak pernah melihat
-- keadaan antara itu (baris terkunci), dan semuanya batal bersama bila ada yang gagal.
--
-- Satu-satunya pelonggaran: MENUNGGU_VALIDASI -> DRAFT kini boleh, HANYA bila sesi database sedang menandai transaksi itu
-- (@revise_trx_id = id transaksi). Tanpa tanda itu (mis. salah klik di phpMyAdmin) status tetap terkunci seperti semula.
-- Semua kolom lain, dan lompatan status lain, tidak berubah dari migrasi 017.

-- [LOKAL]
DROP TRIGGER IF EXISTS trg_transactions_bu;

-- @@

-- [LOKAL]
CREATE TRIGGER trg_transactions_bu BEFORE UPDATE ON transactions FOR EACH ROW
BEGIN
    IF OLD.status <> 'DRAFT' THEN
        IF NOT (NEW.trx_no <=> OLD.trx_no AND NEW.doc_no <=> OLD.doc_no AND NEW.type <=> OLD.type
                AND NEW.member_id <=> OLD.member_id AND NEW.team_id <=> OLD.team_id
                AND NEW.period_month_id <=> OLD.period_month_id AND NEW.trx_date <=> OLD.trx_date
                AND NEW.amount <=> OLD.amount AND NEW.reverses_id <=> OLD.reverses_id
                AND NEW.description <=> OLD.description AND NEW.source <=> OLD.source
                AND NEW.import_ref <=> OLD.import_ref AND NEW.created_by <=> OLD.created_by
                AND (NEW.deleted_at <=> OLD.deleted_at
                     OR (OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL
                         AND EXISTS (SELECT 1 FROM transaction_deletions d WHERE d.transaction_id = OLD.id)))) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Transaksi yang sudah diajukan tidak boleh diubah';
        END IF;
    END IF;

    IF NEW.status <> OLD.status THEN
        IF NOT ((OLD.status = 'DRAFT' AND NEW.status IN ('MENUNGGU_VALIDASI','DIBATALKAN'))
             OR (OLD.status = 'MENUNGGU_VALIDASI' AND NEW.status IN ('DISETUJUI','DITOLAK','DIBATALKAN'))
             OR (OLD.status = 'MENUNGGU_VALIDASI' AND NEW.status = 'DRAFT' AND @revise_trx_id <=> OLD.id)) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Perubahan status transaksi tidak diizinkan';
        END IF;
    END IF;
END
