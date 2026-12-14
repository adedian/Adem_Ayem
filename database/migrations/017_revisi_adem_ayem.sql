-- 017: revisi Adem Ayem (hapus transaksi Superadmin, catatan otomatis, cadangan bunga per regu, notifikasi, Pusat Informasi,
-- kontak ketua regu). Hanya MENAMBAH: tidak ada data lama yang diubah atau dihapus.
--
-- Catatan hosting gratis (InfinityFree): hosting menolak CREATE VIEW dan CREATE TRIGGER. Pernyataan bertanda "[LOKAL]" (view dan trigger)
-- dilewati di paket hosting (deploy-demo/sql/017_revisi_adem_ayem_hosting.sql); di sana view dipasang lewat core/ViewShim.php yang
-- dibangkitkan ulang dari file ini, dan aturan yang dijaga trigger dijaga lagi oleh aplikasi (ReversalService, DeletionService).

-- =====================================================================================================================
-- 1. Hapus transaksi (Superadmin): soft delete + jejak permanen
-- =====================================================================================================================

-- Satu baris per transaksi yang dihapus. HANYA-TAMBAH. Berisi potret lengkap transaksi (termasuk rinciannya) sehingga
-- penghapusan selalu bisa ditelusuri walau baris transaksinya sudah tersembunyi dari semua laporan.
CREATE TABLE transaction_deletions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_id  BIGINT UNSIGNED NOT NULL,
    trx_no          VARCHAR(20) NOT NULL,
    doc_no          VARCHAR(20) NOT NULL,
    type            VARCHAR(30) NOT NULL,
    member_id       INT UNSIGNED NULL,
    member_name     VARCHAR(100) NULL,
    team_id         INT UNSIGNED NULL,
    team_name       VARCHAR(100) NULL,
    amount          BIGINT NOT NULL,
    trx_date        DATE NOT NULL,
    status_before   VARCHAR(20) NOT NULL COMMENT 'Status transaksi tepat sebelum dihapus',
    reverses_id     BIGINT UNSIGNED NULL,
    root_id         BIGINT UNSIGNED NOT NULL COMMENT 'Transaksi yang dipilih pengguna; sama dengan transaction_id kecuali ikut terhapus berantai',
    reason          VARCHAR(255) NOT NULL,
    snapshot_json   LONGTEXT NULL,
    deleted_by      INT UNSIGNED NULL,
    deleted_by_name VARCHAR(100) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_deletion_trx (transaction_id),
    KEY ix_deletion_root (root_id),
    KEY ix_deletion_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- @@

-- [LOKAL] riwayat penghapusan tidak boleh diubah atau dihapus
CREATE TRIGGER trg_deletions_bu BEFORE UPDATE ON transaction_deletions FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Riwayat penghapusan transaksi bersifat append-only';
END

-- @@

-- [LOKAL]
CREATE TRIGGER trg_deletions_bd BEFORE DELETE ON transaction_deletions FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Riwayat penghapusan transaksi bersifat append-only';
END

-- @@

-- [LOKAL] Trigger pelindung transaksi (migrasi 003) kini mengizinkan SATU perubahan pada transaksi yang sudah diajukan:
-- deleted_at dari NULL menjadi terisi, hanya bila catatan penghapusannya sudah ada di transaction_deletions. Semua kolom lain
-- tetap terkunci, jadi salah klik di phpMyAdmin tetap tidak bisa menghapus atau mengubah transaksi.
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
             OR (OLD.status = 'MENUNGGU_VALIDASI' AND NEW.status IN ('DISETUJUI','DITOLAK','DIBATALKAN'))) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Perubahan status transaksi tidak diizinkan';
        END IF;
    END IF;
END

-- @@

-- Pembalik yang sudah dihapus tidak lagi "hidup": transaksi asalnya boleh dibalik lagi. Kolom turunan ikut memperhitungkan deleted_at.
ALTER TABLE transactions DROP INDEX uq_trx_open_reverses;

-- @@

ALTER TABLE transactions DROP COLUMN open_reverses_id;

-- @@

ALTER TABLE transactions
    ADD COLUMN open_reverses_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (IF(status IN ('DRAFT','MENUNGGU_VALIDASI','DISETUJUI') AND deleted_at IS NULL, reverses_id, NULL)) PERSISTENT
        COMMENT 'reverses_id hanya bila pembalik masih hidup (belum dihapus); dipakai untuk melarang dua pembalik hidup'
        AFTER reverses_id;

-- @@

ALTER TABLE transactions ADD UNIQUE KEY uq_trx_open_reverses (open_reverses_id);

-- @@

-- [LOKAL] Pinjaman dianggap dibalik hanya oleh pembalik yang DISETUJUI dan belum dihapus.
CREATE OR REPLACE VIEW v_loan_balances AS
SELECT
    ln.id          AS loan_id,
    t.doc_no       AS loan_no,
    ln.transaction_id,
    ln.member_id,
    ln.principal,
    ln.total_interest,
    ln.principal + ln.total_interest AS total_due,
    COALESCE(p.paid, 0) AS paid,
    ln.principal + ln.total_interest - COALESCE(p.paid, 0) AS outstanding,
    ROUND(ln.principal * (ln.principal + ln.total_interest - COALESCE(p.paid, 0))
          / (ln.principal + ln.total_interest)) AS outstanding_principal,
    IF(ln.principal + ln.total_interest - COALESCE(p.paid, 0) <= 0, 'LUNAS', 'AKTIF') AS loan_status
FROM loans ln
JOIN transactions t
  ON t.id = ln.transaction_id AND t.status = 'DISETUJUI' AND t.deleted_at IS NULL AND t.reverses_id IS NULL
LEFT JOIN (
    SELECT li.loan_id, SUM(ip.amount) AS paid
    FROM installment_payments ip
    JOIN loan_installments li ON li.id = ip.installment_id
    JOIN transactions pt ON pt.id = ip.transaction_id AND pt.status = 'DISETUJUI' AND pt.deleted_at IS NULL
    GROUP BY li.loan_id
) p ON p.loan_id = ln.id
WHERE NOT EXISTS (SELECT 1 FROM transactions r WHERE r.reverses_id = t.id AND r.status = 'DISETUJUI' AND r.deleted_at IS NULL);

-- @@

-- [LOKAL] Pemeriksa integritas: pemeriksaan pembalik mengabaikan transaksi yang sudah dihapus.
CREATE OR REPLACE VIEW v_integrity_issues AS
SELECT 'ALOKASI_ANGSURAN_TIDAK_SAMA' COLLATE utf8mb4_unicode_ci AS issue, t.id AS entity_id, t.trx_no AS reference,
       CONCAT('nominal ', IF(t.reverses_id IS NULL, t.amount, -t.amount), ' vs alokasi ', COALESCE(SUM(ip.amount), 0)) COLLATE utf8mb4_unicode_ci AS detail
FROM transactions t
LEFT JOIN installment_payments ip ON ip.transaction_id = t.id
WHERE t.type = 'ANGSURAN' AND t.status = 'DISETUJUI' AND t.deleted_at IS NULL
GROUP BY t.id, t.trx_no, t.amount, t.reverses_id
HAVING COALESCE(SUM(ip.amount), 0) <> IF(t.reverses_id IS NULL, t.amount, -t.amount)

UNION ALL
SELECT 'CICILAN_KELEBIHAN_BAYAR' COLLATE utf8mb4_unicode_ci, installment_id, CONCAT('loan#', loan_id, ' cicilan ', seq) COLLATE utf8mb4_unicode_ci,
       CONCAT('terbayar ', paid_amount, ' > tagihan ', amount_due) COLLATE utf8mb4_unicode_ci
FROM v_installment_status WHERE remaining_amount < 0

UNION ALL
SELECT 'JADWAL_TIDAK_SAMA_TOTAL' COLLATE utf8mb4_unicode_ci, ln.id, t.doc_no,
       CONCAT('jadwal ', COALESCE(SUM(li.amount_due), 0), ' vs pokok+bunga ', ln.principal + ln.total_interest) COLLATE utf8mb4_unicode_ci
FROM loans ln
JOIN transactions t ON t.id = ln.transaction_id AND t.status = 'DISETUJUI' AND t.deleted_at IS NULL
LEFT JOIN loan_installments li ON li.loan_id = ln.id
GROUP BY ln.id, t.doc_no, ln.principal, ln.total_interest
HAVING COALESCE(SUM(li.amount_due), 0) <> ln.principal + ln.total_interest

UNION ALL
SELECT 'BUNGA_TIDAK_SESUAI_RUMUS' COLLATE utf8mb4_unicode_ci, ln.id, t.doc_no,
       CONCAT('bunga ', ln.total_interest, ' vs ', ROUND(ln.principal * ln.rate_pct_month * ln.tenor_months / 100)) COLLATE utf8mb4_unicode_ci
FROM loans ln
JOIN transactions t ON t.id = ln.transaction_id AND t.status = 'DISETUJUI' AND t.deleted_at IS NULL
WHERE ln.total_interest <> ROUND(ln.principal * ln.rate_pct_month * ln.tenor_months / 100)

UNION ALL
SELECT 'SALDO_TABUNGAN_NEGATIF' COLLATE utf8mb4_unicode_ci, member_id, CAST(member_id AS CHAR) COLLATE utf8mb4_unicode_ci, CONCAT('saldo ', savings_balance) COLLATE utf8mb4_unicode_ci
FROM v_member_savings WHERE savings_balance < 0

UNION ALL
SELECT 'KAS_NEGATIF' COLLATE utf8mb4_unicode_ci, 0, 'KAS' COLLATE utf8mb4_unicode_ci, CONCAT('kas ', kas_tersedia) COLLATE utf8mb4_unicode_ci
FROM v_global_summary WHERE kas_tersedia < 0

UNION ALL
SELECT 'SELISIH_GLOBAL_TIDAK_NOL' COLLATE utf8mb4_unicode_ci, 0, 'GLOBAL' COLLATE utf8mb4_unicode_ci, CONCAT('selisih ', selisih) COLLATE utf8mb4_unicode_ci
FROM v_global_summary WHERE selisih <> 0

UNION ALL
SELECT 'PEMBALIK_TIDAK_SESUAI' COLLATE utf8mb4_unicode_ci, r.id, r.trx_no,
       CONCAT('membalik ', COALESCE(o.trx_no, '(tidak ada)'), ': jenis/anggota/nominal berbeda, atau yang dibalik belum disetujui / sudah berupa pembalik') COLLATE utf8mb4_unicode_ci
FROM transactions r
LEFT JOIN transactions o ON o.id = r.reverses_id
WHERE r.reverses_id IS NOT NULL AND r.status = 'DISETUJUI' AND r.deleted_at IS NULL
  AND (o.id IS NULL OR o.status <> 'DISETUJUI' OR o.deleted_at IS NOT NULL OR o.reverses_id IS NOT NULL OR o.type <> r.type
       OR NOT (o.member_id <=> r.member_id) OR o.amount <> r.amount)

UNION ALL
SELECT 'PINJAMAN_DIBALIK_MASIH_ADA_PEMBAYARAN' COLLATE utf8mb4_unicode_ci, ln.id, t.doc_no,
       CONCAT('terbayar bersih ', p.paid) COLLATE utf8mb4_unicode_ci
FROM loans ln
JOIN transactions t ON t.id = ln.transaction_id AND t.status = 'DISETUJUI' AND t.deleted_at IS NULL AND t.reverses_id IS NULL
JOIN (
    SELECT li.loan_id, SUM(ip.amount) AS paid
    FROM installment_payments ip
    JOIN loan_installments li ON li.id = ip.installment_id
    JOIN transactions pt ON pt.id = ip.transaction_id AND pt.status = 'DISETUJUI' AND pt.deleted_at IS NULL
    GROUP BY li.loan_id
) p ON p.loan_id = ln.id
WHERE EXISTS (SELECT 1 FROM transactions r WHERE r.reverses_id = t.id AND r.status = 'DISETUJUI' AND r.deleted_at IS NULL)
  AND p.paid <> 0;

-- =====================================================================================================================
-- 2. Catatan Pinjaman dan Simpanan (otomatis, satu baris per transaksi)
-- =====================================================================================================================

-- Satu baris per transaksi simpanan / penarikan / pencairan pinjaman / angsuran, dibuat dan diperbarui otomatis oleh aplikasi
-- (NoteService) di dalam transaksi database yang sama dengan transaksinya. UNIQUE(transaction_id) menjamin tidak ada catatan ganda
-- walau form dikirim ulang atau transaksi diproses ulang. Status mengikuti transaksi; transaksi yang dihapus menjadi DIHAPUS
-- (catatannya tetap ada sebagai riwayat). Tidak pernah dipakai untuk menghitung saldo.
CREATE TABLE ledger_notes (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_id BIGINT UNSIGNED NOT NULL,
    type           VARCHAR(30) NOT NULL COMMENT 'SIMPANAN, PENARIKAN, PENCAIRAN_PINJAMAN, ANGSURAN',
    note_date      DATE NOT NULL,
    member_id      INT UNSIGNED NOT NULL,
    team_id        INT UNSIGNED NULL COMMENT 'Regu (ketua regu) saat transaksi dicatat',
    amount         BIGINT NOT NULL COMMENT 'Selalu positif; pembalik ditandai is_reversal',
    is_reversal    TINYINT(1) NOT NULL DEFAULT 0,
    status         ENUM('DRAFT','MENUNGGU_VALIDASI','DISETUJUI','DITOLAK','DIBATALKAN','DIHAPUS') NOT NULL,
    description    VARCHAR(255) NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_note_trx (transaction_id),
    KEY ix_note_member (member_id, note_date),
    KEY ix_note_team (team_id, status),
    KEY ix_note_date (note_date),
    CONSTRAINT fk_note_trx FOREIGN KEY (transaction_id) REFERENCES transactions (id),
    CONSTRAINT fk_note_member FOREIGN KEY (member_id) REFERENCES members (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- @@

-- Isi awal dari transaksi yang sudah ada (idempotent: kunci unik transaction_id).
INSERT IGNORE INTO ledger_notes (transaction_id, type, note_date, member_id, team_id, amount, is_reversal, status, description)
SELECT t.id, t.type, t.trx_date, t.member_id, t.team_id, t.amount, IF(t.reverses_id IS NULL, 0, 1),
       IF(t.deleted_at IS NULL, t.status, 'DIHAPUS'), t.description
FROM transactions t
WHERE t.type IN ('SIMPANAN', 'PENARIKAN', 'PENCAIRAN_PINJAMAN', 'ANGSURAN') AND t.member_id IS NOT NULL;

-- =====================================================================================================================
-- 3. Cadangan bunga per Ketua Regu
-- =====================================================================================================================

-- Persentase cadangan bunga tiap regu (bawaan 5%). Diatur Superadmin di Data Ketua Regu. Tidak memengaruhi regu lain.
ALTER TABLE team_leaders
    ADD COLUMN interest_reserve_pct DECIMAL(5,2) NOT NULL DEFAULT 5.00 COMMENT 'Persentase cadangan bunga untuk pinjaman BARU regu ini' AFTER is_active;

-- @@

-- Potret cadangan bunga per pinjaman, diambil SAAT PINJAMAN DICATAT: perubahan persentase berikutnya tidak mengubah pinjaman lama.
-- cadangan = pokok x persen / 100 (dibulatkan). Murni informasi: TIDAK dihitung sebagai pendapatan atau potongan pembayaran, dan
-- tidak masuk saldo, kas, atau bagi hasil. Hanya pinjaman yang berlaku (disetujui, belum dibalik/dihapus) yang dijumlahkan di dashboard.
CREATE TABLE loan_interest_reserves (
    loan_id    BIGINT UNSIGNED NOT NULL,
    team_id    INT UNSIGNED NULL COMMENT 'Regu saat pinjaman dicatat',
    pct        DECIMAL(5,2) NOT NULL,
    principal  BIGINT NOT NULL,
    amount     BIGINT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (loan_id),
    KEY ix_reserve_team (team_id),
    CONSTRAINT fk_reserve_loan FOREIGN KEY (loan_id) REFERENCES loans (id),
    CONSTRAINT ck_reserve_pct CHECK (pct >= 0 AND pct <= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- @@

-- Pinjaman yang sudah ada: potret memakai persentase regu saat migrasi ini dijalankan (bawaan 5%).
INSERT IGNORE INTO loan_interest_reserves (loan_id, team_id, pct, principal, amount)
SELECT ln.id, t.team_id, COALESCE(tl.interest_reserve_pct, 5.00), ln.principal,
       ROUND(ln.principal * COALESCE(tl.interest_reserve_pct, 5.00) / 100)
FROM loans ln
JOIN transactions t ON t.id = ln.transaction_id
LEFT JOIN team_leaders tl ON tl.id = t.team_id;

-- =====================================================================================================================
-- 4. Notifikasi dalam aplikasi (transaksi anggota telah divalidasi)
-- =====================================================================================================================

-- Kunci penerima = anggota (bukan akun), jadi notifikasi tetap menunggu bila akun anggota baru ditautkan belakangan.
-- UNIQUE(validation_id): tepat SATU notifikasi per perpindahan status validasi (tidak ganda walau diproses ulang).
CREATE TABLE notifications (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id     INT UNSIGNED NOT NULL,
    transaction_id BIGINT UNSIGNED NOT NULL,
    validation_id BIGINT UNSIGNED NOT NULL,
    kind          VARCHAR(20) NOT NULL COMMENT 'DISETUJUI atau DITOLAK',
    trx_type      VARCHAR(30) NOT NULL,
    doc_no        VARCHAR(20) NOT NULL,
    amount        BIGINT NOT NULL,
    is_reversal   TINYINT(1) NOT NULL DEFAULT 0,
    trx_date      DATE NOT NULL,
    note          VARCHAR(255) NULL COMMENT 'Alasan penolakan / catatan validator / keterangan transaksi',
    read_at       DATETIME NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notification_validation (validation_id),
    KEY ix_notification_member (member_id, read_at, id),
    CONSTRAINT fk_notification_member FOREIGN KEY (member_id) REFERENCES members (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================================================================
-- 5. Catatan / Pusat Informasi
-- =====================================================================================================================

-- target_type: SEMUA = semua pengguna; KETUA = ketua regu dari regu terpilih; REGU = ketua dan anggota regu terpilih;
-- ANGGOTA = anggota terpilih. Target terpilih ada di announcement_targets.
CREATE TABLE announcements (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title        VARCHAR(150) NOT NULL,
    body         TEXT NOT NULL,
    status       ENUM('DRAFT','TERBIT') NOT NULL DEFAULT 'DRAFT',
    target_type  ENUM('SEMUA','KETUA','REGU','ANGGOTA') NOT NULL DEFAULT 'SEMUA',
    created_by   INT UNSIGNED NULL,
    published_at DATETIME NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at   DATETIME NULL,
    PRIMARY KEY (id),
    KEY ix_announce_status (status, deleted_at, published_at),
    CONSTRAINT fk_announce_user FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- @@

CREATE TABLE announcement_targets (
    announcement_id INT UNSIGNED NOT NULL,
    ref_id          INT UNSIGNED NOT NULL COMMENT 'id regu (KETUA/REGU) atau id anggota (ANGGOTA)',
    PRIMARY KEY (announcement_id, ref_id),
    KEY ix_target_ref (ref_id),
    CONSTRAINT fk_target_announce FOREIGN KEY (announcement_id) REFERENCES announcements (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================================================================
-- 6. Kontak dan rekening anggota (dipakai kartu "Ketua Regu" di dashboard anggota)
-- =====================================================================================================================

ALTER TABLE members
    ADD COLUMN phone VARCHAR(30) NULL COMMENT 'Nomor HP' AFTER address_block,
    ADD COLUMN bank_name VARCHAR(40) NULL COMMENT 'Nama bank' AFTER phone,
    ADD COLUMN bank_account_no VARCHAR(40) NULL COMMENT 'Nomor rekening' AFTER bank_name;
