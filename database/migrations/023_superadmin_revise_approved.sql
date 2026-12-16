-- 023: Superadmin boleh MENGUBAH transaksi yang sudah DISETUJUI (simpanan, pinjaman, angsuran; bukan pembalik), dengan jejak lengkap.
--
-- Hanya MENAMBAH: satu tabel riwayat baru dan pelonggaran trigger yang sangat sempit. Tidak ada data lama yang diubah atau dihapus.
--
-- 1. transaction_revisions: satu baris per perubahan (siapa, kapan, alasan, isi sebelum dan sesudah). HANYA-TAMBAH. Riwayat validasi
--    (transaction_validations) tidak disentuh sama sekali: status transaksi tetap DISETUJUI sebelum dan sesudah perubahan.
-- 2. Trigger transaksi: seperti pada migrasi 022, rincian (dan jadwal/alokasinya) hanya boleh berubah saat induknya DRAFT. Layanan
--    mengubah transaksi tervalidasi dengan urutan yang SELURUHNYA terjadi dalam satu transaksi database:
--    DISETUJUI -> DRAFT, ubah rincian, DRAFT -> DISETUJUI. Baris terkunci, jadi transaksi lain tidak pernah melihat keadaan antara itu,
--    dan semuanya batal bersama bila ada yang gagal. Pelonggarannya HANYA berlaku bila sesi database sedang menandai transaksi itu
--    (@revise_approved_id = id transaksi) dan, untuk DRAFT -> DISETUJUI, transaksi itu memang pernah disetujui (ada riwayat validasinya).
--    Tanpa tanda itu (mis. salah klik di phpMyAdmin) transaksi yang sudah disetujui tetap terkunci seperti semula.
--
-- Hosting gratis (InfinityFree) menolak CREATE TRIGGER: pernyataan trigger bertanda [LOKAL] dilewati di paket hosting;
-- di sana penjagaan ada di kode (ApprovedRevisionService).

CREATE TABLE transaction_revisions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_id  BIGINT UNSIGNED NOT NULL,
    doc_no          VARCHAR(20) NOT NULL,
    type            VARCHAR(30) NOT NULL,
    status_kept     VARCHAR(20) NOT NULL DEFAULT 'DISETUJUI' COMMENT 'Status transaksi sesudah perubahan; selalu sama dengan sebelumnya',
    reason          VARCHAR(255) NOT NULL,
    changed_fields  VARCHAR(255) NOT NULL,
    before_json     LONGTEXT NOT NULL,
    after_json      LONGTEXT NOT NULL,
    revised_by      INT UNSIGNED NULL,
    revised_by_name VARCHAR(100) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY ix_revision_trx (transaction_id, id),
    KEY ix_revision_created (created_at),
    CONSTRAINT fk_revision_trx FOREIGN KEY (transaction_id) REFERENCES transactions (id),
    CONSTRAINT fk_revision_user FOREIGN KEY (revised_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- @@

-- [LOKAL] riwayat perubahan tidak boleh diubah atau dihapus
CREATE TRIGGER trg_revisions_bu BEFORE UPDATE ON transaction_revisions FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Riwayat perubahan transaksi bersifat append-only';
END

-- @@

-- [LOKAL]
CREATE TRIGGER trg_revisions_bd BEFORE DELETE ON transaction_revisions FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Riwayat perubahan transaksi bersifat append-only';
END

-- @@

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
             OR (OLD.status = 'MENUNGGU_VALIDASI' AND NEW.status = 'DRAFT' AND @revise_trx_id <=> OLD.id)
             OR (OLD.status = 'DISETUJUI' AND NEW.status = 'DRAFT' AND @revise_approved_id <=> OLD.id)
             OR (OLD.status = 'DRAFT' AND NEW.status = 'DISETUJUI' AND @revise_approved_id <=> OLD.id
                 AND EXISTS (SELECT 1 FROM transaction_validations v WHERE v.transaction_id = OLD.id AND v.to_status = 'DISETUJUI'))) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Perubahan status transaksi tidak diizinkan';
        END IF;
    END IF;
END
