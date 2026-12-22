-- 027: Superadmin boleh menghapus baris Riwayat Penghapusan.
-- Sebelumnya transaction_deletions dikunci total oleh trigger (tidak bisa diubah, tidak bisa dihapus). Sekarang DELETE hanya
-- lolos bila koneksi yang sama sudah menyalakan penanda sesi @purge_deletion_log = 1, yang hanya diset oleh
-- DeletionService::purgeLog() setelah memastikan pelakunya Superadmin (izin transaction.delete). Hapus baris lewat phpMyAdmin
-- atau skrip lain tetap ditolak, jadi salah klik tidak bisa menghilangkan jejak. UPDATE tetap ditolak sepenuhnya.
-- Hanya mengganti satu trigger: tidak ada data yang diubah atau dihapus.
--
-- Hosting gratis tidak punya trigger (lihat catatan 017), jadi tidak ada yang perlu dipasang di sana: aturannya dijaga aplikasi.

-- [LOKAL]
DROP TRIGGER IF EXISTS trg_deletions_bd;

-- @@

-- [LOKAL]
CREATE TRIGGER trg_deletions_bd BEFORE DELETE ON transaction_deletions FOR EACH ROW
BEGIN
    IF COALESCE(@purge_deletion_log, 0) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Riwayat penghapusan transaksi bersifat append-only';
    END IF;
END
